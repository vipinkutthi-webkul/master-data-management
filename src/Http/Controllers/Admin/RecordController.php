<?php

namespace Webkul\MasterDataManagement\Http\Controllers\Admin;

use Closure;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\MasterDataManagement\DataGrids\RecordDataGrid;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Enums\RecordStatus;
use Webkul\MasterDataManagement\Exceptions\StaleRecordException;
use Webkul\MasterDataManagement\Http\Controllers\Admin\Concerns\PagesRecordOptions;
use Webkul\MasterDataManagement\Http\Controllers\Concerns\ResolvesAdmin;
use Webkul\MasterDataManagement\Http\Controllers\Concerns\RespondsWithRedirect;
use Webkul\MasterDataManagement\Http\Requests\RecordOptionsRequest;
use Webkul\MasterDataManagement\Http\Requests\RecordParentRequest;
use Webkul\MasterDataManagement\Http\Requests\RecordRequest;
use Webkul\MasterDataManagement\Http\Requests\RecordRetireRequest;
use Webkul\MasterDataManagement\Http\Requests\SelectOptionsRequest;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Models\Field;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Quality\CompletenessCalculator;
use Webkul\MasterDataManagement\Quality\IssuePresenter;
use Webkul\MasterDataManagement\Repositories\ChangeRequestRepository;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\FieldRepository;
use Webkul\MasterDataManagement\Repositories\QualityIssueRepository;
use Webkul\MasterDataManagement\Repositories\RecordMergeRepository;
use Webkul\MasterDataManagement\Repositories\RecordRepository;
use Webkul\MasterDataManagement\Repositories\XrefRepository;
use Webkul\MasterDataManagement\Security\EntityTypePermissions;
use Webkul\MasterDataManagement\Services\HierarchyService;
use Webkul\MasterDataManagement\Services\LineageService;
use Webkul\MasterDataManagement\Services\RecordFiles;
use Webkul\MasterDataManagement\Services\RecordFormBuilder;
use Webkul\MasterDataManagement\Services\RecordPresenter;
use Webkul\MasterDataManagement\Services\RecordWriter;
use Webkul\MasterDataManagement\ValueObjects\RecordWriteResult;
use Webkul\MasterDataManagement\ValueObjects\SourceContext;
use Webkul\User\Models\Admin;

class RecordController extends Controller
{
    use PagesRecordOptions;
    use ResolvesAdmin, RespondsWithRedirect;

    public function __construct(
        protected RecordRepository $recordRepository,
        protected XrefRepository $xrefRepository,
        protected RecordWriter $recordWriter,
        protected HierarchyService $hierarchyService,
        protected LineageService $lineageService,
        protected RecordFormBuilder $recordFormBuilder,
        protected RecordFiles $recordFiles,
        protected CompletenessCalculator $completenessCalculator,
        protected QualityIssueRepository $qualityIssueRepository,
        protected IssuePresenter $issuePresenter,
        protected ChangeRequestRepository $changeRequestRepository,
        protected RecordPresenter $recordPresenter,
        protected FieldRepository $fieldRepository,
        protected EntityTypeRepository $entityTypeRepository,
        protected EntityTypePermissions $entityTypePermissions,
        protected RecordMergeRepository $recordMergeRepository,
    ) {}

    /**
     * The most change requests the record page lists.
     */
    protected const int CHANGE_REQUEST_LIMIT = 20;

    /**
     * The field types whose values are codes of the field's code list.
     */
    protected const array CODE_FIELD_TYPES = ['select', 'multiselect'];

    /**
     * The entity types the records title picker offers, one page at a time.
     */
    public function typeOptions(SelectOptionsRequest $request): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('masterdata.records'), 403);

        $page = $request->pageNumber();

        $types = $this->pageOfSwitchableTypes((string) $request->term(), $page, SelectOptionsRequest::PER_PAGE);

        return new JsonResponse([
            'options' => collect($types->items())->map(fn (EntityType $type): array => [
                'id'    => $type->code,
                'label' => $type->name ?: $type->code,
                'url'   => route('admin.masterdata.records.index', $type->code),
            ])->all(),
            'page'     => $page,
            'lastPage' => $types->hasMorePages() ? $page + 1 : $page,
        ]);
    }

    /**
     * Display the records of an entity type.
     */
    public function index(Request $request, EntityType $entityType): View|JsonResponse
    {
        Gate::authorize('masterdata.records.viewAny', $entityType);

        if ($request->ajax()) {
            return resolve(RecordDataGrid::class)->toJson();
        }

        return view('masterdata::records.index', [
            'entityType'    => $entityType,
            'canSwitchType' => $this->pageOfSwitchableTypes('', 1, 1)->hasMorePages(),
            'canCreate'     => $entityType->status === EntityTypeStatus::Active && Gate::allows('masterdata.records.create', $entityType),
            'topLevelUrl'   => $entityType->is_hierarchical && in_array((int) $entityType->id, $this->hierarchyService->allowedParentTypeIds($entityType), true)
                ? $this->recordPresenter->childrenUrl($entityType, RecordParentRequest::ROOT)
                : null,
        ]);
    }

    /**
     * Show the form that creates a record of the entity type.
     */
    public function create(EntityType $entityType): View
    {
        $this->authorizeCreate($entityType);

        return view('masterdata::records.create', [
            'entityType' => $entityType,
            'groups'     => $this->recordFormBuilder->groups($entityType),
            'codeMode'   => $this->recordFormBuilder->codeMode($entityType),
            'labelField' => $this->recordFormBuilder->labelField($entityType),
            'rootOption' => $this->recordPresenter->rootOption(),
        ]);
    }

    /**
     * Create a record of the entity type through the writer.
     *
     * @throws ValidationException
     */
    public function store(RecordRequest $request, EntityType $entityType): JsonResponse
    {
        $this->authorizeCreate($entityType);

        $result = $this->recordFiles->receive($entityType, $this->writerInput($request, $entityType), fn (array $input) => $this->recordWriter->submitCreate(
            $entityType,
            $input,
            $this->admin(),
            new SourceContext('admin'),
        ));

        if ($result->isPending()) {
            return $this->pendingResponse(bouncer()->hasPermission('masterdata.approvals') && $result->gate->reference !== null
                ? route('admin.masterdata.approvals.show', (int) $result->gate->reference)
                : route('admin.masterdata.records.index', $entityType->code));
        }

        $record = $result->record;

        $message = trans('masterdata::app.records.create-success');

        return $this->redirectResponse(route('admin.masterdata.records.edit', $record->uuid), $message);
    }

    /**
     * Display one record, as a form when the admin may edit it and it is still draft or active.
     *
     * A merged record opens its surviving record instead; an unknown or invisible uuid is a 404,
     * and a record of an entity type the role is not granted is a 403.
     */
    public function edit(Request $request, string $uuid): View
    {
        $record = $this->recordRepository->findByUuid($uuid) ?? abort(404);

        $this->authorize('view', $record);

        $record->load(['entityType.translations', 'entityType.dataOwner:id,name']);

        $xrefs = $this->xrefRepository->entriesForRecord($record->id);

        $hierarchy = $this->recordPresenter->hierarchy($record);

        $live = in_array($record->status, [RecordStatus::Draft, RecordStatus::Active], true);

        $editable = $live && Gate::allows('update', $record);

        $canMerge = Gate::allows('merge', $record);

        $locale = $this->recordFormBuilder->editLocale($request->string('locale')->toString() ?: null);

        $locales = $editable && $this->recordFormBuilder->hasLocalizedFields($record->entityType)
            ? $this->recordFormBuilder->editableLocales()
            : [];

        return view('masterdata::records.edit', [
            'record'           => $record,
            'editable'         => $editable,
            'canLinkXrefs'     => $editable,
            'retirable'        => $live && Gate::allows('delete', $record),
            'reactivatable'    => $record->status === RecordStatus::Retired && Gate::allows('delete', $record),
            'erasable'         => $record->status === RecordStatus::Retired && Gate::allows('erase', $record),
            'mergeable'        => $live && $canMerge,
            'canUnmerge'       => $canMerge,
            'merges'           => $this->recordMergeRepository->activeForSurvivor((int) $record->id),
            'groups'           => $editable ? $this->recordFormBuilder->groups($record->entityType, $record, $locale) : [],
            'locale'           => $locale,
            'locales'          => count($locales) > 1 ? $locales : [],
            'labelField'       => $this->recordFormBuilder->labelField($record->entityType),
            'otherValues'      => $this->recordFormBuilder->otherValues($record->entityType, $record),
            'valueRows'        => $this->recordPresenter->valueRows($record),
            'xrefs'            => $xrefs,
            'hierarchy'        => $hierarchy,
            'childTypes'       => $hierarchy === null ? [] : $this->recordPresenter->childTypeLinks($record, $this->visibleEntityTypes()),
            'relations'        => $this->recordPresenter->relations($record),
            'lineage'          => $this->lineageService->forRecord($record, $xrefs, $hierarchy['ancestors'] ?? null),
            'completeness'     => $this->completenessCalculator->evaluate($record->entityType, $record->values ?? []),
            'issues'           => $this->issuePresenter->forRecord($record, $this->qualityIssueRepository->involvingRecord((int) $record->id, $this->admin())),
            'canDecide'        => bouncer()->hasPermission('masterdata.quality.resolve') && Gate::allows('update', $record),
            'dataOwner'        => $record->entityType->dataOwner?->name,
            'pendingChange'    => $this->changeRequestRepository->firstPendingForRecord((int) $record->id),
            'pendingCount'     => $this->changeRequestRepository->pendingCountForRecord((int) $record->id),
            'changeRequests'   => $this->changeRequestRepository->latestForRecord((int) $record->id, self::CHANGE_REQUEST_LIMIT),
            'canViewApprovals' => bouncer()->hasPermission('masterdata.approvals'),
        ]);
    }

    /**
     * Update a record's values, label and status at the revision the editor read.
     *
     * @throws ValidationException
     */
    public function update(RecordRequest $request, string $uuid): JsonResponse
    {
        $record = $this->recordRepository->findByUuid($uuid) ?? abort(404);

        $this->authorize('update', $record);

        try {
            $result = $this->recordFiles->receive($record->entityType, $this->writerInput($request, $record->entityType), fn (array $input) => $this->recordWriter->submitUpdate(
                $record,
                $input,
                (int) $request->validated('revision'),
                $this->admin(),
                new SourceContext('admin'),
            ), $record->code);
        } catch (StaleRecordException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], JsonResponse::HTTP_CONFLICT);
        }

        $editUrl = $this->editUrl($record, $request->query('locale'));

        if ($result->isPending()) {
            return $this->pendingResponse($editUrl);
        }

        return $this->redirectResponse($editUrl, trans('masterdata::app.records.update-success'));
    }

    /**
     * Send the file a `file` or `image` field of the record holds: what a browser previews inline, anything else as a
     * download.
     */
    public function file(Request $request, string $uuid, string $fieldCode): StreamedResponse
    {
        $record = $this->recordRepository->findByUuid($uuid) ?? abort(404);

        $this->authorize('view', $record);

        $path = $this->recordFiles->path($record, $fieldCode, $request->string('locale')->toString() ?: null) ?? abort(404);

        return $this->recordFiles->send($path);
    }

    /**
     * Retire a record at the revision the editor read; a retired record stays readable but can no longer change.
     *
     * @throws ValidationException
     */
    public function retire(RecordRetireRequest $request, string $uuid): JsonResponse
    {
        $record = $this->recordRepository->findByUuid($uuid) ?? abort(404);

        $this->authorize('delete', $record);

        try {
            $result = $this->recordWriter->submitRetire($record, (int) $request->validated('revision'), $this->admin(), new SourceContext('admin'));
        } catch (StaleRecordException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], JsonResponse::HTTP_CONFLICT);
        }

        return $this->lifecycleResponse($request, $record, $result, trans('masterdata::app.records.retire-success'));
    }

    /**
     * Bring a retired record back to active at the revision the editor read; refused below a retired parent.
     *
     * @throws ValidationException
     */
    public function reactivate(RecordRetireRequest $request, string $uuid): JsonResponse
    {
        $record = $this->recordRepository->findByUuid($uuid) ?? abort(404);

        $this->authorize('delete', $record);

        try {
            $result = $this->recordWriter->submitReactivate($record, (int) $request->validated('revision'), $this->admin(), new SourceContext('admin'));
        } catch (StaleRecordException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], JsonResponse::HTTP_CONFLICT);
        }

        return $this->lifecycleResponse($request, $record, $result, trans('masterdata::app.records.reactivate.success'));
    }

    /**
     * Answer a retire or reactivate: the record page opens the record again, a grid row action only gets the message
     * so the admin stays on the grid.
     */
    protected function lifecycleResponse(RecordRetireRequest $request, Record $record, RecordWriteResult $result, string $message): JsonResponse
    {
        if ($request->validated('return_to') === RecordRetireRequest::RETURN_TO_GRID) {
            return new JsonResponse(['message' => $result->isPending() ? trans('masterdata::app.records.change-pending') : $message]);
        }

        $url = route('admin.masterdata.records.edit', $record->uuid);

        return $result->isPending() ? $this->pendingResponse($url) : $this->redirectResponse($url, $message);
    }

    /**
     * Search the records that may parent a record of the entity type, for the async parent picker, or, with `field`,
     * the records a reference field of the type may point to.
     *
     * Rows are limited to the types the entity type allows as parents (narrowed by `types[]`), to draft and active
     * records the admin may see, and, for an existing record, to records outside its own subtree.
     */
    public function options(RecordOptionsRequest $request, EntityType $entityType): JsonResponse
    {
        $field = $request->filled('field') ? $this->optionField($request, $entityType) : null;

        if (! ($field && in_array($field->type, self::CODE_FIELD_TYPES, true) && Gate::allows('masterdata.records.create', $entityType))) {
            Gate::authorize('masterdata.records.viewAny', $entityType);
        }

        if ($request->filled('field')) {
            return $this->fieldOptions($request, $field);
        }

        $record = null;

        if ($request->filled('record')) {
            $record = $this->recordRepository->findByUuid((string) $request->validated('record')) ?? abort(404);

            abort_unless((int) $record->entity_type_id === (int) $entityType->id, 404);
        }

        $typeIds = $entityType->is_hierarchical ? $this->hierarchyService->allowedParentTypeIds($entityType) : [];

        $requested = array_map(intval(...), (array) $request->validated('types', []));

        if ($requested !== []) {
            $typeIds = array_values(array_intersect($typeIds, $requested));
        }

        $uuids = array_values(array_map(strval(...), (array) $request->validated('identifiers.values', [])));

        $term = (string) $request->validated('query', '');

        $wanted = array_values(array_diff($uuids, [RecordParentRequest::ROOT]));

        $page = $this->pageOfRecords($request->integer('page', 1), fn (int $limit, Closure $skip) => $this->recordRepository
            ->parentCandidates($record, $typeIds, $limit, $this->admin(), $term, $wanted, $skip));

        $options = $page['records']->map($this->recordPresenter->option(...))->values()->all();

        $showRoot = $entityType->is_hierarchical && ($uuids === [] ? $term === '' && $page['page'] === 1 : in_array(RecordParentRequest::ROOT, $uuids, true));

        return new JsonResponse([
            'options'  => $showRoot ? [$this->recordPresenter->rootOption(), ...$options] : $options,
            'page'     => $page['page'],
            'lastPage' => $page['lastPage'],
        ]);
    }

    /**
     * The active entity types the admin may view, in display order.
     *
     * @return Collection<int, EntityType>
     */
    protected function visibleEntityTypes(): Collection
    {
        $admin = $this->admin();

        return $this->entityTypeRepository->listActive($admin instanceof Admin ? $this->entityTypePermissions->visibleEntityTypeIds($admin) : []);
    }

    /**
     * One page of the active entity types the admin may see, matching the search.
     */
    protected function pageOfSwitchableTypes(string $search, int $page, int $perPage): Paginator
    {
        $admin = $this->admin();

        return $this->entityTypeRepository->pageOfActive(
            $admin instanceof Admin ? $this->entityTypePermissions->visibleEntityTypeIds($admin) : [],
            [],
            $search,
            $page,
            $perPage,
        );
    }

    /**
     * The active reference or code list field of the type that the request asks options for.
     */
    protected function optionField(RecordOptionsRequest $request, EntityType $entityType): ?Field
    {
        return $this->fieldRepository->activeFor((int) $entityType->id)
            ->first(fn (Field $field): bool => $field->code === $request->validated('field') && in_array($field->type, ['reference', ...self::CODE_FIELD_TYPES], true));
    }

    /**
     * Search the draft and active records of the type a reference field points to, for the async reference picker,
     * or the codes of a select field's code list, for the record grid's option filter.
     */
    protected function fieldOptions(RecordOptionsRequest $request, ?Field $field): JsonResponse
    {
        abort_unless($field instanceof Field, 404);

        if ($field->type !== 'reference') {
            abort_if($field->code_list_id === null, 404);

            return new JsonResponse($this->recordFormBuilder->searchCodeOptions(
                $field,
                (string) $request->validated('query', ''),
                array_values(array_map(strval(...), (array) $request->validated('identifiers.values', []))),
                max(1, (int) $request->validated('page', 1)),
                self::PER_PAGE,
            ));
        }

        abort_if($field->reference_entity_type_id === null, 404);

        $uuids = array_values(array_map(strval(...), (array) $request->validated('identifiers.values', [])));

        $page = $this->pageOfRecords($request->integer('page', 1), fn (int $limit, Closure $skip) => $this->recordRepository->parentCandidates(
            null,
            [(int) $field->reference_entity_type_id],
            $limit,
            $this->admin(),
            (string) $request->validated('query', ''),
            $uuids,
            $skip,
        ));

        return new JsonResponse([
            'options'  => $page['records']->map($this->recordPresenter->option(...))->values()->all(),
            'page'     => $page['page'],
            'lastPage' => $page['lastPage'],
        ]);
    }

    /**
     * Move a record under another parent, or to the root, at the revision the editor read.
     *
     * Every refusal is reported on `parent`, the only field the change parent form shows.
     *
     * @throws ValidationException
     */
    public function updateParent(RecordParentRequest $request, string $uuid): JsonResponse
    {
        $record = $this->recordRepository->findByUuid($uuid) ?? abort(404);

        $this->authorize('update', $record);

        try {
            $result = $this->recordWriter->submitUpdate(
                $record,
                ['parent' => $request->validated('parent')],
                (int) $request->validated('revision'),
                $this->admin(),
                new SourceContext('admin'),
            );
        } catch (StaleRecordException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], JsonResponse::HTTP_CONFLICT);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['parent' => Arr::flatten($exception->errors())]);
        }

        if ($result->isPending()) {
            return $this->pendingResponse(route('admin.masterdata.records.edit', $record->uuid));
        }

        return new JsonResponse([
            'redirect_url' => route('admin.masterdata.records.edit', $record->uuid),
            'message'      => trans('masterdata::app.hierarchy.move-success'),
        ]);
    }

    /**
     * The record page, kept in the edited locale when that is an active locale other than the default one.
     */
    protected function editUrl(Record $record, mixed $locale): string
    {
        $locale = $this->recordFormBuilder->editLocale(is_string($locale) ? $locale : null);

        return route('admin.masterdata.records.edit', array_filter([
            'uuid'   => $record->uuid,
            'locale' => $locale === $this->recordFormBuilder->editLocale(null) ? null : $locale,
        ]));
    }

    /**
     * Collect the writer input from the form: values (normalised to the writer's shape), label, status, code, parent.
     *
     * `parent` is passed only when the form sent it, since an absent parent on update means "keep the current one".
     *
     * @return array<string, mixed>
     */
    protected function writerInput(RecordRequest $request, EntityType $type): array
    {
        $validated = $request->validated();

        $input = Arr::only($validated, ['code', 'label', 'status', 'parent']);

        if (isset($validated['values']) && is_array($validated['values'])) {
            $input['values'] = $this->recordFormBuilder->normalizeValues($type, $validated['values']);
        }

        if (array_key_exists('code', $input) && ($input['code'] === null || $input['code'] === '')) {
            unset($input['code']);
        }

        return $input;
    }

    /**
     * Refuse the create form and store for an entity type that is not active or that the admin may not create in.
     */
    protected function authorizeCreate(EntityType $entityType): void
    {
        abort_unless($entityType->status === EntityTypeStatus::Active, 404);

        Gate::authorize('masterdata.records.create', $entityType);
    }
}

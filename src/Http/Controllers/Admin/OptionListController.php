<?php

namespace Webkul\MasterDataManagement\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\MasterDataManagement\Http\Requests\EntityTypeOptionsRequest;
use Webkul\MasterDataManagement\Http\Requests\FormOptionsRequest;
use Webkul\MasterDataManagement\Http\Requests\SourceCodeOptionsRequest;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Security\EntityTypePermissions;
use Webkul\MasterDataManagement\Services\EntityTypeFormOptions;

/**
 * Pages the dropdowns that screens outside the entity type and source system pages offer.
 */
class OptionListController extends Controller
{
    protected const int PER_PAGE = 20;

    /**
     * The screens that name any entity type; the others offer only the types the admin may view.
     */
    protected const array UNRESTRICTED = ['access', 'webhooks'];

    public function __construct(
        protected EntityTypeRepository $entityTypeRepository,
        protected SourceSystemRepository $sourceSystemRepository,
        protected EntityTypePermissions $entityTypePermissions,
        protected EntityTypeFormOptions $entityTypeFormOptions,
    ) {}

    /**
     * One page of the admins, custom roles or parent types a form dropdown offers.
     */
    public function formOptions(FormOptionsRequest $request): JsonResponse
    {
        $for = (string) $request->validated('for');
        $term = (string) $request->validated('query', '');
        $page = (int) $request->validated('page', 1);

        if ($for === 'parents') {
            $except = $request->validated('except');

            return new JsonResponse($this->entityTypeRepository->searchOptions($term, [], $page, self::PER_PAGE, $except === null ? null : (int) $except));
        }

        $options = $for === 'access-role'
            ? $this->entityTypeFormOptions->rolePage($term, $page, self::PER_PAGE)
            : $this->entityTypeFormOptions->adminPage($term, $page, self::PER_PAGE);

        if ($for === 'owner' && $page === 1 && $term === '') {
            array_unshift($options['options'], $this->entityTypeFormOptions->noOwnerOption());
        }

        return new JsonResponse($options);
    }

    /**
     * One page of the active entity types, keyed by code for webhook filters and by id elsewhere.
     */
    public function entityTypes(EntityTypeOptionsRequest $request): JsonResponse
    {
        $for = (string) $request->validated('for');
        $term = (string) $request->validated('query', '');
        $page = (int) $request->validated('page', 1);

        $types = $this->entityTypeRepository->pageOfActive(
            in_array($for, self::UNRESTRICTED, true) ? null : $this->entityTypePermissions->visibleEntityTypeIds(auth()->guard('admin')->user()),
            [],
            $term,
            $page,
            self::PER_PAGE,
        );

        $options = array_map(fn (EntityType $type): array => [
            'id'    => $for === 'webhooks' ? $type->code : (int) $type->id,
            'label' => $type->name ?: $type->code,
        ], $types->items());

        if ($for === 'access' && $page === 1 && $term === '') {
            array_unshift($options, ['id' => '', 'label' => trans('masterdata::app.access.form.any-entity-type')]);
        }

        return new JsonResponse([
            'options'  => $options,
            'page'     => $page,
            'lastPage' => $types->hasMorePages() ? $page + 1 : $page,
        ]);
    }

    /**
     * One page of the active source systems keyed by code, for the webhook filter.
     */
    public function sourceCodes(SourceCodeOptionsRequest $request): JsonResponse
    {
        return new JsonResponse($this->sourceSystemRepository->searchCodeOptions(
            (string) $request->validated('query', ''),
            [],
            (int) $request->validated('page', 1),
            self::PER_PAGE,
        ));
    }
}

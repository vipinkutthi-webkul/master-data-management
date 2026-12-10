<?php

namespace Webkul\MasterDataManagement\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\MasterDataManagement\DataGrids\QualityCompletenessDataGrid;
use Webkul\MasterDataManagement\DataGrids\QualityIssueDataGrid;
use Webkul\MasterDataManagement\Enums\QualityIssueStatus;
use Webkul\MasterDataManagement\Http\Controllers\Concerns\ResolvesAdmin;
use Webkul\MasterDataManagement\Http\Controllers\Concerns\RespondsWithRedirect;
use Webkul\MasterDataManagement\Http\Requests\QualityDecisionRequest;
use Webkul\MasterDataManagement\Http\Requests\QualityScanRequest;
use Webkul\MasterDataManagement\Jobs\RunQualityScan;
use Webkul\MasterDataManagement\Models\QualityIssue;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\QualityIssueRepository;

/**
 * The data quality page: the completeness and issues grids, queued scans and steward decisions.
 *
 * Rows are limited to the entity types the role may view; deciding an issue also needs edit on its record.
 */
class QualityController extends Controller
{
    use ResolvesAdmin, RespondsWithRedirect;

    public function __construct(
        protected EntityTypeRepository $entityTypeRepository,
        protected QualityIssueRepository $qualityIssueRepository,
    ) {}

    /**
     * Show the completeness tab or the issues tab, each backed by its own grid.
     */
    public function index(Request $request): View|JsonResponse
    {
        abort_unless(bouncer()->hasPermission('masterdata.quality'), 403);

        $tab = $request->query('tab') === 'issues' ? 'issues' : 'completeness';

        if ($request->ajax()) {
            return resolve($tab === 'issues' ? QualityIssueDataGrid::class : QualityCompletenessDataGrid::class)->toJson();
        }

        return view('masterdata::quality.index', ['tab' => $tab]);
    }

    /**
     * Queue a quality scan of an entity type.
     */
    public function scan(QualityScanRequest $request, int $id): JsonResponse
    {
        $type = $this->entityTypeRepository->findOrFail($id);

        Gate::authorize('masterdata.records.viewAny', $type);

        dispatch(new RunQualityScan((int) $type->id));

        $message = trans('masterdata::app.quality.scan.queued', ['type' => $type->name ?: $type->code]);

        return new JsonResponse(['message' => $message]);
    }

    /**
     * Mark an open issue resolved.
     */
    public function resolve(QualityDecisionRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, $id, QualityIssueStatus::Resolved, trans('masterdata::app.quality.resolve-success'));
    }

    /**
     * Mark an open issue ignored, so later scans keep it closed.
     */
    public function ignore(QualityDecisionRequest $request, int $id): JsonResponse
    {
        return $this->decide($request, $id, QualityIssueStatus::Ignored, trans('masterdata::app.quality.ignore-success'));
    }

    /**
     * Record the steward's decision on an open issue of a record the admin may edit.
     */
    protected function decide(QualityDecisionRequest $request, int $id, QualityIssueStatus $status, string $message): JsonResponse
    {
        $issue = $this->qualityIssueRepository->find($id);

        abort_unless($issue instanceof QualityIssue, 404);

        Gate::authorize('update', $issue->record);

        if (! $issue->isOpen()) {
            return new JsonResponse(['message' => trans('masterdata::app.quality.not-open')], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $admin = $this->admin() ?? abort(403);

        $this->qualityIssueRepository->decide($issue, $status, (int) $admin->id);

        if ($request->validated('return_to') === QualityDecisionRequest::RETURN_TO_RECORD) {
            return $this->redirectResponse(route('admin.masterdata.records.edit', (string) $request->validated('record')), $message);
        }

        return new JsonResponse(['message' => $message]);
    }
}

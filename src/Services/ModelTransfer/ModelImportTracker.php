<?php

namespace Webkul\MasterDataManagement\Services\ModelTransfer;

use Webkul\DataTransfer\Contracts\JobTrack;
use Webkul\DataTransfer\Helpers\AbstractJob;
use Webkul\DataTransfer\Repositories\JobInstancesRepository;
use Webkul\DataTransfer\Repositories\JobTrackRepository;
use Webkul\DataTransfer\Services\JobLogger;

/**
 * Records a background model import in the Data Transfer tracker as a system job, so admins can follow it there. A
 * system job has no job instance screen of its own, so the tracker row only offers the view action.
 */
class ModelImportTracker
{
    public const string JOB_CODE = 'masterdata_model_import';

    public const string ENTITY_TYPE = 'masterdata_model';

    public function __construct(
        protected JobInstancesRepository $jobInstancesRepository,
        protected JobTrackRepository $jobTrackRepository,
        protected ModelImportBatches $batches,
    ) {}

    /**
     * Add a pending tracker row for an upload, first failing the rows whose stored upload expired unprocessed.
     */
    public function open(int $adminId): JobTrack
    {
        $this->failStale();

        $instance = $this->jobInstancesRepository->findOneByField('code', self::JOB_CODE) ?? $this->jobInstancesRepository->create([
            'type'                  => 'system',
            'action'                => 'update',
            'code'                  => self::JOB_CODE,
            'entity_type'           => self::ENTITY_TYPE,
            'validation_strategy'   => 'stop-on-errors',
            'allowed_errors'        => 0,
            'field_separator'       => ',',
            'file_path'             => '',
            'images_directory_path' => '',
            'filters'               => '',
        ]);

        return $this->jobTrackRepository->create([
            'state'               => AbstractJob::STATE_PENDING,
            'type'                => $instance->type,
            'action'              => $instance->action,
            'validation_strategy' => $instance->validation_strategy,
            'allowed_errors'      => $instance->allowed_errors,
            'field_separator'     => $instance->field_separator,
            'file_path'           => $instance->file_path,
            'meta'                => $instance->toArray(),
            'job_instances_id'    => $instance->id,
            'user_id'             => $adminId,
        ]);
    }

    public function start(int $trackId): void
    {
        $this->jobTrackRepository->update(['state' => AbstractJob::STATE_PROCESSING, 'started_at' => now(), 'summary' => []], $trackId);

        JobLogger::make($trackId)->info(trans('data_transfer::app.job.started'));
    }

    /**
     * @param  array{created: int, updated: int, published: int}  $totals
     * @param  list<string>  $warnings
     */
    public function complete(int $trackId, array $totals, array $warnings = []): void
    {
        $this->jobTrackRepository->update([
            'state'                => AbstractJob::STATE_COMPLETED,
            'processed_rows_count' => $totals['created'] + $totals['updated'],
            'summary'              => ['created' => $totals['created'], 'updated' => $totals['updated']],
            'completed_at'         => now(),
        ], $trackId);

        foreach ($warnings as $warning) {
            JobLogger::make($trackId)->warning($warning);
        }

        JobLogger::make($trackId)->info(trans('data_transfer::app.job.completed'));
    }

    /**
     * @param  list<string>  $errors
     */
    public function fail(int $trackId, array $errors): void
    {
        $this->jobTrackRepository->update([
            'state'        => AbstractJob::STATE_FAILED,
            'errors'       => $errors,
            'errors_count' => count($errors),
            'completed_at' => now(),
        ], $trackId);

        $this->batches->failOpen($trackId);

        foreach (array_slice($errors, 0, 20) as $error) {
            JobLogger::make($trackId, 'error')->error($error);
        }
    }

    /**
     * Fail pending rows older than the stored upload's lifetime: their file is gone, so the job can only report that.
     */
    protected function failStale(): void
    {
        $this->jobTrackRepository->getModel()->newQuery()
            ->where('type', 'system')
            ->where('state', AbstractJob::STATE_PENDING)
            ->whereHas('jobInstance', fn ($query) => $query->where('code', self::JOB_CODE))
            ->where('created_at', '<', now()->subSeconds(ModelImportStore::TTL_SECONDS))
            ->update([
                'state'        => AbstractJob::STATE_FAILED,
                'errors'       => json_encode([trans('masterdata::app.model-transfer.notification.failed.expired')]),
                'errors_count' => 1,
                'completed_at' => now(),
            ]);
    }
}

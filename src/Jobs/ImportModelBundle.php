<?php

namespace Webkul\MasterDataManagement\Jobs;

use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelBundleImporter;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelBundleValidator;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelImportBatches;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelImportNotifier;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelImportPlan;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelImportTracker;
use Webkul\User\Models\Admin;

/**
 * Validates and imports an uploaded model bundle in the background, then tells the admin who uploaded it how it went.
 * The upload is removed whatever happens. Only one bundle imports at a time, and a late redelivery of a job that is
 * still running on another worker stays silent instead of reporting a failure.
 */
class ImportModelBundle implements ShouldQueue
{
    use Queueable;

    public const string DIRECTORY = 'masterdata/model-imports';

    public const string LOCK_PREFIX = 'masterdata-model-import-run:';

    public const int REPORTED_ERRORS = 5;

    /**
     * Releases by the overlap lock count as attempts, so the attempt limit is off and the job ends after its first
     * exception or when it has waited out `retryUntil()`.
     */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $path,
        public bool $publish,
        public int $adminId,
        public int $trackId,
    ) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(2);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('masterdata-model-import')->releaseAfter(30)->expireAfter(3600)];
    }

    public function handle(ModelBundleImporter $importer, ModelImportNotifier $notifier, ModelImportTracker $tracker, ModelImportBatches $batches, ModelBundleValidator $validator): void
    {
        $lock = Cache::lock($this->lockKey(), $this->timeout + 100);

        if (! $lock->get()) {
            return;
        }

        $disk = Storage::disk('private');

        $tracker->start($this->trackId);

        try {
            $admin = Admin::query()->find($this->adminId);

            if (! $admin instanceof Admin || ! $this->mayImport($admin)) {
                $this->abort($tracker, $notifier, trans('masterdata::app.model-transfer.notification.failed.denied'));

                return;
            }

            if (! $disk->exists($this->path)) {
                $this->abort($tracker, $notifier, trans('masterdata::app.model-transfer.notification.failed.expired'));

                return;
            }

            try {
                $bundle = $importer->decode((string) $disk->get($this->path));

                $validator->precheck($bundle);

                $progress = $batches->plan($this->trackId, $bundle, $this->publish);

                $progress->begin(ModelImportPlan::VALIDATE, 0);

                $validated = $importer->validate($bundle);

                $progress->end(ModelImportPlan::VALIDATE, 0);
            } catch (ValidationException $exception) {
                $this->refuse($exception, $notifier, $tracker);

                return;
            }

            $result = $importer->importChunked($validated, $this->publish, $admin, $progress);

            $tracker->complete($this->trackId, $result->totals(), $result->warnings);

            $notifier->finished($this->adminId, $this->trackId, $result->totals());
        } finally {
            $disk->delete($this->path);

            $lock->release();
        }
    }

    /**
     * Report a crash or a timeout, unless the failure is a late redelivery of an import another worker is still running.
     */
    public function failed(Throwable $exception): void
    {
        $lock = Cache::lock($this->lockKey(), $this->timeout + 100);

        if ($exception instanceof TimeoutExceededException) {
            $lock->forceRelease();
        }

        if (! $lock->get() && $exception instanceof MaxAttemptsExceededException) {
            return;
        }

        Log::error('The model import failed.', ['upload' => basename($this->path), 'admin_id' => $this->adminId, 'exception' => $exception]);

        try {
            $message = trans('masterdata::app.model-transfer.notification.failed.description');

            resolve(ModelImportTracker::class)->fail($this->trackId, [$message]);

            resolve(ModelImportNotifier::class)->failed($this->adminId, $this->trackId, $message);
        } finally {
            Storage::disk('private')->delete($this->path);

            $lock->forceRelease();
        }
    }

    /**
     * Keep the full error list in a report the notification links to, and name the first few in the notification.
     */
    protected function refuse(ValidationException $exception, ModelImportNotifier $notifier, ModelImportTracker $tracker): void
    {
        $messages = [];

        foreach ($exception->errors() as $path => $errors) {
            foreach ($errors as $error) {
                $messages[] = trans('masterdata::app.model-transfer.errors.at-path', ['path' => $path, 'message' => $error]);
            }
        }

        $report = pathinfo($this->path, PATHINFO_FILENAME);

        Storage::disk('private')->put(self::DIRECTORY.'/'.$report.'.errors.txt', implode("\n", $messages)."\n");

        $tracker->fail($this->trackId, array_slice($messages, 0, 100));

        $notifier->refused($this->adminId, array_slice($messages, 0, self::REPORTED_ERRORS), count($messages), $report);
    }

    /**
     * Record and report an import that could not start.
     */
    protected function abort(ModelImportTracker $tracker, ModelImportNotifier $notifier, string $message): void
    {
        $tracker->fail($this->trackId, [$message]);

        $notifier->failed($this->adminId, $this->trackId, $message);
    }

    /**
     * Whether the admin still holds the import permission when the job runs, not only when it was queued.
     */
    protected function mayImport(Admin $admin): bool
    {
        return $admin->role?->permission_type === 'all' || $admin->hasPermission('masterdata.entity_types.model_import');
    }

    protected function lockKey(): string
    {
        return self::LOCK_PREFIX.pathinfo($this->path, PATHINFO_FILENAME);
    }
}

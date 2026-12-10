<?php

namespace Webkul\MasterDataManagement\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Webkul\Attribute\Models\AttributeOptionProxy;
use Webkul\DataTransfer\Helpers\Importers\Product\Importer as ProductImporter;
use Webkul\DataTransfer\Models\JobTrackProxy;
use Webkul\MasterDataManagement\Console\Commands\DemoManufacturingCommand;
use Webkul\MasterDataManagement\Console\Commands\ImportCommand;
use Webkul\MasterDataManagement\Console\Commands\InstallCommand;
use Webkul\MasterDataManagement\Console\Commands\ModelExportCommand;
use Webkul\MasterDataManagement\Console\Commands\ModelImportCommand;
use Webkul\MasterDataManagement\Console\Commands\PruneIdempotencyKeys;
use Webkul\MasterDataManagement\Console\Commands\QualityScanCommand;
use Webkul\MasterDataManagement\Console\Commands\QualitySnapshotCommand;
use Webkul\MasterDataManagement\Console\Commands\TemplateInstallCommand;
use Webkul\MasterDataManagement\Contracts\ChangeGate;
use Webkul\MasterDataManagement\Contracts\CodeLookup;
use Webkul\MasterDataManagement\Contracts\ExportDestination;
use Webkul\MasterDataManagement\Demo\Providers\MasterDataDemoServiceProvider;
use Webkul\MasterDataManagement\Enums\RecordWebhookEvent;
use Webkul\MasterDataManagement\Events\ChangeRequestBatchSubmitted;
use Webkul\MasterDataManagement\Events\ChangeRequestDecided;
use Webkul\MasterDataManagement\Events\ChangeRequestSubmitted;
use Webkul\MasterDataManagement\Events\CodeListPublished;
use Webkul\MasterDataManagement\Events\RecordCreated;
use Webkul\MasterDataManagement\Events\RecordErased;
use Webkul\MasterDataManagement\Events\RecordMerged;
use Webkul\MasterDataManagement\Events\RecordRetired;
use Webkul\MasterDataManagement\Events\RecordUnmerged;
use Webkul\MasterDataManagement\Events\RecordUpdated;
use Webkul\MasterDataManagement\Events\RecordXrefsChanged;
use Webkul\MasterDataManagement\Events\SchemaPublished;
use Webkul\MasterDataManagement\Export\FilesystemDiskDestination;
use Webkul\MasterDataManagement\FieldTypes\FieldTypeRegistry;
use Webkul\MasterDataManagement\FieldTypes\MeasurementType;
use Webkul\MasterDataManagement\Http\Middleware\IdempotentRequest;
use Webkul\MasterDataManagement\Http\ViewComposers\RecordPlacementsComposer;
use Webkul\MasterDataManagement\Http\ViewComposers\RoleAccessCardComposer;
use Webkul\MasterDataManagement\Http\ViewComposers\WebhookFiltersCardComposer;
use Webkul\MasterDataManagement\Importers\Product\ReferenceAwareImporter;
use Webkul\MasterDataManagement\Importers\Product\ReferenceImporterBase;
use Webkul\MasterDataManagement\Jobs\CaptureQualitySnapshots;
use Webkul\MasterDataManagement\Jobs\QueueDueCodeListSyncs;
use Webkul\MasterDataManagement\Listeners\AddImportReviewCounts;
use Webkul\MasterDataManagement\Listeners\DeletePrincipalAccessGrants;
use Webkul\MasterDataManagement\Listeners\EvaluateRecordQuality;
use Webkul\MasterDataManagement\Listeners\LinkApprovedImportXref;
use Webkul\MasterDataManagement\Listeners\LinkApprovedMatchCandidate;
use Webkul\MasterDataManagement\Listeners\NotifyChangeRequestApprovers;
use Webkul\MasterDataManagement\Listeners\NotifyChangeRequestBatchApprovers;
use Webkul\MasterDataManagement\Listeners\NotifyChangeRequestRequester;
use Webkul\MasterDataManagement\Listeners\QueueCodeListOptionSync;
use Webkul\MasterDataManagement\Listeners\QueueQualityScan;
use Webkul\MasterDataManagement\Listeners\QueueRecordMatch;
use Webkul\MasterDataManagement\Listeners\QueueRecordWebhook;
use Webkul\MasterDataManagement\Listeners\SaveMasterDataReferenceAfterCreate;
use Webkul\MasterDataManagement\Listeners\SyncRoleAccessGrants;
use Webkul\MasterDataManagement\Listeners\SyncWebhookRecordFilters;
use Webkul\MasterDataManagement\Listeners\ValidateMasterDataReferenceBeforeCreate;
use Webkul\MasterDataManagement\Models\FieldProxy;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Observers\FieldObserver;
use Webkul\MasterDataManagement\Observers\ImportTrackObserver;
use Webkul\MasterDataManagement\Observers\ProductReferenceObserver;
use Webkul\MasterDataManagement\Scopes\HideRetiredAttributeOptions;
use Webkul\MasterDataManagement\Security\AccessGrantResolver;
use Webkul\MasterDataManagement\Security\EntityTypePermissions;
use Webkul\MasterDataManagement\Security\RecordPolicy;
use Webkul\MasterDataManagement\Services\DatabaseCodeLookup;
use Webkul\MasterDataManagement\Services\MeasurementFamilies;
use Webkul\MasterDataManagement\Services\NativeChangeGate;
use Webkul\MasterDataManagement\Services\RecordFiles;
use Webkul\MasterDataManagement\Services\RecordWebhookBuffer;
use Webkul\Measurement\Providers\MeasurementServiceProvider;
use Webkul\Product\Models\Product;
use Webkul\Theme\ViewRenderEventManager;
use Webkul\Webhook\Providers\WebhookServiceProvider;
use Webkul\Webhook\Registry\EventRegistry;

class MasterDataServiceProvider extends ServiceProvider
{
    /**
     * Job types of platform features that stay available in master data mode.
     */
    protected const array PLATFORM_JOB_TYPES = ['users', 'roles', 'locales', 'channels', 'currencies'];

    /**
     * System Settings rows that only the catalog uses.
     */
    protected const array CATALOG_SETTINGS = ['digital_product_passport', 'system.completeness'];

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        $this->app['router']->aliasMiddleware('masterdata.idempotent', IdempotentRequest::class);

        Route::middleware('web')->group(__DIR__.'/../Routes/admin.php');

        Route::prefix('api')
            ->middleware('api')
            ->group(__DIR__.'/../Routes/api.php');

        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');

        $this->loadTranslationsFrom(__DIR__.'/../Resources/lang', 'masterdata');

        $this->loadViewsFrom(__DIR__.'/../Resources/views', 'masterdata');

        Blade::anonymousComponentPath(__DIR__.'/../Resources/views/components', 'masterdata');

        $this->registerAuthorization();

        $this->registerOptionalFieldTypes();

        $this->registerListeners();

        $this->registerRoleAccessCard();

        $this->registerWebhooks();

        $this->registerImportSamples();

        $this->tagUntaggedJobTypesAsCatalog();

        $this->app->booted(fn () => $this->tagCatalogSettingsRows());

        AttributeOptionProxy::modelClass()::addGlobalScope(new HideRetiredAttributeOptions);

        $this->registerRetiredOptionNotice();

        $this->registerModelExportDownload();

        $this->registerAttributeCodeListCard();

        FieldProxy::modelClass()::observe(FieldObserver::class);

        Product::observe(ProductReferenceObserver::class);

        $this->app->booted($this->registerReferenceAwareImporter(...));

        JobTrackProxy::modelClass()::observe(ImportTrackObserver::class);

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, DemoManufacturingCommand::class, ImportCommand::class, QualityScanCommand::class, QualitySnapshotCommand::class, PruneIdempotencyKeys::class, TemplateInstallCommand::class, ModelExportCommand::class, ModelImportCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PruneIdempotencyKeys::class)->daily()->withoutOverlapping()->onOneServer();

            $schedule->job(new CaptureQualitySnapshots)->daily()->withoutOverlapping()->onOneServer();

            $schedule->job(new QueueDueCodeListSyncs)->daily()->onOneServer();

            $this->scheduleImports($schedule);
        });
    }

    /**
     * Offer the file of a model export on its job tracker page; core shows a download only for its own export jobs.
     */
    protected function registerModelExportDownload(): void
    {
        Event::listen(
            'unopim.admin.settings.data_transfer.tracker.job.state.completed.after',
            fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::model-transfer._download'),
        );
    }

    /**
     * Show a bracketed notice under a product select or multiselect field that holds an option retired in its code list.
     */
    protected function registerRetiredOptionNotice(): void
    {
        foreach (['select', 'multiselect'] as $type) {
            Event::listen(
                'unopim.admin.products.dynamic-attribute-fields.control.'.$type.'.after',
                fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::catalog.products.retired-option-notice'),
            );
        }
    }

    /**
     * Show the code list behind an attribute, and the options it retired, on the attribute edit page, in the right column below Configuration.
     */
    protected function registerAttributeCodeListCard(): void
    {
        Event::listen(
            'unopim.admin.catalog.attributes.edit.card.accordian.configuration.configuration.after',
            fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::catalog.attributes.edit-code-list'),
        );

        Event::listen(
            'unopim.admin.catalog.attributes.edit.card.accordian.configuration.configuration.after',
            fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::catalog.attributes.edit-reference'),
        );

        Event::listen(
            'unopim.admin.products.dynamic-attribute-fields.control.master_data_reference.before',
            fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::catalog.products.edit-reference'),
        );

        Event::listen(
            'unopim.admin.catalog.attributes.create.card.general.before',
            fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::catalog.attributes.create'),
        );

        Event::listen(
            'unopim.admin.catalog.attributes.quick_create.type_fields.after',
            fn (ViewRenderEventManager $manager) => $manager->addTemplate('masterdata::catalog.attributes.quick-create'),
        );
    }

    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->register(ModuleServiceProvider::class);

        $this->app->register(MasterDataDemoServiceProvider::class);

        $this->registerConfig();

        $this->app->bind(ChangeGate::class, fn ($app) => $app->make($app['config']->get('masterdata.change_gate', NativeChangeGate::class)));

        $this->app->bind(ExportDestination::class, FilesystemDiskDestination::class);

        $this->app->scoped(EntityTypePermissions::class);

        $this->app->scoped(AccessGrantResolver::class);

        $this->app->scoped(RecordWebhookBuffer::class);

        $this->app->scoped(CodeLookup::class, DatabaseCodeLookup::class);

        $this->app->scoped(FieldTypeRegistry::class);

        $this->app->scoped(MeasurementFamilies::class);

        $this->app->scoped(RecordFiles::class);
    }

    /**
     * Register the record policy and the abilities whose subject is an entity type.
     */
    protected function registerAuthorization(): void
    {
        Gate::policy(Record::class, RecordPolicy::class);

        Gate::define('masterdata.records.viewAny', [RecordPolicy::class, 'viewAny']);

        Gate::define('masterdata.records.create', [RecordPolicy::class, 'create']);
    }

    /**
     * Register the listeners: record writes re-check quality, a schema publish queues a scan, an approved create from
     * the match inbox links its inbox row, an approved imported create links its external id, and a finished import
     * reports the changes it held for approval and the rows it refused; a held change, or a batch of them, notifies its
     * approvers and a decision notifies the requester.
     */
    protected function registerListeners(): void
    {
        Event::listen([RecordCreated::class, RecordUpdated::class, RecordRetired::class, RecordXrefsChanged::class], EvaluateRecordQuality::class);

        Event::listen([RecordCreated::class, RecordUpdated::class], QueueRecordMatch::class);

        Event::listen(SchemaPublished::class, QueueQualityScan::class);

        Event::listen(CodeListPublished::class, QueueCodeListOptionSync::class);

        Event::listen('catalog.attribute.create.before', ValidateMasterDataReferenceBeforeCreate::class.'@handle');

        Event::listen('catalog.attribute.create.after', SaveMasterDataReferenceAfterCreate::class.'@handle');

        Event::listen(ChangeRequestSubmitted::class, NotifyChangeRequestApprovers::class);

        Event::listen(ChangeRequestBatchSubmitted::class, NotifyChangeRequestBatchApprovers::class);

        Event::listen(ChangeRequestDecided::class, NotifyChangeRequestRequester::class);

        Event::listen(ChangeRequestDecided::class, LinkApprovedMatchCandidate::class);

        Event::listen(ChangeRequestDecided::class, LinkApprovedImportXref::class);

        Event::listen('data_transfer.imports.completed', AddImportReviewCounts::class);

        Event::listen('unopim.admin.settings.data_transfer.exports.create.card.scope.after', function (ViewRenderEventManager $viewRenderEventManager): void {
            $viewRenderEventManager->addTemplate('masterdata::exports.create-filters-card');
        });

        Event::listen('unopim.admin.settings.data_transfer.tracker.job.state.completed.after', function (ViewRenderEventManager $viewRenderEventManager): void {
            if (AddImportReviewCounts::isMasterDataImport($viewRenderEventManager->getParam('meta')['entity_type'] ?? null)) {
                $viewRenderEventManager->addTemplate('masterdata::imports.tracker-summary');
            }
        });
    }

    /**
     * Add the "Master data access" card to the core role create and edit forms, save it with the role, and drop the
     * grants of a deleted role or admin.
     */
    protected function registerRoleAccessCard(): void
    {
        View::composer('masterdata::access.role-card', RoleAccessCardComposer::class);
        View::composer('masterdata::records._hierarchies', RecordPlacementsComposer::class);

        Event::listen(['user.role.create.before', 'user.role.update.before'], [SyncRoleAccessGrants::class, 'validate']);

        Event::listen(['user.role.create.after', 'user.role.update.after'], [SyncRoleAccessGrants::class, 'handle']);

        Event::listen('user.role.delete.after', [DeletePrincipalAccessGrants::class, 'role']);

        Event::listen('user.admin.delete.after', [DeletePrincipalAccessGrants::class, 'admin']);

        Event::listen(
            ['unopim.admin.settings.roles.create.card.access_control.after', 'unopim.admin.settings.roles.edit.card.access-control.after'],
            function (ViewRenderEventManager $viewRenderEventManager): void {
                if (bouncer()->hasPermission('masterdata.access')) {
                    $viewRenderEventManager->addTemplate('masterdata::access.role-card');
                }
            },
        );
    }

    /**
     * Offer the master record events to webhooks, queue their delivery on each applied change, and add the
     * "Master data" filter card to the webhook form, when the webhook package is loaded.
     */
    protected function registerWebhooks(): void
    {
        if (! $this->app->providerIsLoaded(WebhookServiceProvider::class)) {
            return;
        }

        $this->callAfterResolving(EventRegistry::class, function (EventRegistry $registry): void {
            $registry->register('masterdata', RecordWebhookEvent::registry());
        });

        Event::listen(
            [RecordCreated::class, RecordUpdated::class, RecordRetired::class, RecordMerged::class, RecordUnmerged::class, RecordErased::class],
            QueueRecordWebhook::class,
        );

        View::composer('masterdata::webhooks.filters-card', WebhookFiltersCardComposer::class);

        Event::listen('unopim.admin.webhook.form.settings.after', function (ViewRenderEventManager $viewRenderEventManager): void {
            $viewRenderEventManager->addTemplate('masterdata::webhooks.filters-card');
        });

        Event::listen(['webhook.create.before', 'webhook.update.before'], [SyncWebhookRecordFilters::class, 'validate']);

        Event::listen(['webhook.create.after', 'webhook.update.after'], [SyncWebhookRecordFilters::class, 'handle']);
    }

    /**
     * Run `masterdata:import` for each job of `masterdata.scheduled_imports.jobs` on its cron expression.
     */
    protected function scheduleImports(Schedule $schedule): void
    {
        foreach ((array) config('masterdata.scheduled_imports.jobs', []) as $code => $expression) {
            $schedule->command(ImportCommand::class, [(string) $code])
                ->cron((string) $expression)
                ->withoutOverlapping()
                ->onOneServer();
        }
    }

    /**
     * Offer the importer sample files for publishing to the public disk, where the sample downloads look first.
     */
    protected function registerImportSamples(): void
    {
        $this->publishes([
            __DIR__.'/../Resources/samples' => storage_path('app/public/data-transfer/samples/import/masterdata'),
        ], 'masterdata-samples');
    }

    /**
     * Register the field types backed by optional packages, only when those packages are loaded.
     */
    protected function registerOptionalFieldTypes(): void
    {
        if (
            $this->app->providerIsLoaded(MeasurementServiceProvider::class)
            && ! $this->app['config']->has('masterdata.field_types.measurement')
        ) {
            $this->app['config']->set('masterdata.field_types.measurement', MeasurementType::class);
        }
    }

    /**
     * Register package config.
     */
    protected function registerConfig(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/masterdata.php', 'masterdata');

        $this->mergeConfigFrom(__DIR__.'/../Config/menu.php', 'menu.admin');

        $this->mergeConfigFrom(__DIR__.'/../Config/acl.php', 'acl');

        $this->mergeConfigFrom(__DIR__.'/../Config/api-acl.php', 'api-acl');

        $this->mergeConfigFrom(__DIR__.'/../Config/platform_modules.php', 'platform_modules');

        $this->mergeConfigFrom(__DIR__.'/../Config/exporters.php', 'exporters');

        $this->mergeConfigFrom(__DIR__.'/../Config/importers.php', 'importers');

        $this->mergeConfigFrom(__DIR__.'/../Config/filesystems.php', 'filesystems.disks');

        $this->mergeConfigFrom(__DIR__.'/../Config/attribute_types.php', 'attribute_types');
    }

    /**
     * Validate master data reference columns in the product import.
     *
     * Other packages (DAM, measurement) replace the product importer with their own subclass, and the container
     * keeps only one binding, so this wraps whichever class is bound once every provider has booted instead of
     * binding a second one. The base class is resolved on first use, so a request that never imports pays nothing.
     */
    protected function registerReferenceAwareImporter(): void
    {
        $concrete = $this->app->getBindings()[ProductImporter::class]['concrete'] ?? null;

        $base = is_string($concrete) && class_exists($concrete) ? $concrete : ProductImporter::class;

        $this->app->bind(ProductImporter::class, function ($app) use ($base) {
            if (! class_exists(ReferenceImporterBase::class, false)) {
                class_alias($base, ReferenceImporterBase::class);
            }

            return $app->make(ReferenceAwareImporter::class);
        });
    }

    /**
     * Core 3.x shows every job type without a `module` tag in every mode, so the attribute types also appear when
     * the platform runs master data alone. Tag them as catalog types: they stay visible whenever PIM runs, and
     * only master data types and the platform types the admin UI keeps (users, roles, locales, channels,
     * currencies) remain in master data mode.
     *
     * Runs at boot so every package has registered its job types first.
     */
    protected function tagUntaggedJobTypesAsCatalog(): void
    {
        foreach (['importers', 'exporters', 'quick_exporters'] as $registry) {
            $types = config($registry);

            if (! is_array($types)) {
                continue;
            }

            foreach ($types as $key => $type) {
                if (is_array($type) && ! isset($type['module']) && ! in_array($key, self::PLATFORM_JOB_TYPES, true)) {
                    config([$registry.'.'.$key.'.module' => 'pim']);
                }
            }
        }
    }

    /**
     * Core leaves these System Settings rows without a `module` tag, so they stay on the page in master data mode
     * although only the catalog uses them. Tag them as catalog rows.
     */
    protected function tagCatalogSettingsRows(): void
    {
        $rows = (array) config('system_settings', []);

        foreach ($rows as $index => $row) {
            if (in_array($row['key'] ?? null, self::CATALOG_SETTINGS, true)) {
                $rows[$index]['module'] ??= 'pim';
            }
        }

        config(['system_settings' => $rows]);
    }
}

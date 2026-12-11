<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Webkul\DataTransfer\Models\JobTrack;
use Webkul\DataTransfer\Models\JobTrackBatch;
use Webkul\MasterDataManagement\Enums\CodeListVersionStatus;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Jobs\ExportModelBundle;
use Webkul\MasterDataManagement\Jobs\ImportModelBundle;
use Webkul\MasterDataManagement\Models\CodeList;
use Webkul\MasterDataManagement\Models\CodeListVersion;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Models\EntityTypeVersion;
use Webkul\MasterDataManagement\Models\Field;
use Webkul\MasterDataManagement\Models\MatchRule;
use Webkul\MasterDataManagement\Models\RelationType;
use Webkul\MasterDataManagement\Models\SurvivorshipRule;
use Webkul\MasterDataManagement\Repositories\CodeListRepository;
use Webkul\MasterDataManagement\Repositories\CodeRepository;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\MatchRuleRepository;
use Webkul\MasterDataManagement\Repositories\RelationTypeRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Repositories\SurvivorshipRuleRepository;
use Webkul\MasterDataManagement\Services\CodeListPublisher;
use Webkul\MasterDataManagement\Services\FieldService;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelBundleExporter;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelBundleImporter;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelBundleValidator;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelExportStore;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelExportTracker;
use Webkul\MasterDataManagement\Services\ModelTransfer\ModelImportTracker;
use Webkul\Notification\Events\NotificationEvent;

beforeEach(function () {
    $this->prefix = strtolower(substr(md5(uniqid('', true)), 0, 6));

    $this->system = app(SourceSystemRepository::class)->create(['code' => 'erp_'.$this->prefix, 'name' => 'ERP', 'type' => 'erp', 'priority' => 10, 'is_active' => true]);

    $this->bundle = fn (): array => [
        'format_version' => 1,
        'code_lists'     => [[
            'code'         => 'status_'.$this->prefix,
            'owner'        => 'Ops',
            'is_versioned' => true,
            'translations' => ['en_US' => ['name' => 'Status', 'description' => null]],
            'codes'        => [
                ['code' => 'run', 'parent_code' => null, 'sort' => 1, 'is_active' => true, 'effective_from' => null, 'effective_to' => null, 'attributes' => null, 'labels' => ['en_US' => 'Running']],
                ['code' => 'stop', 'parent_code' => null, 'sort' => 2, 'is_active' => true, 'effective_from' => null, 'effective_to' => null, 'attributes' => null, 'labels' => ['en_US' => 'Stopped']],
            ],
        ]],
        'entity_types' => [[
            'code'                 => 'site_'.$this->prefix,
            'translations'         => ['en_US' => ['name' => 'Site', 'description' => 'A plant']],
            'icon'                 => null,
            'label_field_code'     => 'name',
            'is_hierarchical'      => false,
            'is_scoped'            => false,
            'allowed_parent_types' => [],
            'approval_required'    => false,
            'mastering_style'      => 'consolidation',
            'code_strategy'        => 'source_id',
            'code_pattern'         => '{TYPE}-{seq:6}',
            'status'               => 'active',
            'sort_order'           => 1,
            'settings'             => ['required_source_systems' => [$this->system->code]],
            'fields'               => [
                ['code' => 'name', 'type' => 'text', 'group' => null, 'position' => 1, 'is_required' => true, 'is_unique' => false, 'is_identifier' => false, 'value_per_locale' => false, 'is_effective_dated' => false, 'is_searchable' => true, 'multiple' => false, 'is_archived' => false, 'validation' => null, 'code_list' => null, 'reference_entity_type' => null, 'labels' => ['en_US' => 'Name'], 'help' => []],
                ['code' => 'state', 'type' => 'select', 'group' => null, 'position' => 2, 'is_required' => false, 'is_unique' => false, 'is_identifier' => false, 'value_per_locale' => false, 'is_effective_dated' => false, 'is_searchable' => false, 'multiple' => false, 'is_archived' => false, 'validation' => null, 'code_list' => 'status_'.$this->prefix, 'reference_entity_type' => null, 'labels' => ['en_US' => 'State'], 'help' => ['en_US' => 'Run state']],
            ],
            'match_rules' => [
                ['target' => 'name', 'comparator' => 'fuzzy', 'weight' => 2.0, 'is_blocking' => true, 'options' => null, 'sort_order' => 0],
            ],
            'survivorship_rules' => [
                ['target' => null, 'strategy' => 'source_priority', 'options' => ['source_order' => [$this->system->code]], 'sort_order' => 0],
            ],
        ], [
            'code'                 => 'line_'.$this->prefix,
            'translations'         => ['en_US' => ['name' => 'Line', 'description' => null]],
            'icon'                 => null,
            'label_field_code'     => null,
            'is_hierarchical'      => true,
            'is_scoped'            => false,
            'allowed_parent_types' => ['site_'.$this->prefix],
            'approval_required'    => false,
            'mastering_style'      => 'consolidation',
            'code_strategy'        => 'pattern',
            'code_pattern'         => 'LN-{seq:4}',
            'status'               => 'active',
            'sort_order'           => 2,
            'settings'             => null,
            'fields'               => [
                ['code' => 'site', 'type' => 'reference', 'group' => null, 'position' => 1, 'is_required' => false, 'is_unique' => false, 'is_identifier' => false, 'value_per_locale' => false, 'is_effective_dated' => false, 'is_searchable' => false, 'multiple' => false, 'is_archived' => false, 'validation' => null, 'code_list' => null, 'reference_entity_type' => 'site_'.$this->prefix, 'labels' => ['en_US' => 'Site'], 'help' => []],
            ],
            'match_rules'        => [],
            'survivorship_rules' => [],
        ]],
        'relation_types' => [[
            'code'             => 'feeds_'.$this->prefix,
            'from_entity_type' => 'line_'.$this->prefix,
            'to_entity_type'   => 'site_'.$this->prefix,
            'cardinality'      => 'many',
            'labels'           => ['en_US' => 'Feeds'],
        ]],
    ];

    $this->importer = app(ModelBundleImporter::class);

    $this->type = fn (string $code): ?EntityType => EntityType::query()->where('code', $code.'_'.$this->prefix)->first();
});

it('exports the model of the chosen entity types as a versioned bundle', function () {
    $list = app(CodeListRepository::class)->createWithDraft(['code' => 'cls_'.$this->prefix, 'en_US' => ['name' => 'Classes']]);
    $draft = $list->versions()->firstOrFail();
    app(CodeRepository::class)->create(['version_id' => $draft->id, 'code' => 'pump', 'sort' => 1, 'en_US' => ['label' => 'Pump']]);
    app(CodeListPublisher::class)->publish($draft);

    $types = app(EntityTypeRepository::class);
    $site = $types->create(['code' => 'site_'.$this->prefix, 'en_US' => ['name' => 'Site']]);
    $line = $types->create(['code' => 'line_'.$this->prefix, 'is_hierarchical' => true, 'allowed_parent_type_ids' => [$site->id], 'en_US' => ['name' => 'Line']]);
    $types->create(['code' => 'other_'.$this->prefix, 'en_US' => ['name' => 'Other']]);

    app(FieldService::class)->create($line, ['code' => 'class', 'type' => 'select', 'code_list_id' => $list->id, 'en_US' => ['label' => 'Class']]);
    app(FieldService::class)->create($line, ['code' => 'site', 'type' => 'reference', 'reference_entity_type_id' => $site->id, 'en_US' => ['label' => 'Site']]);
    app(RelationTypeRepository::class)->create(['code' => 'feeds_'.$this->prefix, 'from_entity_type_id' => $line->id, 'to_entity_type_id' => $site->id, 'cardinality' => 'many', 'is_system' => false, 'en_US' => ['label' => 'Feeds']]);
    app(MatchRuleRepository::class)->create(['entity_type_id' => $line->id, 'target' => 'code', 'comparator' => 'exact', 'weight' => 3]);
    app(SurvivorshipRuleRepository::class)->create(['entity_type_id' => $line->id, 'target' => null, 'strategy' => 'source_priority', 'options' => ['source_order' => [$this->system->id]]]);

    $bundle = app(ModelBundleExporter::class)->export([$line->code]);

    $exported = collect($bundle['entity_types'])->keyBy('code');

    expect($bundle['format_version'])->toBe(ModelBundleExporter::FORMAT_VERSION)
        ->and($bundle)->toHaveKeys(['exported_at', 'code_lists', 'entity_types', 'relation_types'])
        ->and($exported->keys()->all())->toBe([$line->code])
        ->and($exported[$line->code]['allowed_parent_types'])->toBe([$site->code])
        ->and(collect($exported[$line->code]['fields'])->pluck('code')->all())->toBe(['class', 'site'])
        ->and(collect($exported[$line->code]['fields'])->firstWhere('code', 'class')['code_list'])->toBe($list->code)
        ->and(collect($exported[$line->code]['fields'])->firstWhere('code', 'site')['reference_entity_type'])->toBe($site->code)
        ->and($exported[$line->code]['match_rules'][0])->toMatchArray(['target' => 'code', 'comparator' => 'exact', 'weight' => 3.0])
        ->and($exported[$line->code]['survivorship_rules'][0]['options'])->toBe(['source_order' => [$this->system->code]])
        ->and(array_column($bundle['code_lists'], 'code'))->toBe([$list->code])
        ->and($bundle['code_lists'][0]['codes'][0])->toMatchArray(['code' => 'pump', 'labels' => ['en_US' => 'Pump']])
        ->and(array_column($bundle['relation_types'], 'code'))->toBe(['feeds_'.$this->prefix])
        ->and(collect($bundle['relation_types'])->pluck('code')->filter(fn (string $code): bool => str_starts_with($code, RelationTypeRepository::SYSTEM_PREFIX))->all())->toBe([]);
});

it('exports a large code list without reading the active locales once per translated row', function () {
    $list = app(CodeListRepository::class)->createWithDraft(['code' => 'big_'.$this->prefix, 'en_US' => ['name' => 'Big']]);
    $draft = $list->versions()->firstOrFail();

    foreach (range(1, 30) as $number) {
        app(CodeRepository::class)->create(['version_id' => $draft->id, 'code' => 'code_'.$number, 'sort' => $number, 'en_US' => ['label' => 'Code '.$number]]);
    }

    app(CodeListPublisher::class)->publish($draft);

    $localeReads = 0;

    DB::listen(function ($query) use (&$localeReads): void {
        if (str_contains($query->sql, 'locales')) {
            $localeReads++;
        }
    });

    $bundle = app(ModelBundleExporter::class)->export([]);

    $row = collect($bundle['code_lists'])->firstWhere('code', 'big_'.$this->prefix);

    expect($row['codes'])->toHaveCount(30)
        ->and($row['codes'][0]['labels'])->toBe(['en_US' => 'Code 1'])
        ->and($localeReads)->toBeLessThanOrEqual(2);
});

it('imports a bundle as unpublished draft schema', function () {
    $result = $this->importer->import(($this->bundle)());

    $site = ($this->type)('site');
    $line = ($this->type)('line');
    $list = CodeList::query()->where('code', 'status_'.$this->prefix)->firstOrFail();

    expect($result->created)->toBe(['code_lists' => 1, 'codes' => 2, 'entity_types' => 2, 'fields' => 3, 'relation_types' => 1, 'match_rules' => 1, 'survivorship_rules' => 1])
        ->and($site->status)->toBe(EntityTypeStatus::Draft)
        ->and($site->schema_version)->toBe(0)
        ->and($site->label_field_code)->toBe('name')
        ->and($site->settings['required_source_system_ids'])->toBe([(int) $this->system->id])
        ->and($line->allowed_parent_type_ids)->toBe([(int) $site->id])
        ->and(Field::query()->where('entity_type_id', $site->id)->where('code', 'state')->value('code_list_id'))->toBe((int) $list->id)
        ->and(Field::query()->where('entity_type_id', $line->id)->where('code', 'site')->value('reference_entity_type_id'))->toBe((int) $site->id)
        ->and(RelationType::query()->where('code', 'feeds_'.$this->prefix)->value('to_entity_type_id'))->toBe((int) $site->id)
        ->and(SurvivorshipRule::query()->where('entity_type_id', $site->id)->firstOrFail()->options)->toBe(['source_order' => [(int) $this->system->id]])
        ->and(MatchRule::query()->where('entity_type_id', $site->id)->firstOrFail()->is_blocking)->toBeTrue()
        ->and(EntityTypeVersion::query()->whereIn('entity_type_id', [$site->id, $line->id])->count())->toBe(0);

    $versions = CodeListVersion::query()->where('code_list_id', $list->id)->get();

    expect($versions)->toHaveCount(1)
        ->and($versions[0]->status)->toBe(CodeListVersionStatus::Draft)
        ->and($versions[0]->codes()->pluck('code')->sort()->values()->all())->toBe(['run', 'stop']);
});

it('publishes the imported schema and code lists when asked', function () {
    $this->importer->import(($this->bundle)(), publish: true);

    $site = ($this->type)('site');
    $list = CodeList::query()->where('code', 'status_'.$this->prefix)->firstOrFail();

    expect($site->status)->toBe(EntityTypeStatus::Active)
        ->and($site->schema_version)->toBe(1)
        ->and(EntityTypeVersion::query()->where('entity_type_id', $site->id)->count())->toBe(1)
        ->and(CodeListVersion::query()->where('code_list_id', $list->id)->pluck('status')->all())->toBe([CodeListVersionStatus::Published]);
});

it('re-imports the same bundle without duplicating or republishing anything', function () {
    $this->importer->import(($this->bundle)(), publish: true);

    $result = $this->importer->import(($this->bundle)(), publish: true);

    $site = ($this->type)('site');
    $list = CodeList::query()->where('code', 'status_'.$this->prefix)->firstOrFail();

    expect(array_sum($result->created))->toBe(0)
        ->and(array_sum($result->updated))->toBe(0)
        ->and($result->published)->toBe(['entity_types' => [], 'code_lists' => []])
        ->and($site->schema_version)->toBe(1)
        ->and(Field::query()->where('entity_type_id', $site->id)->count())->toBe(2)
        ->and(MatchRule::query()->where('entity_type_id', $site->id)->count())->toBe(1)
        ->and(CodeListVersion::query()->where('code_list_id', $list->id)->count())->toBe(1);
});

it('updates changed definitions by code and republishes only what changed', function () {
    $this->importer->import(($this->bundle)(), publish: true);

    $bundle = ($this->bundle)();
    $bundle['entity_types'][0]['fields'][0]['labels'] = ['en_US' => 'Site name'];
    $bundle['code_lists'][0]['codes'][] = ['code' => 'idle', 'sort' => 3, 'labels' => ['en_US' => 'Idle']];

    $result = $this->importer->import($bundle, publish: true);

    $site = ($this->type)('site');
    $list = CodeList::query()->where('code', 'status_'.$this->prefix)->firstOrFail();

    expect($result->updated['fields'])->toBe(1)
        ->and($result->published['entity_types'])->toBe([$site->code])
        ->and($result->published['code_lists'])->toBe([$list->code])
        ->and($site->schema_version)->toBe(2)
        ->and(($this->type)('line')->schema_version)->toBe(1)
        ->and(CodeListVersion::query()->where('code_list_id', $list->id)->where('status', 'published')->firstOrFail()->codes()->count())->toBe(3);
});

it('round trips an exported bundle into the same install as a no-op', function () {
    $this->importer->import(($this->bundle)(), publish: true);

    $exported = app(ModelBundleExporter::class)->export([($this->type)('site')->code, ($this->type)('line')->code]);

    $result = $this->importer->import(json_decode(json_encode($exported), true), publish: true);

    expect(array_sum($result->created) + array_sum($result->updated))->toBe(0)
        ->and($result->published)->toBe(['entity_types' => [], 'code_lists' => []]);
});

it('re-imports a unique field stored as not searchable without reporting a change', function () {
    $bundle = ($this->bundle)();
    $bundle['entity_types'][0]['fields'][0]['is_unique'] = true;

    $this->importer->import($bundle, publish: true);

    Field::query()->where('code', 'name')->where('entity_type_id', ($this->type)('site')->id)->update(['is_searchable' => false]);

    $exported = app(ModelBundleExporter::class)->export([($this->type)('site')->code, ($this->type)('line')->code]);

    $result = $this->importer->import(json_decode(json_encode($exported), true), publish: true);

    expect(array_sum($result->created) + array_sum($result->updated))->toBe(0);
});

it('refuses an invalid bundle as a whole and leaves the database untouched', function (Closure $break, string $errorKey) {
    $bundle = ($this->bundle)();
    $break($bundle);

    $entityTypes = EntityType::query()->count();
    $codeLists = CodeList::query()->count();

    expect(fn () => $this->importer->import($bundle, publish: true))->toThrow(ValidationException::class);

    try {
        $this->importer->import($bundle);
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toContain($errorKey);
    }

    expect(EntityType::query()->count())->toBe($entityTypes)
        ->and(CodeList::query()->count())->toBe($codeLists);
})->with([
    'unsupported format version' => [function (array &$bundle) {
        $bundle['format_version'] = 99;
    }, 'format_version'],
    'unknown field type' => [function (array &$bundle) {
        $bundle['entity_types'][1]['fields'][0]['type'] = 'hologram';
    }, 'entity_types.1.fields.0.type'],
    'unknown code list' => [function (array &$bundle) {
        $bundle['entity_types'][0]['fields'][1]['code_list'] = 'nowhere';
    }, 'entity_types.0.fields.1.code_list'],
    'unknown relation target' => [function (array &$bundle) {
        $bundle['relation_types'][0]['to_entity_type'] = 'nowhere';
    }, 'relation_types.0.to_entity_type'],
    'unknown source system' => [function (array &$bundle) {
        $bundle['entity_types'][0]['survivorship_rules'][0]['options']['source_order'] = ['nowhere'];
    }, 'entity_types.0.survivorship_rules.0.options.source_order.0'],
    'match rule on an unknown field' => [function (array &$bundle) {
        $bundle['entity_types'][0]['match_rules'][0]['target'] = 'nowhere';
    }, 'entity_types.0.match_rules.0.target'],
    'duplicate entity type code' => [function (array &$bundle) {
        $bundle['entity_types'][1]['code'] = $bundle['entity_types'][0]['code'];
    }, 'entity_types.1.code'],
]);

it('refuses to change the type of an existing field', function () {
    $this->importer->import(($this->bundle)());

    $bundle = ($this->bundle)();
    $bundle['entity_types'][0]['fields'][0]['type'] = 'integer';

    expect(fn () => $this->importer->import($bundle))->toThrow(ValidationException::class);

    expect(Field::query()->where('entity_type_id', ($this->type)('site')->id)->where('code', 'name')->value('type'))->toBe('text');
});

it('exports and imports the model from the command line', function () {
    $this->importer->import(($this->bundle)());

    $path = storage_path('framework/testing/model-'.$this->prefix.'.json');

    File::ensureDirectoryExists(dirname($path));

    $this->artisan('masterdata:model:export', ['--types' => ['site_'.$this->prefix], '--path' => $path])->assertSuccessful();

    $bundle = json_decode((string) file_get_contents($path), true);

    expect(array_column($bundle['entity_types'], 'code'))->toBe(['site_'.$this->prefix]);

    $bundle['entity_types'][0]['code'] = 'plant_'.$this->prefix;
    $bundle['entity_types'][0]['match_rules'] = [];
    file_put_contents($path, json_encode($bundle));

    $this->artisan('masterdata:model:import', ['path' => $path, '--publish' => true])->assertSuccessful();

    expect(($this->type)('plant')->schema_version)->toBe(1);

    $this->artisan('masterdata:model:import', ['path' => $path.'.missing'])->assertFailed();

    File::delete($path);
});

it('queues the model export instead of building it in the request', function () {
    Storage::fake('private');
    Queue::fake();

    $this->importer->import(($this->bundle)());

    $admin = $this->loginAsAdmin();

    $this->post(route('admin.masterdata.model_transfer.export'), ['types' => ['site_'.$this->prefix]], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('message', trans('masterdata::app.model-transfer.export.queued'))
        ->assertJsonMissingPath('redirect_url')
        ->assertSessionMissing('success');

    Queue::assertPushed(ExportModelBundle::class, function (ExportModelBundle $job) use ($admin) {
        return $job->typeCodes === ['site_'.$this->prefix]
            && $job->adminId === $admin->id
            && str_starts_with($job->export, $admin->id.'-')
            && JobTrack::query()->find($job->trackId)?->state === 'pending';
    });

    expect(Storage::disk('private')->files(ModelExportStore::DIRECTORY))->toBeEmpty();
});

it('writes the same bundle in pieces as it builds in memory', function (Closure $codes) {
    $this->freezeSecond();

    $this->importer->import(($this->bundle)(), publish: true);

    $list = app(CodeListRepository::class)->createWithDraft(['code' => 'big_'.$this->prefix, 'en_US' => ['name' => 'Big "list" /é']]);
    $draft = $list->versions()->firstOrFail();

    foreach (range(1, 7) as $number) {
        app(CodeRepository::class)->create(['version_id' => $draft->id, 'code' => 'code_'.$number, 'sort' => 1, 'en_US' => ['label' => "Line one\nline two ".$number]]);
    }

    app(CodeListRepository::class)->createWithDraft(['code' => 'empty_'.$this->prefix, 'en_US' => ['name' => 'Empty']]);

    $exporter = app(ModelBundleExporter::class);
    $exporter->codeChunk = 3;

    $types = $codes->call($this);

    $stream = fopen('php://temp', 'w+');

    $exporter->write($stream, $types);

    rewind($stream);

    expect(stream_get_contents($stream))->toBe(json_encode($exporter->export($types), ModelBundleExporter::JSON_FLAGS));
})->with([
    'the whole model' => [fn () => []],
    'one entity type' => [fn () => ['site_'.$this->prefix]],
]);

it('follows the export in the job tracker and announces it like a core export', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $this->importer->import(($this->bundle)());

    $admin = $this->loginAsAdmin();

    $export = app(ModelExportStore::class)->reserve($admin->id);
    $trackId = app(ModelExportTracker::class)->open($admin->id, $export)->id;
    $tracker = route('admin.settings.data_transfer.tracker.view', ['batch_id' => $trackId]);
    $download = route('admin.masterdata.model_transfer.download', ['export' => $export]);

    app()->call([new ExportModelBundle(['site_'.$this->prefix], $admin->id, $export, $trackId), 'handle']);

    $track = JobTrack::query()->findOrFail($trackId);

    expect($track->state)->toBe('completed')
        ->and($track->type)->toBe('system')
        ->and($track->processed_rows_count)->toBeGreaterThan(0)
        ->and($track->file_path)->toBeEmpty();

    Event::assertDispatched(NotificationEvent::class, fn (NotificationEvent $event) => $event->notificationData['title'] === 'Export #'.$trackId
        && $event->notificationData['description'] === 'Export "masterdata_model_export" completed'
        && $event->notificationData['route'] === 'admin.settings.data_transfer.tracker.view'
        && $event->notificationData['route_params'] === ['batch_id' => $trackId]
        && $event->notificationData['user_ids'] === [$admin->id]);

    $this->get($tracker)->assertOk()->assertSee($download, false);

    $response = $this->get($download)
        ->assertOk()
        ->assertHeader('content-type', 'application/json');

    expect($response->headers->get('content-disposition'))->toContain('attachment')->toContain('masterdata-model-')
        ->and(array_column(json_decode($response->streamedContent(), true)['entity_types'], 'code'))->toBe(['site_'.$this->prefix]);

    app(ModelExportStore::class)->delete($export);

    $this->get($tracker)->assertOk()->assertDontSee($download, false);
});

it('offers the model download on the tracker page only to the admin who ran the export', function () {
    Storage::fake('private');

    $owner = $this->loginAsAdmin();

    $export = app(ModelExportStore::class)->reserve($owner->id);
    $trackId = app(ModelExportTracker::class)->open($owner->id, $export)->id;

    $this->loginAsAdmin();

    $this->get(route('admin.settings.data_transfer.tracker.view', ['batch_id' => $trackId]))
        ->assertOk()
        ->assertDontSee(route('admin.masterdata.model_transfer.download', ['export' => $export]), false);
});

it('hands an exported bundle only to the admin who asked for it and still may export', function () {
    Storage::fake('private');

    $admin = $this->loginAsAdmin();

    $other = ($admin->id + 1).'-'.Str::uuid();

    Storage::disk('private')->put(ModelExportStore::DIRECTORY.'/'.$other.'.json', '{}');

    $this->get(route('admin.masterdata.model_transfer.download', ['export' => $other]))->assertNotFound();
    $this->get(route('admin.masterdata.model_transfer.download', ['export' => $admin->id.'-'.Str::uuid()]))->assertNotFound();

    $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.entity_types']);

    $this->get(route('admin.masterdata.model_transfer.download', ['export' => $other]))->assertForbidden();
});

it('exports nothing for an admin who lost the permission before the job ran', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.entity_types']);

    $export = $admin->id.'-'.Str::uuid();
    $trackId = app(ModelExportTracker::class)->open($admin->id, $export)->id;

    app()->call([new ExportModelBundle([], $admin->id, $export, $trackId), 'handle']);

    expect(Storage::disk('private')->files(ModelExportStore::DIRECTORY))->toBeEmpty()
        ->and(JobTrack::query()->findOrFail($trackId)->errors)->toBe([trans('masterdata::app.model-transfer.notification.export-failed.denied')]);

    Event::assertDispatched(NotificationEvent::class, fn (NotificationEvent $event) => $event->notificationData['description'] === 'Export "masterdata_model_export" failed');
});

it('marks a crashed model export as failed and tells the admin', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $export = $admin->id.'-'.Str::uuid();
    $trackId = app(ModelExportTracker::class)->open($admin->id, $export)->id;

    (new ExportModelBundle([], $admin->id, $export, $trackId))->failed(new RuntimeException('Disk full'));

    expect(JobTrack::query()->findOrFail($trackId)->state)->toBe('failed');

    Event::assertDispatched(NotificationEvent::class, fn (NotificationEvent $event) => $event->notificationData['title'] === 'Export #'.$trackId
        && $event->notificationData['route_params'] === ['batch_id' => $trackId]);
});

it('removes exported bundles older than a day when another export starts', function () {
    Storage::fake('private');

    Storage::disk('private')->put(ModelExportStore::DIRECTORY.'/1-old.json', '{}');
    touch(Storage::disk('private')->path(ModelExportStore::DIRECTORY.'/1-old.json'), time() - ModelExportStore::TTL_SECONDS - 60);

    app(ModelExportStore::class)->reserve(1);

    Storage::disk('private')->assertMissing(ModelExportStore::DIRECTORY.'/1-old.json');
});

it('queues an uploaded model bundle instead of importing it in the request', function () {
    Storage::fake('private');
    Queue::fake();

    $admin = $this->loginAsAdmin();

    $file = UploadedFile::fake()->createWithContent('model.json', json_encode(($this->bundle)()));

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => $file, 'publish' => '1'], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('message', trans('masterdata::app.model-transfer.import.queued'))
        ->assertJsonMissingPath('redirect_url')
        ->assertSessionMissing('success');

    Queue::assertPushed(ImportModelBundle::class, function (ImportModelBundle $job) use ($admin) {
        return $job->publish === true
            && $job->adminId === $admin->id
            && str_starts_with($job->path, ImportModelBundle::DIRECTORY.'/'.$admin->id.'-')
            && Storage::disk('private')->exists($job->path);
    });

    expect(($this->type)('site'))->toBeNull();
});

it('removes stored uploads older than a day when another model bundle is uploaded', function () {
    Storage::fake('private');
    Queue::fake();

    $this->loginAsAdmin();

    $disk = Storage::disk('private');
    $disk->put(ImportModelBundle::DIRECTORY.'/9-old.json', '{}');
    $disk->put(ImportModelBundle::DIRECTORY.'/9-fresh.json', '{}');
    touch($disk->path(ImportModelBundle::DIRECTORY.'/9-old.json'), time() - 90000);

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => UploadedFile::fake()->createWithContent('model.json', json_encode(($this->bundle)()))], ['Accept' => 'application/json'])
        ->assertOk();

    expect($disk->exists(ImportModelBundle::DIRECTORY.'/9-old.json'))->toBeFalse()
        ->and($disk->exists(ImportModelBundle::DIRECTORY.'/9-fresh.json'))->toBeTrue();
});

it('queues an upload whose content is not checked until the job validates it', function (string $content) {
    Storage::fake('private');
    Queue::fake();

    $this->loginAsAdmin();

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => UploadedFile::fake()->createWithContent('model.json', $content)], ['Accept' => 'application/json'])
        ->assertOk();

    Queue::assertPushed(ImportModelBundle::class);
})->with([
    'invalid json'        => ['{"format_version": 1,'],
    'unsupported version' => ['{"format_version": 99}'],
]);

it('refuses an upload whose bundle breaks a size cap before queuing it', function () {
    Storage::fake('private');
    Queue::fake();

    $this->loginAsAdmin();

    $bundle = ['entity_types' => array_fill(0, ModelBundleValidator::MAX_ENTITY_TYPES + 1, ['code' => 'x'])] + ($this->bundle)();

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => UploadedFile::fake()->createWithContent('model.json', json_encode($bundle))], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    Queue::assertNothingPushed();
    expect(Storage::disk('private')->allFiles())->toBe([]);
});

it('refuses a queued bundle that is not json, has an unsupported version or breaks a size cap, with a report', function (Closure $stored) {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id);

    Storage::disk('private')->put($job->path, $stored(($this->bundle)()));

    dispatch_sync($job);

    $report = ImportModelBundle::DIRECTORY.'/'.pathinfo($job->path, PATHINFO_FILENAME).'.errors.txt';

    expect(Storage::disk('private')->exists($report))->toBeTrue()
        ->and(Storage::disk('private')->exists($job->path))->toBeFalse()
        ->and(($this->type)('site'))->toBeNull()
        ->and(JobTrack::query()->find($job->trackId)->state)->toBe('failed');

    expect(modelImportNotices())->toHaveCount(1)
        ->and(modelImportNotices()[0]['title'])->toBe(trans('masterdata::app.model-transfer.notification.refused.title'));
})->with([
    'invalid json'        => [fn (array $bundle) => '{"format_version": 1,'],
    'unsupported version' => [fn (array $bundle) => json_encode(['format_version' => 99] + $bundle)],
    'too many types'      => [fn (array $bundle) => json_encode(['entity_types' => array_fill(0, ModelBundleValidator::MAX_ENTITY_TYPES + 1, ['code' => 'x'])] + $bundle)],
]);

it('throttles model uploads', function () {
    Storage::fake('private');
    Queue::fake();

    $this->loginAsAdmin();

    $status = null;

    for ($i = 0; $i < 7; $i++) {
        $status = $this->post(route('admin.masterdata.model_transfer.import'), ['file' => UploadedFile::fake()->createWithContent('model.json', json_encode(($this->bundle)()))], ['Accept' => 'application/json'])->status();
    }

    expect($status)->toBe(429);
});

/**
 * Store a bundle the way the upload does and return the job that imports it.
 */
function modelImportJob(array $bundle, int $adminId, bool $publish = false): ImportModelBundle
{
    $path = ImportModelBundle::DIRECTORY.'/'.$adminId.'-'.Str::uuid().'.json';

    Storage::disk('private')->put($path, json_encode($bundle));

    return new ImportModelBundle($path, $publish, $adminId, app(ModelImportTracker::class)->open($adminId)->id);
}

/**
 * The notification data dispatched for the given admin, in order.
 *
 * @return list<array<string, mixed>>
 */
function modelImportNotices(): array
{
    return Event::dispatched(NotificationEvent::class)->map(fn (array $args) => $args[0]->notificationData)->values()->all();
}

it('imports a queued bundle, notifies the uploader and deletes the stored file', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id, publish: true);

    dispatch_sync($job);

    expect(($this->type)('site')->schema_version)->toBe(1)
        ->and(Storage::disk('private')->exists($job->path))->toBeFalse();

    $notices = modelImportNotices();

    expect($notices)->toHaveCount(1)
        ->and($notices[0]['type'])->toBe('masterdata_model_import')
        ->and($notices[0]['user_ids'])->toBe([$admin->id])
        ->and($notices[0]['title'])->toBe(trans('masterdata::app.model-transfer.notification.finished.title'))
        ->and($notices[0]['route'])->toBe('admin.settings.data_transfer.tracker.view')
        ->and($notices[0]['route_params'])->toBe(['batch_id' => $job->trackId]);
});

it('refuses an invalid queued bundle, keeps the database untouched and stores the full error report', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $bundle = ($this->bundle)();
    $bundle['entity_types'][1]['fields'][0]['type'] = 'hologram';

    $job = modelImportJob($bundle, $admin->id);

    dispatch_sync($job);

    $report = ImportModelBundle::DIRECTORY.'/'.pathinfo($job->path, PATHINFO_FILENAME).'.errors.txt';

    expect(($this->type)('site'))->toBeNull()
        ->and(Storage::disk('private')->exists($job->path))->toBeFalse()
        ->and(Storage::disk('private')->get($report))->toContain('entity_types.1.fields.0.type');

    $notices = modelImportNotices();

    expect($notices)->toHaveCount(1)
        ->and($notices[0]['title'])->toBe(trans('masterdata::app.model-transfer.notification.refused.title'))
        ->and($notices[0]['route'])->toBe('admin.masterdata.model_transfer.report')
        ->and($notices[0]['route_params'])->toBe(['report' => pathinfo($job->path, PATHINFO_FILENAME)]);
});

it('refuses a queued bundle when the uploader lost the import permission before it ran', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginWithPermissions('custom', ['dashboard']);

    $job = modelImportJob(($this->bundle)(), $admin->id);

    dispatch_sync($job);

    expect(($this->type)('site'))->toBeNull()
        ->and(Storage::disk('private')->exists($job->path))->toBeFalse()
        ->and(modelImportNotices()[0]['title'])->toBe(trans('masterdata::app.model-transfer.notification.failed.title'));
});

it('tells the uploader when the stored bundle expired before the job ran', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    dispatch_sync(new ImportModelBundle(ImportModelBundle::DIRECTORY.'/'.$admin->id.'-'.Str::uuid().'.json', false, $admin->id, app(ModelImportTracker::class)->open($admin->id)->id));

    $notices = modelImportNotices();

    expect($notices)->toHaveCount(1)
        ->and($notices[0]['title'])->toBe(trans('masterdata::app.model-transfer.notification.failed.title'))
        ->and($notices[0]['description'])->toBe(trans('masterdata::app.model-transfer.notification.failed.expired'));
});

it('notifies a failure and deletes the stored file when the queued import crashes', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id);

    $this->mock(ModelBundleImporter::class)->shouldReceive('decode')->andReturn(['format_version' => 1])->shouldReceive('validate')->andReturn(['format_version' => 1])->shouldReceive('importChunked')->andThrow(new RuntimeException('boom'));

    $thrown = null;

    try {
        dispatch_sync($job);
    } catch (RuntimeException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull();

    $job->failed($thrown);

    expect(Storage::disk('private')->exists($job->path))->toBeFalse()
        ->and(modelImportNotices()[0]['title'])->toBe(trans('masterdata::app.model-transfer.notification.failed.title'));
});

it('stays silent when a late failure arrives while the import is still running', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id);

    $lock = Cache::lock(ImportModelBundle::LOCK_PREFIX.pathinfo($job->path, PATHINFO_FILENAME), 60);
    $lock->get();

    $job->failed(new MaxAttemptsExceededException('retry limit'));

    $lock->release();

    Event::assertNotDispatched(NotificationEvent::class);
    expect(Storage::disk('private')->exists($job->path))->toBeTrue();
});

it('waits for the running import instead of failing a second import that was released by the overlap lock', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    config(['queue.default' => 'database']);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id);

    $running = Cache::lock('laravel-queue-overlap:'.ImportModelBundle::class.':masterdata-model-import', 3600);
    $running->get();

    DB::table('jobs')->delete();

    dispatch($job);

    $worker = app('queue.worker');
    $options = new WorkerOptions(maxTries: 1);

    $worker->runNextJob('database', 'default', $options);

    expect(DB::table('jobs')->count())->toBe(1);

    $running->release();
    DB::table('jobs')->update(['available_at' => time() - 1]);

    $worker->runNextJob('database', 'default', $options);

    expect(JobTrack::query()->findOrFail($job->trackId)->state)->toBe('completed')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('shows a queued model import in the tracker as a pending system job of the uploader', function () {
    Storage::fake('private');
    Queue::fake();

    $admin = $this->loginAsAdmin();

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => UploadedFile::fake()->createWithContent('model.json', json_encode(($this->bundle)()))], ['Accept' => 'application/json'])
        ->assertOk();

    $track = JobTrack::query()->where('user_id', $admin->id)->latest('id')->firstOrFail();

    expect($track->type)->toBe('system')
        ->and($track->state)->toBe('pending')
        ->and($track->jobInstance->code)->toBe(ModelImportTracker::JOB_CODE);

    Queue::assertPushed(ImportModelBundle::class, fn (ImportModelBundle $job) => $job->trackId === $track->id);

    $this->get(route('admin.settings.data_transfer.tracker.view', $track->id))->assertOk();

    $grid = $this->getJson(route('admin.settings.data_transfer.tracker.index'), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();

    expect(collect($grid->json('records'))->pluck('job_code')->all())->toContain(ModelImportTracker::JOB_CODE);
});

it('tracks a queued model import from processing to completed with its created and updated counts', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id);

    dispatch_sync($job);

    $track = JobTrack::query()->findOrFail($job->trackId);

    expect($track->state)->toBe('completed')
        ->and($track->started_at)->not->toBeNull()
        ->and($track->completed_at)->not->toBeNull()
        ->and($track->summary['created'])->toBeGreaterThan(0)
        ->and($track->summary['updated'])->toBe(0);
});

it('fails the tracked import with the bundle errors when the bundle is refused', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $bundle = ($this->bundle)();
    $bundle['entity_types'][1]['fields'][0]['type'] = 'hologram';

    $job = modelImportJob($bundle, $admin->id);

    dispatch_sync($job);

    $track = JobTrack::query()->findOrFail($job->trackId);

    expect($track->state)->toBe('failed')
        ->and($track->errors[0])->toContain('entity_types.1.fields.0.type')
        ->and($track->completed_at)->not->toBeNull();
});

it('fails the tracked import when it crashes, expires or loses the uploader permission', function (Closure $arrange) {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $job = $arrange($this);

    try {
        dispatch_sync($job);
    } catch (RuntimeException) {
        $job->failed(new RuntimeException('boom'));
    }

    expect(JobTrack::query()->findOrFail($job->trackId)->state)->toBe('failed');
})->with([
    'crash'              => [function ($test) {
        $admin = $test->loginAsAdmin();
        $job = modelImportJob(($test->bundle)(), $admin->id);
        $mock = Mockery::mock(ModelBundleImporter::class);
        $mock->shouldReceive('decode')->andReturn(['format_version' => 1]);
        $mock->shouldReceive('validate')->andReturn(['format_version' => 1]);
        $mock->shouldReceive('importChunked')->andThrow(new RuntimeException('boom'));
        app()->instance(ModelBundleImporter::class, $mock);

        return $job;
    }],
    'expired file'       => [function ($test) {
        $admin = $test->loginAsAdmin();

        return new ImportModelBundle(ImportModelBundle::DIRECTORY.'/'.$admin->id.'-'.Str::uuid().'.json', false, $admin->id, app(ModelImportTracker::class)->open($admin->id)->id);
    }],
    'permission revoked' => [function ($test) {
        $admin = $test->loginWithPermissions('custom', ['dashboard']);

        return modelImportJob(($test->bundle)(), $admin->id);
    }],
]);

it('fails tracked imports still pending after the stored upload expired', function () {
    Storage::fake('private');

    $admin = $this->loginAsAdmin();

    $stale = app(ModelImportTracker::class)->open($admin->id);
    JobTrack::query()->whereKey($stale->id)->update(['created_at' => now()->subDays(2)]);

    app(ModelImportTracker::class)->open($admin->id);

    expect(JobTrack::query()->findOrFail($stale->id)->state)->toBe('failed');
});

it('records the queued import as tracker batches: one validation batch then one batch per chunk', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    config(['masterdata.model_transfer.chunk_size' => 1]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id, publish: true);

    dispatch_sync($job);

    $batches = JobTrackBatch::query()->where('job_track_id', $job->trackId)->orderBy('id')->get();

    expect($batches->map(fn ($batch) => $batch->data['phase'].':'.$batch->data['index'])->all())
        ->toBe(['validate:0', 'code_lists:0', 'entity_types:0', 'entity_types:1', 'relation_types:0', 'publish:0', 'publish:1'])
        ->and($batches->pluck('state')->unique()->all())->toBe(['processed'])
        ->and($batches->sum(fn ($batch) => $batch->summary['created']))->toBe(JobTrack::query()->findOrFail($job->trackId)->summary['created']);

    expect(($this->type)('site'))->not->toBeNull()
        ->and(($this->type)('line'))->not->toBeNull();
});

it('marks the validation batch failed and writes nothing when a bundle is refused', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $admin = $this->loginAsAdmin();

    $bundle = ($this->bundle)();
    $bundle['entity_types'][1]['fields'][0]['type'] = 'hologram';

    $job = modelImportJob($bundle, $admin->id);

    dispatch_sync($job);

    $states = JobTrackBatch::query()->where('job_track_id', $job->trackId)->orderBy('id')->get()->mapWithKeys(fn ($batch) => [$batch->data['phase'].':'.$batch->data['index'] => $batch->state])->all();

    expect($states['validate:0'])->toBe('failed')
        ->and(collect($states)->except('validate:0')->unique()->values()->all())->toBe(['failed'])
        ->and(($this->type)('site'))->toBeNull();
});

it('keeps the chunks already written and fails the remaining batches when a later chunk breaks', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    config(['masterdata.model_transfer.chunk_size' => 1]);

    $admin = $this->loginAsAdmin();

    $job = modelImportJob(($this->bundle)(), $admin->id);

    RelationType::creating(fn () => throw new RuntimeException('relation write broke'));

    $thrown = null;

    try {
        dispatch_sync($job);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->not->toBeNull()
        ->and(($this->type)('site'))->not->toBeNull()
        ->and(JobTrack::query()->findOrFail($job->trackId)->state)->toBe('failed');

    $states = JobTrackBatch::query()->where('job_track_id', $job->trackId)->get()->mapWithKeys(fn ($batch) => [$batch->data['phase'].':'.$batch->data['index'] => $batch->state])->all();

    expect($states['entity_types:0'])->toBe('processed')
        ->and($states['relation_types:0'] ?? 'failed')->toBe('failed');
});

it('serves an import error report to its uploader only', function () {
    Storage::fake('private');

    $admin = $this->loginAsAdmin();

    $report = $admin->id.'-'.Str::uuid();

    Storage::disk('private')->put(ImportModelBundle::DIRECTORY.'/'.$report.'.errors.txt', "entity_types.0.code: duplicate\n");

    $response = $this->get(route('admin.masterdata.model_transfer.report', ['report' => $report]))->assertOk();

    expect($response->headers->get('content-type'))->toContain('text/plain')
        ->and($response->headers->get('content-disposition'))->toContain('attachment');

    $this->get(route('admin.masterdata.model_transfer.report', ['report' => $admin->id.'-'.Str::uuid()]))->assertNotFound();

    $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.entity_types', 'masterdata.entity_types.model_import']);

    $this->get(route('admin.masterdata.model_transfer.report', ['report' => $report]))->assertNotFound();
});

it('forbids the import report without the import permission and for guests', function () {
    Storage::fake('private');

    $report = '1-'.Str::uuid();

    $this->get(route('admin.masterdata.model_transfer.report', ['report' => $report]))->assertRedirect();

    $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.entity_types']);

    $this->get(route('admin.masterdata.model_transfer.report', ['report' => $report]))->assertForbidden();
});

it('rejects uploads that are not a json bundle within the size limit', function (Closure $file) {
    $this->loginAsAdmin();

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => $file()], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    expect(($this->type)('site'))->toBeNull();
})->with([
    'not json'     => [fn () => UploadedFile::fake()->createWithContent('model.csv', "code,name\nsite,Site")],
    'too large'    => [fn () => UploadedFile::fake()->create('model.json', (int) config('masterdata.model_transfer.max_file_kb') + 1, 'application/json')],
]);

it('forbids model export and import without their permissions', function () {
    $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.entity_types']);

    $this->post(route('admin.masterdata.model_transfer.export'))->assertForbidden();

    $this->post(route('admin.masterdata.model_transfer.import'), ['file' => UploadedFile::fake()->createWithContent('model.json', json_encode(($this->bundle)()))], ['Accept' => 'application/json'])
        ->assertForbidden();

    expect(($this->type)('site'))->toBeNull();
});

it('shows the model transfer actions on the entity types page for permitted admins', function () {
    $this->loginAsAdmin();

    $this->get(route('admin.masterdata.entity_types.index'))
        ->assertOk()
        ->assertSee(route('admin.masterdata.model_transfer.export'), false)
        ->assertSee(route('admin.masterdata.model_transfer.import'), false)
        ->assertSeeText(trans('masterdata::app.model-transfer.import.title'));
});

it('keeps approval required and subtree access when the bundle omits them', function () {
    $this->importer->import(($this->bundle)(), false);

    ($this->type)('site')->update(['approval_required' => true, 'is_scoped' => true]);

    $bundle = ($this->bundle)();
    unset($bundle['entity_types'][0]['approval_required'], $bundle['entity_types'][0]['is_scoped']);

    $this->importer->import($bundle, false);

    expect(($this->type)('site')->approval_required)->toBeTrue()
        ->and(($this->type)('site')->is_scoped)->toBeTrue();
});

it('imports the rest of a bundle and logs the approval setting it may not change', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $this->importer->import(($this->bundle)(), false);

    ($this->type)('site')->update(['approval_required' => true]);

    $admin = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.entity_types', 'masterdata.entity_types.model_import']);

    $bundle = ($this->bundle)();
    $bundle['entity_types'][0]['sort_order'] = 7;
    $bundle['entity_types'][1]['approval_required'] = true;

    $job = modelImportJob($bundle, $admin->id);

    dispatch_sync($job);

    $log = file_get_contents(storage_path('logs/job-tracker/'.$job->trackId.'/job.log'));

    expect(JobTrack::query()->find($job->trackId)->state)->toBe('completed')
        ->and(($this->type)('site')->approval_required)->toBeTrue()
        ->and(($this->type)('site')->sort_order)->toBe(7)
        ->and(($this->type)('line')->approval_required)->toBeFalse()
        ->and($log)->toContain('site_'.$this->prefix.': Approval Required was not changed')
        ->and($log)->toContain('line_'.$this->prefix.': Approval Required was not changed');
});

it('lets an admin with the governance permission change approval required by import', function () {
    Storage::fake('private');
    Event::fake([NotificationEvent::class]);

    $this->importer->import(($this->bundle)(), false);

    ($this->type)('site')->update(['approval_required' => true]);

    $admin = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.entity_types', 'masterdata.entity_types.model_import', 'masterdata.entity_types.governance']);

    dispatch_sync(modelImportJob(($this->bundle)(), $admin->id));

    expect(($this->type)('site')->approval_required)->toBeFalse();
});

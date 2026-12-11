<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Exceptions\ChangeRequestConflictException;
use Webkul\MasterDataManagement\Models\ChangeRequest;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Models\Field;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Repositories\CodeListRepository;
use Webkul\MasterDataManagement\Repositories\CodeRepository;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\RoleEntityPermissionRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Services\ChangeRequestDiff;
use Webkul\MasterDataManagement\Services\ChangeRequestService;
use Webkul\MasterDataManagement\Services\CodeListPublisher;
use Webkul\MasterDataManagement\Services\FieldService;
use Webkul\MasterDataManagement\Services\MeasurementFamilies;
use Webkul\MasterDataManagement\Services\RecordEraser;
use Webkul\MasterDataManagement\Services\RecordFormBuilder;
use Webkul\MasterDataManagement\Services\RecordPresenter;
use Webkul\MasterDataManagement\Services\RecordWriter;
use Webkul\MasterDataManagement\Services\XrefService;
use Webkul\Measurement\Models\MeasurementFamily;

it('lists only records of the chosen type', function () {
    $this->loginAsAdmin();

    $line = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id']);
    $asset = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('asset'), 'code_strategy' => 'source_id']);
    $writer = app(RecordWriter::class);

    $record = $writer->create($line, ['code' => 'L-1', 'label' => 'Line One'], null);
    $writer->create($asset, ['code' => 'A-1', 'label' => 'Pump'], null);

    $erp = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('erp'), 'name' => 'ERP', 'type' => 'erp']);
    $mes = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('mes'), 'name' => 'MES', 'type' => 'mes']);
    app(XrefService::class)->attach($record, $erp, 'E-77');
    app(XrefService::class)->attach($record, $mes, 'M-5');

    $this->get(route('admin.masterdata.records.index', $line->code))->assertOk();

    $rows = $this->ajaxGrid(route('admin.masterdata.records.index', $line->code))->assertOk()->json('records');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['code'])->toBe('L-1')
        ->and($rows[0]['label'])->toBe('Line One')
        ->and($rows[0]['external_ids'])->toContain($erp->code.':E-77')
        ->and($rows[0]['external_ids'])->toContain($mes->code.':M-5');

    $codes = collect($this->ajaxGrid(route('admin.masterdata.records.index', $asset->code))->json('records'))->pluck('code');

    expect($codes->all())->toBe(['A-1']);
});

it('lists every external id of a record linked to many source systems without cutting the list short', function () {
    $this->loginAsAdmin();

    $line = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id']);
    $record = app(RecordWriter::class)->create($line, ['code' => 'L-1', 'label' => 'Line One'], null);

    $codes = [];

    foreach (range(1, 60) as $index) {
        $system = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('sys'.$index), 'name' => 'System '.$index, 'type' => 'erp']);
        app(XrefService::class)->attach($record, $system, 'EXTERNAL-ID-'.$index);
        $codes[] = $system->code.':EXTERNAL-ID-'.$index;
    }

    $externalIds = $this->ajaxGrid(route('admin.masterdata.records.index', $line->code))->assertOk()->json('records.0.external_ids');

    expect(explode(', ', $externalIds))->toHaveCount(60)
        ->and($externalIds)->toContain(collect($codes)->sort()->last());
});

it('returns 404 for an unknown entity type', function () {
    $this->loginAsAdmin();

    $this->get(route('admin.masterdata.records.index', 'nope'))->assertNotFound();
});

it('shows xrefs on the record page', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id']);
    $record = app(RecordWriter::class)->create($type, ['code' => 'L-1', 'label' => 'Line One', 'values' => ['common' => ['speed' => 'fast']]], null);
    $erp = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('erp'), 'name' => 'ERP', 'type' => 'erp']);
    app(XrefService::class)->attach($record, $erp, 'E-77');

    $this->get(route('admin.masterdata.records.edit', $record->uuid))
        ->assertOk()
        ->assertSee('Line One')
        ->assertSee('E-77')
        ->assertSee($erp->code)
        ->assertSee('speed');
});

it('follows a merged record to its survivor and 404s on unknown uuids', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id']);
    $writer = app(RecordWriter::class);
    $survivor = $writer->create($type, ['code' => 'L-1', 'label' => 'Survivor'], null);
    $loser = $writer->create($type, ['code' => 'L-2', 'label' => 'Loser'], null);
    $loser->forceFill(['status' => 'merged', 'merged_into_id' => $survivor->id])->save();

    $this->get(route('admin.masterdata.records.edit', $loser->uuid))->assertOk()->assertSee('Survivor');

    $this->get(route('admin.masterdata.records.edit', '00000000-0000-0000-0000-000000000000'))->assertNotFound();
});

it('forbids users without masterdata.records acl', function () {
    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id']);
    $record = app(RecordWriter::class)->create($type, ['code' => 'L-1', 'label' => 'A'], null);

    $this->loginWithPermissions('custom', ['dashboard']);

    $this->get(route('admin.masterdata.records.index', $type->code))->assertForbidden();
    $this->get(route('admin.masterdata.records.edit', $record->uuid))->assertForbidden();
});

it('lists active entity types with record counts on the dashboard', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $active = $repository->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'name' => 'Production Line']);
    $draft = $repository->create(['code' => $this->uniqueCode('draftie')]);
    $writer = app(RecordWriter::class);
    $writer->create($active, ['code' => 'L-1', 'label' => 'A'], null);
    $writer->create($active, ['code' => 'L-2', 'label' => 'B'], null);

    $this->get(route('admin.masterdata.dashboard.index'))
        ->assertOk()
        ->assertSee(route('admin.masterdata.records.index', $active->code), false)
        ->assertDontSee(route('admin.masterdata.records.index', $draft->code), false);
});

function recordTypeWithUpload(string $code, array $field = []): array
{
    Storage::fake('private');

    $type = app(EntityTypeRepository::class)->create(['code' => $code, 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);

    app(FieldService::class)->create($type, $field + ['code' => 'doc', 'type' => 'file']);
    app(FieldService::class)->create($type, ['code' => 'note', 'type' => 'integer']);

    return [$type, fn (array $values) => ['code' => 'R-1', 'values' => ['common' => $values]]];
}

function uploadedRecord(EntityType $type): Record
{
    return Record::query()->where('entity_type_id', $type->id)->firstOrFail();
}

it('stores an uploaded file of a record on the private disk', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'), ['is_required' => true]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $path = uploadedRecord($type)->values['common']['doc'];

    expect($path)->toStartWith('masterdata/records/'.$type->code.'/R-1/doc/')->toEndWith('/spec.txt')
        ->and(Storage::disk('private')->allFiles())->toBe([$path]);
    Storage::disk('private')->assertExists($path);
});

it('requires a file for a required file field', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'), ['is_required' => true]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['note' => '1']))
        ->assertJsonValidationErrors('values.common.doc');
});

it('refuses an upload of the wrong type or over the size limit', function (string $fieldType, string $name, int $kilobytes) {
    $this->loginAsAdmin();
    config(['masterdata.files.max_kb' => 1]);
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'), ['type' => $fieldType]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent($name, str_repeat('a', $kilobytes * 1024))]))
        ->assertJsonValidationErrors('values.common.doc');

    expect(Storage::disk('private')->allFiles())->toBe([]);
})->with([
    'script in a file field' => ['file', 'shell.php', 1],
    'text in an image field' => ['image', 'photo.txt', 1],
    'too large'              => ['file', 'spec.txt', 2],
]);

it('discards the upload when the record is not saved', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello'), 'note' => 'abc']))
        ->assertJsonValidationErrors('values.common.note');

    expect(Storage::disk('private')->allFiles())->toBe([]);
});

it('keeps, removes and never takes a typed path for a record file', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $record = uploadedRecord($type);
    $path = $record->values['common']['doc'];
    $save = fn (array $values) => $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->refresh()->revision, 'values' => ['common' => $values]])->assertOk();

    $save(['note' => '1']);
    $save(['doc' => '../../.env']);

    expect($record->refresh()->values['common']['doc'])->toBe($path);

    $save(['doc' => '']);

    expect($record->refresh()->values['common']['doc'])->toBeNull();
    Storage::disk('private')->assertExists($path);
});

it('serves a record file only to an admin who may view the record', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $record = uploadedRecord($type);
    $url = route('admin.masterdata.records.file', ['uuid' => $record->uuid, 'fieldCode' => 'doc']);

    $this->get(route('admin.masterdata.records.edit', $record->uuid))->assertOk()->assertSee('<v-mdm-media', false)->assertSee('<v-media-files', false)->assertSee('spec.txt');
    $this->get($url)->assertOk()->assertDownload('spec.txt');

    $this->loginWithPermissions('custom', ['dashboard']);

    $this->get($url)->assertForbidden();
});

it('does not serve a path outside the record files folder', function () {
    $this->loginAsAdmin();
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    Storage::disk('private')->put('secret.txt', 'secret');

    $record = app(RecordWriter::class)->create($type, ['code' => 'R-1', 'values' => ['common' => ['doc' => 'secret.txt']]], null);

    $this->get(route('admin.masterdata.records.file', ['uuid' => $record->uuid, 'fieldCode' => 'doc']))->assertNotFound();
});

it('deletes current and replaced files when the record is erased', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('old.txt', 'old')]))->assertOk();

    $record = uploadedRecord($type);

    $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->revision, 'values' => ['common' => ['doc' => UploadedFile::fake()->createWithContent('new.txt', 'new')]]])->assertOk();

    expect(Storage::disk('private')->allFiles())->toHaveCount(2);

    $writer = app(RecordWriter::class);
    $retired = $writer->retire($record->refresh(), $record->revision, null);
    app(RecordEraser::class)->erase($retired, $retired->revision, null);

    expect(Storage::disk('private')->allFiles())->toBe([]);
});

it('takes the upload lists the media tiles post and keeps the file when they post an empty one', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => [UploadedFile::fake()->createWithContent('spec.txt', 'hello')]]))->assertOk();

    $record = uploadedRecord($type);
    $path = $record->values['common']['doc'];

    expect($path)->toEndWith('/spec.txt');

    $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->revision, 'values' => ['common' => ['doc' => [null]]]])->assertOk();

    expect($record->refresh()->values['common']['doc'])->toBe($path);
});

it('files a new record upload under its generated code', function () {
    $this->loginAsAdmin();
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    $type->update(['code_strategy' => 'pattern', 'code_pattern' => 'AS-{seq:4}']);

    $this->postJson(route('admin.masterdata.records.store', $type->code), ['values' => ['common' => ['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]]])->assertOk();

    $record = uploadedRecord($type);
    $path = $record->values['common']['doc'];

    expect($path)->toStartWith('masterdata/records/'.$type->code.'/'.$record->code.'/doc/')
        ->and(Storage::disk('private')->allFiles())->toBe([$path]);
});

it('keeps the files of a record inside the type folder whatever its code holds', function (string $code) {
    $this->loginAsAdmin();
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), ['code' => $code, 'values' => ['common' => ['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]]])->assertOk();

    $path = uploadedRecord($type)->values['common']['doc'];
    $segments = explode('/', $path);

    expect($segments)->toHaveCount(7)
        ->and($segments[2])->toBe($type->code)
        ->and($segments[3])->toMatch('/^[A-Za-z0-9_\\-]+$/')
        ->and($segments[3])->not->toBe('_new')
        ->and(Storage::disk('private')->allFiles())->toBe([$path]);
})->with(['parent folders' => '../../etc', 'slashes' => 'A/B', 'the holding folder name' => '_new']);

it('moves the upload of a held new record into its folder on approval', function () {
    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));
    $type->update(['approval_required' => true]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'create']]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $held = Storage::disk('private')->allFiles();

    expect($held)->toHaveCount(1)
        ->and($held[0])->toStartWith('masterdata/records/'.$type->code.'/_new/doc/');

    $request = ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
    app(ChangeRequestService::class)->approve($request, $this->loginAsAdmin(), null);

    $path = uploadedRecord($type)->values['common']['doc'];

    expect($path)->toStartWith('masterdata/records/'.$type->code.'/R-1/doc/')
        ->and(Storage::disk('private')->allFiles())->toBe([$path]);
});

it('refuses a record file path the record does not already hold', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $owner = uploadedRecord($type);
    $path = $owner->values['common']['doc'];
    $writer = app(RecordWriter::class);

    expect(fn () => $writer->create($type, ['code' => 'R-2', 'values' => ['common' => ['doc' => $path]]], null))
        ->toThrow(ValidationException::class);

    $other = $writer->create($type, ['code' => 'R-3', 'values' => ['common' => ['doc' => 'imports/own.txt']]], null);

    expect(fn () => $writer->update($other, ['values' => ['common' => ['doc' => $path]]], $other->revision, null))
        ->toThrow(ValidationException::class);

    $kept = $writer->update($owner, ['values' => ['common' => ['doc' => $path, 'note' => 1]]], $owner->revision, null);

    expect($kept->values['common']['doc'])->toBe($path);
});

it('refuses a record file path that only a text field of the record holds', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));
    app(FieldService::class)->create($type, ['code' => 'memo', 'type' => 'text']);

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $path = uploadedRecord($type)->values['common']['doc'];
    $writer = app(RecordWriter::class);
    $other = $writer->create($type, ['code' => 'R-2', 'values' => ['common' => ['memo' => $path]]], null);

    expect(fn () => $writer->update($other, ['values' => ['common' => ['doc' => $path]]], $other->revision, null))
        ->toThrow(ValidationException::class);
});

it('keeps the pending upload of another request when one naming it in a text field is rejected', function () {
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    app(FieldService::class)->create($type, ['code' => 'memo', 'type' => 'text']);

    $first = heldRecordFile($type, $this);
    $path = $first->input['values']['common']['doc'];

    $this->postJson(route('admin.masterdata.records.store', $type->code), ['code' => 'R-2', 'values' => ['common' => ['memo' => $path]]])->assertOk();

    $second = ChangeRequest::query()->where('entity_type_id', $type->id)->whereKeyNot($first->id)->firstOrFail();
    app(ChangeRequestService::class)->reject($second, $this->loginAsAdmin(), null);

    Storage::disk('private')->assertExists($path);
});

it('discards the upload of a rejected request when its file field was archived meanwhile', function () {
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    $request = heldRecordFile($type, $this);

    Field::query()->where('entity_type_id', $type->id)->where('code', 'doc')->firstOrFail()->forceFill(['is_archived' => true])->save();
    app()->forgetScopedInstances();

    app(ChangeRequestService::class)->reject($request, $this->loginAsAdmin(), null);

    expect(Storage::disk('private')->allFiles())->toBe([]);
});

it('discards the upload of a per locale file field when the request is rejected', function () {
    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    app(FieldService::class)->create($type, ['code' => 'sheet', 'type' => 'file', 'value_per_locale' => true]);
    $type->update(['approval_required' => true]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'create']]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), ['code' => 'R-1', 'values' => ['locale_specific' => ['en_US' => ['sheet' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]]]])->assertOk();

    expect(Storage::disk('private')->allFiles())->toHaveCount(1);

    $request = ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
    app(ChangeRequestService::class)->reject($request, $this->loginAsAdmin(), null);

    expect(Storage::disk('private')->allFiles())->toBe([]);
});

it('leaves the files of other records alone when a record is erased', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $path = uploadedRecord($type)->values['common']['doc'];
    $writer = app(RecordWriter::class);
    $other = $writer->create($type, ['code' => 'R-2'], null);
    $other->forceFill(['values' => ['common' => ['doc' => $path]]])->save();

    $retired = $writer->retire($other, $other->revision, null);
    app(RecordEraser::class)->erase($retired, $retired->revision, null);

    Storage::disk('private')->assertExists($path);
});

it('discards the upload of a held new record that is rejected', function () {
    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));
    $type->update(['approval_required' => true]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'create']]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]))->assertOk();

    $request = ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
    app(ChangeRequestService::class)->reject($request, $this->loginAsAdmin(), null);

    expect(Storage::disk('private')->allFiles())->toBe([]);
});

it('keeps only the file a decided update leaves in use', function (string $decision) {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('old.txt', 'old')]))->assertOk();

    $record = uploadedRecord($type);
    $old = $record->values['common']['doc'];
    $type->update(['approval_required' => true]);
    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.edit']);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'edit']]);

    $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->revision, 'values' => ['common' => ['doc' => UploadedFile::fake()->createWithContent('new.txt', 'new')]]])->assertOk();

    expect(Storage::disk('private')->allFiles())->toHaveCount(2);

    $request = ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
    $approver = $this->loginAsAdmin();
    $service = app(ChangeRequestService::class);

    if ($decision === 'stale') {
        $record->forceFill(['revision' => $record->revision + 1])->save();

        expect(fn () => $service->approve($request, $approver, null))->toThrow(ChangeRequestConflictException::class);
    } else {
        $service->{$decision}($request, $approver, null);
    }

    $current = $record->refresh()->values['common']['doc'];

    if ($decision === 'approve') {
        expect($current)->toEndWith('/new.txt');
        Storage::disk('private')->assertExists([$old, $current]);
    } else {
        expect($current)->toBe($old)
            ->and(Storage::disk('private')->allFiles())->toBe([$old]);
    }
})->with(['approve', 'reject', 'stale']);

function heldRecordFile(EntityType $type, $test): ChangeRequest
{
    $author = $test->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);
    $type->update(['approval_required' => true]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'create']]);

    $test->postJson(route('admin.masterdata.records.store', $type->code), ['code' => 'R-1', 'values' => ['common' => ['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'hello')]]])->assertOk();

    return ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
}

function requestFileUrl(ChangeRequest $request, string $side = 'after'): string
{
    return route('admin.masterdata.approvals.file', ['id' => $request->id, 'side' => $side, 'fieldCode' => 'doc']);
}

it('lets the files of a change request be opened before and after it is approved', function () {
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    $request = heldRecordFile($type, $this);
    $approver = $this->loginAsAdmin();
    $url = requestFileUrl($request);

    $this->get(route('admin.masterdata.approvals.show', $request->id))->assertOk()
        ->assertSee($url, false)->assertSee('spec.txt')->assertDontSee('/_new/', false);
    $this->get($url)->assertOk()->assertDownload('spec.txt');
    $this->get(requestFileUrl($request, 'before'))->assertNotFound();

    app(ChangeRequestService::class)->approve($request, $approver, null);

    $this->get(route('admin.masterdata.approvals.show', $request->id))->assertOk()->assertSee($url, false);
    $this->get($url)->assertOk()->assertDownload('spec.txt');
});

it('shows only the file name of a rejected upload', function () {
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    $request = heldRecordFile($type, $this);
    app(ChangeRequestService::class)->reject($request, $this->loginAsAdmin(), null);

    $this->get(route('admin.masterdata.approvals.show', $request->id))->assertOk()
        ->assertSee('spec.txt')->assertDontSee(requestFileUrl($request), false);
    $this->get(requestFileUrl($request))->assertNotFound();
});

it('forbids the files of a change request to an admin who may not open it', function () {
    [$type] = recordTypeWithUpload($this->uniqueCode('asset'));
    $request = heldRecordFile($type, $this);

    $this->loginWithPermissions('custom', ['dashboard']);

    $this->get(requestFileUrl($request))->assertForbidden();
});

it('lists a replaced file of the same name and opens both versions', function () {
    $this->loginAsAdmin();
    [$type, $input] = recordTypeWithUpload($this->uniqueCode('asset'));

    $this->postJson(route('admin.masterdata.records.store', $type->code), $input(['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'old')]))->assertOk();

    $record = uploadedRecord($type);
    $type->update(['approval_required' => true]);
    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.edit']);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'edit']]);

    $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->revision, 'values' => ['common' => ['doc' => UploadedFile::fake()->createWithContent('spec.txt', 'new')]]])->assertOk();

    $request = ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
    $this->loginAsAdmin();

    $this->get(route('admin.masterdata.approvals.show', $request->id))->assertOk()
        ->assertSee(requestFileUrl($request, 'before'), false)->assertSee(requestFileUrl($request), false);

    expect($this->get(requestFileUrl($request, 'before'))->assertOk()->streamedContent())->toBe('old')
        ->and($this->get(requestFileUrl($request))->assertOk()->streamedContent())->toBe('new');
});

it('shows boolean, measurement and datetime values of a change request as readable text', function () {
    $family = $this->uniqueCode('weight');
    MeasurementFamily::query()->create(['code' => $family, 'name' => 'Weight', 'standard_unit' => 'KG', 'units' => [['code' => 'KG', 'symbol' => 'kg', 'labels' => ['en_US' => 'Kilogram']]]]);

    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);
    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('asset'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'approval_required' => true]);
    app(FieldService::class)->create($type, ['code' => 'flag', 'type' => 'boolean']);
    app(FieldService::class)->create($type, ['code' => 'weight', 'type' => 'measurement', 'measurement_family' => $family]);
    app(FieldService::class)->create($type, ['code' => 'checked_at', 'type' => 'datetime']);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['view', 'create']]);

    $this->postJson(route('admin.masterdata.records.store', $type->code), ['code' => 'R-1', 'values' => ['common' => [
        'flag'       => '0',
        'weight'     => ['value' => '5', 'unit' => 'KG'],
        'checked_at' => '2026-12-07 10:00:00',
    ]]])->assertOk();

    $request = ChangeRequest::query()->where('entity_type_id', $type->id)->firstOrFail();
    $after = array_column(app(ChangeRequestDiff::class)->rows($request, $this->loginAsAdmin()), 'after');
    $unit = app(MeasurementFamilies::class)->unitOptions($family)[0]['label'];

    expect($after)->toContain('false', '5 '.$unit, '2026-12-07 10:00:00');
});

it('shows a stored datetime of a record in the app time zone without the ISO markers', function () {
    $this->loginAsAdmin();
    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('asset'), 'code_strategy' => 'source_id']);
    app(FieldService::class)->create($type, ['code' => 'checked_at', 'type' => 'datetime']);

    $record = app(RecordWriter::class)->create($type, ['code' => 'R-1', 'values' => ['common' => ['checked_at' => '2026-12-07T10:00:00+05:30']]], null);
    $expected = Date::parse('2026-12-07T10:00:00+05:30')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

    expect(app(RecordFormBuilder::class)->groups($type, $record)[0]['fields'][0]['display'])->toBe($expected)
        ->and(app(RecordPresenter::class)->valueRows($record)[0]['value'])->toBe($expected);
});

it('shows a multiselect value as a comma separated list', function () {
    $field = (new Field)->forceFill(['type' => 'multiselect']);

    expect(app(RecordFormBuilder::class)->display(['red', 'blue'], $field))->toBe('red, blue');
});

it('sends a code list field only the stored codes and leaves the rest to the paged picker', function () {
    $this->loginAsAdmin();

    $list = app(CodeListRepository::class)->createWithDraft(['code' => $this->uniqueCode('colour'), 'en_US' => ['name' => 'Colour']]);
    $draft = $list->versions()->first();

    foreach (range(1, 45) as $number) {
        app(CodeRepository::class)->create(['version_id' => $draft->id, 'code' => sprintf('colour_%02d', $number), 'sort' => $number, 'is_active' => true, 'en_US' => ['label' => sprintf('Shade %02d', $number)]]);
    }

    app(CodeListPublisher::class)->publish($draft);

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('paint'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
    app(FieldService::class)->create($type, ['code' => 'colour', 'type' => 'select', 'code_list_id' => $list->id]);
    $record = app(RecordWriter::class)->create($type, ['code' => 'P-1', 'values' => ['common' => ['colour' => 'colour_23']]], null);

    $this->get(route('admin.masterdata.records.edit', $record->uuid))
        ->assertOk()
        ->assertSee('Shade 23')
        ->assertDontSee('Shade 07')
        ->assertSee(route('admin.masterdata.records.options', $type->code), false);

    $first = $this->getJson(route('admin.masterdata.records.options', ['entity_type' => $type->code, 'field' => 'colour']))->assertOk();
    $third = $this->getJson(route('admin.masterdata.records.options', ['entity_type' => $type->code, 'field' => 'colour', 'page' => 3]))->assertOk();

    expect($first->json('options'))->toHaveCount(20)
        ->and($first->json('lastPage'))->toBe(2)
        ->and($third->json('options'))->toHaveCount(5)
        ->and($third->json('lastPage'))->toBe(3);
});

it('prints saved references with their labels so that opening a picker changes nothing', function (bool $multiple) {
    $this->loginAsAdmin();

    $types = app(EntityTypeRepository::class);
    $site = $types->create(['code' => $this->uniqueCode('site'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
    $line = $types->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
    app(FieldService::class)->create($line, ['code' => 'site', 'type' => 'reference', 'multiple' => $multiple, 'reference_entity_type_id' => $site->id]);

    $writer = app(RecordWriter::class);
    $plant = $writer->create($site, ['code' => 'S-1', 'label' => 'Pune'], null);
    $record = $writer->create($line, ['code' => 'L-1', 'label' => 'Line', 'values' => ['common' => ['site' => $multiple ? [$plant->uuid] : $plant->uuid]]], null);

    $option = app(RecordPresenter::class)->option($plant);

    $this->get(route('admin.masterdata.records.edit', $record->uuid))
        ->assertOk()
        ->assertSee(e(json_encode($multiple ? [$option] : $option)), false);
})->with([false, true]);

it('pages the records a reference field offers', function () {
    $this->loginAsAdmin();

    $types = app(EntityTypeRepository::class);
    $site = $types->create(['code' => $this->uniqueCode('site'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
    $line = $types->create(['code' => $this->uniqueCode('line'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
    app(FieldService::class)->create($line, ['code' => 'site', 'type' => 'reference', 'reference_entity_type_id' => $site->id]);

    foreach (range(1, 21) as $number) {
        app(RecordWriter::class)->create($site, ['code' => sprintf('S-%02d', $number), 'label' => 'Site'], null);
    }

    $first = $this->getJson(route('admin.masterdata.records.options', [$line->code, 'field' => 'site']))->assertOk();
    $second = $this->getJson(route('admin.masterdata.records.options', [$line->code, 'field' => 'site', 'page' => 2]))->assertOk();

    expect($first->json('options'))->toHaveCount(20)
        ->and($first->json('lastPage'))->toBe(2)
        ->and($second->json('options'))->toHaveCount(1);
});

it('leaves empty reference pickers without a value, so their required rule still applies', function (bool $multiple) {
    $this->loginAsAdmin();

    $types = app(EntityTypeRepository::class);
    $site = $types->create(['code' => $this->uniqueCode('site'), 'status' => EntityTypeStatus::Active->value]);
    $line = $types->create(['code' => $this->uniqueCode('line'), 'status' => EntityTypeStatus::Active->value]);
    app(FieldService::class)->create($line, ['code' => 'site', 'type' => 'reference', 'multiple' => $multiple, 'is_required' => true, 'reference_entity_type_id' => $site->id]);

    $this->get(route('admin.masterdata.records.create', $line->code))
        ->assertOk()
        ->assertDontSee('value="null"', false)
        ->assertDontSee('value="[]" rules="required"', false)
        ->assertDontSee('value="[]" name="values[common][site]" rules', false);
})->with([false, true]);

describe('retired values', function () {
    beforeEach(function () {
        $this->recordWithRetiredValues = function (): Record {
            $test = $this;

            $lists = app(CodeListRepository::class);
            $list = $lists->createWithDraft(['code' => $test->uniqueCode('colour'), 'en_US' => ['name' => 'Colour']]);
            $draft = $list->versions()->first();

            foreach (['red' => 'Red', 'blue' => 'Blue', 'green' => 'Green'] as $code => $label) {
                app(CodeRepository::class)->create(['version_id' => $draft->id, 'code' => $code, 'is_active' => true, 'en_US' => ['label' => $label]]);
            }

            app(CodeListPublisher::class)->publish($draft);

            $types = app(EntityTypeRepository::class);
            $site = $types->create(['code' => $test->uniqueCode('site'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
            $type = $types->create(['code' => $test->uniqueCode('item'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
            $writer = app(RecordWriter::class);
            $target = $writer->create($site, ['code' => 'S-1', 'label' => 'Old Site'], null);

            $fields = app(FieldService::class);
            $fields->create($type, ['code' => 'many', 'type' => 'multiselect', 'code_list_id' => $list->id]);
            $fields->create($type, ['code' => 'one', 'type' => 'select', 'code_list_id' => $list->id]);
            $fields->create($type, ['code' => 'site', 'type' => 'reference', 'reference_entity_type_id' => $site->id]);

            $record = $writer->create($type, ['code' => 'P-1', 'values' => ['common' => ['many' => ['red', 'blue'], 'one' => 'red', 'site' => $target->uuid]]], null);

            $writer->retire($target, $target->revision, null);

            $next = $lists->createDraftFrom($list->fresh());
            $next->codes()->whereIn('code', ['red', 'green'])->get()->each->delete();
            app(CodeListPublisher::class)->publish($next);

            app()->forgetScopedInstances();

            return $record->refresh();
        };
    });

    it('offers the retired values a record already holds, marked as retired', function () {
        $this->loginAsAdmin();

        $record = ($this->recordWithRetiredValues)();

        $controls = collect(app(RecordFormBuilder::class)->groups($record->entityType, $record)[0]['fields'])->keyBy('code');

        $retired = fn (string $label): string => trans('masterdata::app.records.form.retired-option', ['label' => $label]);

        expect(array_column($controls['many']['options'], 'id'))->toBe(['red', 'blue'])
            ->and(array_column($controls['many']['options'], 'label'))->toBe([$retired('Red'), 'Blue'])
            ->and(array_column($controls['one']['options'], 'label'))->toBe([$retired('Red')])
            ->and($controls['site']['options'])->toHaveCount(1)
            ->and($controls['site']['options'][0]['label'])->toContain('S-1')->toContain($retired(''));
    });

    it('saves a record again with the retired values it already holds', function (array $input) {
        $this->loginAsAdmin();

        $record = ($this->recordWithRetiredValues)();

        $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['label' => 'Renamed', 'revision' => $record->revision] + $input)->assertOk();

        expect($record->refresh()->label)->toBe('Renamed')
            ->and($record->values['common']['many'])->toBe(['red', 'blue'])
            ->and($record->values['common']['one'])->toBe('red');
    })->with([
        'without the fields' => [[]],
        'sending them back'  => [['values' => ['common' => ['many' => 'red,blue', 'one' => 'red']]]],
    ]);

    it('saves what its form posts back for the retired values', function () {
        $this->loginAsAdmin();

        $record = ($this->recordWithRetiredValues)();

        $controls = collect(app(RecordFormBuilder::class)->groups($record->entityType, $record)[0]['fields'])->keyBy('code');

        $target = $controls['site']['options'][0]['id'];

        $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->revision, 'values' => ['common' => [
            'many' => implode(',', array_column($controls['many']['options'], 'id')),
            'one'  => $controls['one']['options'][0]['id'],
            'site' => $target,
        ]]])->assertOk();

        app()->forgetScopedInstances();

        expect(app(RecordFormBuilder::class)->groups($record->entityType, $record->refresh())[0]['fields'])
            ->sequence(
                fn ($field) => $field->options->toHaveCount(2),
                fn ($field) => $field->options->toHaveCount(1),
                fn ($field) => $field->options->{0}->id->toBe($target),
            );
    });

    it('refuses a retired code the record does not already hold', function (array $common) {
        $this->loginAsAdmin();

        $record = ($this->recordWithRetiredValues)();

        $this->putJson(route('admin.masterdata.records.update', $record->uuid), ['revision' => $record->revision, 'values' => ['common' => $common]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['values.common.'.array_key_first($common)]);
    })->with([
        'added to a multiselect' => [['many' => 'red,blue,green']],
        'chosen in a select'     => [['one' => 'green']],
    ]);
});

it('serves code list options, and no records, to a role that may only create', function () {
    $list = app(CodeListRepository::class)->createWithDraft(['code' => $this->uniqueCode('colour'), 'en_US' => ['name' => 'Colour']]);
    $draft = $list->versions()->first();
    app(CodeRepository::class)->create(['version_id' => $draft->id, 'code' => 'red', 'is_active' => true, 'en_US' => ['label' => 'Red']]);
    app(CodeListPublisher::class)->publish($draft);

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('paint'), 'status' => EntityTypeStatus::Active->value, 'is_hierarchical' => true]);
    $fields = app(FieldService::class);
    $fields->create($type, ['code' => 'one', 'type' => 'select', 'code_list_id' => $list->id]);
    $fields->create($type, ['code' => 'many', 'type' => 'multiselect', 'code_list_id' => $list->id]);
    $fields->create($type, ['code' => 'peer', 'type' => 'reference', 'reference_entity_type_id' => $type->id]);

    $author = $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($type->id, [$author->role_id => ['create']]);

    $options = fn (array $query) => $this->getJson(route('admin.masterdata.records.options', ['entity_type' => $type->code] + $query));

    $options(['field' => 'one'])->assertOk()->assertJsonPath('options.0.id', 'red');
    $options(['field' => 'many'])->assertOk()->assertJsonPath('options.0.id', 'red');
    $options(['field' => 'peer'])->assertForbidden();
    $options(['field' => 'missing'])->assertForbidden();
    $options([])->assertForbidden();
});

it('refuses code list options to a role with no grant on the type', function () {
    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('paint'), 'status' => EntityTypeStatus::Active->value]);
    app(FieldService::class)->create($type, ['code' => 'one', 'type' => 'select', 'code_list_id' => app(CodeListRepository::class)->createWithDraft(['code' => $this->uniqueCode('colour')])->id]);

    $this->loginWithPermissions('custom', ['masterdata', 'masterdata.records', 'masterdata.records.create']);

    $this->getJson(route('admin.masterdata.records.options', ['entity_type' => $type->code, 'field' => 'one']))->assertForbidden();
});

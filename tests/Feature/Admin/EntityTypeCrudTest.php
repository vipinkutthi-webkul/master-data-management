<?php

use Webkul\Attribute\Models\Attribute;
use Webkul\MasterDataManagement\Enums\CodeStrategy;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Enums\MasteringStyle;
use Webkul\MasterDataManagement\Models\AttributeMasterDataReference;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\MatchCandidateRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Services\FieldService;
use Webkul\MasterDataManagement\Services\RecordWriter;

it('creates an entity type with translated name', function () {
    $this->loginAsAdmin();

    $code = $this->uniqueCode('supplier');

    $this->postJson(route('admin.masterdata.entity_types.store'), [
        'code' => $code,
        'name' => 'Supplier',
    ])
        ->assertOk()
        ->assertJsonStructure(['redirect_url', 'message']);

    $type = EntityType::query()->where('code', $code)->first();

    expect($type)->not->toBeNull()
        ->and($type->mastering_style)->toBe(MasteringStyle::Consolidation)
        ->and($type->code_strategy)->toBe(CodeStrategy::Pattern)
        ->and($type->status)->toBe(EntityTypeStatus::Draft)
        ->and($type->code_pattern)->toBe('{TYPE}-{seq:6}')
        ->and($type->schema_version)->toBe(0)
        ->and($type->translate(core()->getDefaultLocaleCodeFromDefaultChannel())->name)->toBe('Supplier');
});

it('updates settings and translations', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create([
        'code'                                           => $this->uniqueCode('site'),
        core()->getDefaultLocaleCodeFromDefaultChannel() => ['name' => 'Site'],
    ]);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), [
        'translations'    => [core()->getDefaultLocaleCodeFromDefaultChannel() => ['name' => 'Plant', 'description' => 'A plant']],
        'mastering_style' => 'centralized',
        'code_strategy'   => 'source_id',
        'is_hierarchical' => true,
        'status'          => 'active',
        'settings'        => ['sla_hours' => ['review' => 24]],
    ])
        ->assertOk()
        ->assertJsonStructure(['redirect_url', 'message']);

    $type->refresh();

    expect($type->mastering_style)->toBe(MasteringStyle::Centralized)
        ->and($type->is_hierarchical)->toBeTrue()
        ->and($type->status)->toBe(EntityTypeStatus::Active)
        ->and($type->settings)->toBe(['sla_hours' => ['review' => 24]])
        ->and($type->translate(core()->getDefaultLocaleCodeFromDefaultChannel())->name)->toBe('Plant');
});

it('rejects duplicate or invalid codes', function (string $code) {
    $this->loginAsAdmin();

    $existing = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line')]);

    $code = $code === 'duplicate' ? $existing->code : $code;

    $this->postJson(route('admin.masterdata.entity_types.store'), ['code' => $code, 'name' => 'X'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');
})->with(['duplicate' => 'duplicate', 'uppercase' => 'Line', 'leading digit' => '1line', 'single char' => 'a', 'dash' => 'li-ne']);

it('refuses delete when records exist', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('busy')]);
    app(RecordWriter::class)->create($type, ['label' => 'Line A'], null);

    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $type->id))
        ->assertStatus(400)
        ->assertJson(['message' => trans('masterdata::app.entity-types.delete-has-records')]);

    expect(EntityType::query()->whereKey($type->id)->exists())->toBeTrue();
});

it('refuses delete with a 422 when a master data reference attribute points at the entity type', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('linked')]);
    $attribute = Attribute::factory()->create(['type' => 'master_data_reference']);
    AttributeMasterDataReference::query()->create(['attribute_id' => $attribute->id, 'entity_type_id' => $type->id, 'multiple' => false]);

    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $type->id))
        ->assertUnprocessable()
        ->assertJson(['message' => trans('masterdata::app.entity-types.delete-referenced')]);

    expect(EntityType::query()->whereKey($type->id)->exists())->toBeTrue();
});

it('skips an entity type used by a reference attribute in a mass delete', function () {
    $this->loginAsAdmin();

    $linked = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('linked')]);
    $free = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('free')]);
    $attribute = Attribute::factory()->create(['type' => 'master_data_reference']);
    AttributeMasterDataReference::query()->create(['attribute_id' => $attribute->id, 'entity_type_id' => $linked->id, 'multiple' => true]);

    $this->postJson(route('admin.masterdata.entity_types.mass_delete'), ['indices' => [$linked->id, $free->id]])
        ->assertOk()
        ->assertJson(['skipped' => [$linked->code]]);

    expect(EntityType::query()->whereKey($linked->id)->exists())->toBeTrue()
        ->and(EntityType::query()->whereKey($free->id)->exists())->toBeFalse();
});

it('refuses delete with a 422 when a reference field of another entity type points at it', function () {
    $this->loginAsAdmin();

    $target = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('target')]);
    $owner = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('owner')]);
    app(FieldService::class)->create($owner, ['code' => 'site', 'type' => 'reference', 'reference_entity_type_id' => $target->id, 'en_US' => ['label' => 'Site']]);

    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $target->id))
        ->assertUnprocessable()
        ->assertJson(['message' => trans('masterdata::app.entity-types.delete-has-field')]);

    expect(EntityType::query()->whereKey($target->id)->exists())->toBeTrue();
});

it('refuses delete with a 422 when the entity type has incoming match rows', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('inbox')]);
    $system = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('erp'), 'name' => 'ERP', 'type' => 'erp']);
    app(MatchCandidateRepository::class)->create(['source_system_id' => $system->id, 'entity_type_id' => $type->id, 'external_id' => 'X1', 'status' => 'pending']);

    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $type->id))
        ->assertUnprocessable()
        ->assertJson(['message' => trans('masterdata::app.entity-types.delete-has-rows')]);

    expect(EntityType::query()->whereKey($type->id)->exists())->toBeTrue();
});

it('deletes an entity type whose reference field points at itself', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('self')]);
    app(FieldService::class)->create($type, ['code' => 'twin', 'type' => 'reference', 'reference_entity_type_id' => $type->id, 'en_US' => ['label' => 'Twin']]);

    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $type->id))->assertOk();

    expect(EntityType::query()->whereKey($type->id)->exists())->toBeFalse();
});

it('skips entity types with a referencing field or match rows in a mass delete', function () {
    $this->loginAsAdmin();

    $target = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('target')]);
    $inbox = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('inbox')]);
    $owner = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('owner')]);
    $system = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('erp'), 'name' => 'ERP', 'type' => 'erp']);
    app(FieldService::class)->create($owner, ['code' => 'site', 'type' => 'reference', 'reference_entity_type_id' => $target->id, 'en_US' => ['label' => 'Site']]);
    app(MatchCandidateRepository::class)->create(['source_system_id' => $system->id, 'entity_type_id' => $inbox->id, 'external_id' => 'X1', 'status' => 'rejected']);

    $this->postJson(route('admin.masterdata.entity_types.mass_delete'), ['indices' => [$target->id, $inbox->id]])
        ->assertStatus(400);

    expect(EntityType::query()->whereKey([$target->id, $inbox->id])->count())->toBe(2);
});

it('deletes an entity type', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('temp')]);

    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $type->id))
        ->assertOk()
        ->assertJsonStructure(['message']);

    expect(EntityType::query()->whereKey($type->id)->exists())->toBeFalse();
});

it('generates sequential codes', function () {
    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('line')]);
    $repository = app(EntityTypeRepository::class);

    expect($repository->nextCode($type))->toBe(strtoupper($type->code).'-000001')
        ->and($repository->nextCode($type))->toBe(strtoupper($type->code).'-000002');
});

it('honours a custom code pattern', function () {
    $repository = app(EntityTypeRepository::class);
    $type = $repository->create(['code' => $this->uniqueCode('asset'), 'code_pattern' => 'A{seq:3}-{TYPE}']);

    expect($repository->nextCode($type))->toBe('A001-'.strtoupper($type->code));
});

it('lists entity types through the datagrid', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('gridtype')]);

    $this->getJson(route('admin.masterdata.entity_types.index'), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()
        ->assertJsonFragment(['id' => $type->id]);

    $this->get(route('admin.masterdata.entity_types.index'))->assertOk();
});

it('renders the edit page', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => 'editable']);

    $this->get(route('admin.masterdata.entity_types.edit', $type->id))->assertOk();
});

it('forbids users without masterdata.entity_types acl', function () {
    $this->loginWithPermissions('custom', ['dashboard']);

    $this->get(route('admin.masterdata.entity_types.index'))->assertForbidden();

    $this->postJson(route('admin.masterdata.entity_types.store'), ['code' => 'blocked', 'name' => 'Blocked'])
        ->assertForbidden();
});

it('renders the create page', function () {
    $this->loginAsAdmin();

    $this->get(route('admin.masterdata.entity_types.create'))->assertOk();
});

it('keeps stored values when a partial update omits flags and parents', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $parent = $repository->create(['code' => 'parenttype']);
    $type = $repository->create([
        'code'                    => 'childtype',
        'is_hierarchical'         => true,
        'approval_required'       => true,
        'allowed_parent_type_ids' => [$parent->id],
    ]);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['status' => 'active'])
        ->assertOk();

    $type->refresh();

    expect($type->is_hierarchical)->toBeTrue()
        ->and($type->approval_required)->toBeTrue()
        ->and($type->allowed_parent_type_ids)->toBe([$parent->id])
        ->and($type->status)->toBe(EntityTypeStatus::Active);
});

it('wraps the allowed parent types and required source systems fields in the clear-all control', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => 'clearable']);

    $html = $this->get(route('admin.masterdata.entity_types.edit', $type->id))->assertOk()->getContent();

    expect(substr_count($html, '<v-mdm-clearable label="'.trans('masterdata::app.components.clear-all').'">'))->toBe(2)
        ->and($html)->toContain('id="v-mdm-clearable-template"');
});

it('removes every allowed parent type when the selection is submitted empty', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $parent = $repository->create(['code' => 'clearparent']);
    $type = $repository->create([
        'code'                    => 'clearchild',
        'is_hierarchical'         => true,
        'allowed_parent_type_ids' => [$parent->id],
    ]);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['allowed_parent_type_ids' => ''])
        ->assertOk();

    expect((array) $type->refresh()->allowed_parent_type_ids)->toBeEmpty();
});

it('rejects a code change on update', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => 'fixedcode']);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['code' => 'changed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('code');

    expect($type->refresh()->code)->toBe('fixedcode');
});

it('forbids edit, update, create and destroy without acl', function () {
    $type = app(EntityTypeRepository::class)->create(['code' => 'guarded']);

    $this->loginWithPermissions('custom', ['dashboard']);

    $this->get(route('admin.masterdata.entity_types.create'))->assertForbidden();
    $this->get(route('admin.masterdata.entity_types.edit', $type->id))->assertForbidden();
    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['status' => 'active'])->assertForbidden();
    $this->deleteJson(route('admin.masterdata.entity_types.destroy', $type->id))->assertForbidden();

    expect(EntityType::query()->whereKey($type->id)->exists())->toBeTrue();
});

it('accepts an active field of the type as its label field', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('employee')]);
    app(FieldService::class)->create($type, ['code' => 'full_name', 'type' => 'text']);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['label_field_code' => 'full_name'])
        ->assertOk();

    expect($type->refresh()->label_field_code)->toBe('full_name');
});

it('rejects a label field the type does not have as an active field', function (string $code) {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('employee')]);
    app(FieldService::class)->create($type, ['code' => 'full_name', 'type' => 'text']);
    app(FieldService::class)->create($type, ['code' => 'old_name', 'type' => 'text', 'is_archived' => true]);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['label_field_code' => $code])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('label_field_code');

    expect($type->refresh()->label_field_code)->toBeNull();
})->with(['unknown' => 'emp', 'archived' => 'old_name']);

it('rejects a label field when creating a type, which has no fields yet', function () {
    $this->loginAsAdmin();

    $this->postJson(route('admin.masterdata.entity_types.store'), [
        'code'             => $this->uniqueCode('employee'),
        'name'             => 'Employee',
        'label_field_code' => 'name',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('label_field_code');
});

it('names the allowed parent type options, falling back to the code of an unnamed type', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $named = $repository->create(['code' => $this->uniqueCode('plant'), 'en_US' => ['name' => 'Plant']]);
    $unnamed = $repository->create(['code' => $this->uniqueCode('site')]);
    $type = $repository->create(['code' => $this->uniqueCode('line')]);

    $prefix = [$named->code, $unnamed->code, $type->code];

    $labels = collect($prefix)->flatMap(fn (string $code): array => $this->getJson(route('admin.masterdata.option_lists.form_options', ['for' => 'parents', 'except' => $type->id, 'query' => $code]))->assertOk()->json('options'))
        ->pluck('label', 'id');

    expect($labels[$named->id])->toBe('Plant')
        ->and($labels[$unnamed->id])->toBe($unnamed->code)
        ->and($labels)->not->toHaveKey($type->id);
});

it('shows a saved parent type on the form without loading the others', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $other = $repository->create(['code' => $this->uniqueCode('first'), 'sort_order' => 0]);
    $parent = $repository->create(['code' => $this->uniqueCode('last'), 'sort_order' => 9999]);
    $type = $repository->create(['code' => $this->uniqueCode('line'), 'allowed_parent_type_ids' => [$parent->id]]);

    $this->get(route('admin.masterdata.entity_types.edit', $type->id))
        ->assertOk()
        ->assertSee($parent->code)
        ->assertDontSee($other->code);
});

it('finds a target type option by its name or its code', function (string $by) {
    $this->loginAsAdmin();

    $code = $this->uniqueCode('boiler');
    $name = 'Boiler '.$code.' house';
    $type = app(EntityTypeRepository::class)->create(['code' => $code, 'en_US' => ['name' => $name]]);

    $this->getJson(route('admin.masterdata.entity_types.options', ['query' => $by === 'name' ? $code.' house' : $code]))
        ->assertOk()
        ->assertJsonPath('options', [['id' => $type->id, 'label' => $name]]);
})->with(['name', 'code']);

it('restores a saved target type option by id, labelling an unnamed type with its code', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('site'), 'sort_order' => 9999]);

    $this->getJson(route('admin.masterdata.entity_types.options', ['identifiers' => ['columnName' => 'id', 'values' => [$type->id]]]))
        ->assertOk()
        ->assertJsonPath('options', [['id' => $type->id, 'label' => $type->code]]);
});

it('pages the target type options', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $prefix = $this->uniqueCode('paged');

    foreach (range(1, 21) as $number) {
        $repository->create(['code' => $prefix.'_'.$number]);
    }

    $this->getJson(route('admin.masterdata.entity_types.options', ['query' => $prefix]))
        ->assertOk()
        ->assertJsonCount(20, 'options')
        ->assertJsonPath('lastPage', 2);
});

it('refuses target type options without the entity types permission', function () {
    $this->loginWithPermissions('custom', ['dashboard', 'masterdata']);

    $this->getJson(route('admin.masterdata.entity_types.options'))->assertForbidden();
});

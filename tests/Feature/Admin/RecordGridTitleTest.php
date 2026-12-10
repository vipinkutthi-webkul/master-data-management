<?php

use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;

it('switches entity type from the record grid title', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $department = $repository->create(['code' => $this->uniqueCode('dept'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'name' => 'Department']);
    $plant = $repository->create(['code' => $this->uniqueCode('plant'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'name' => 'Plant']);
    $draft = $repository->create(['code' => $this->uniqueCode('draftie')]);

    $this->get(route('admin.masterdata.records.index', $department->code))
        ->assertOk()
        ->assertSee('aria-label="'.trans('masterdata::app.records.index.switch-type').'"', false)
        ->assertSee(route('admin.masterdata.records.type_options'), false)
        ->assertDontSee(route('admin.masterdata.records.index', $plant->code), false)
        ->assertDontSee(route('admin.masterdata.records.index', $draft->code), false)
        ->assertDontSee('class="secondary-button"', false);
});

it('searches the active entity types the title picker offers', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $prefix = $this->uniqueCode('pick');
    $plant = $repository->create(['code' => $prefix.'_plant', 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'name' => 'Plant']);
    $repository->create(['code' => $prefix.'_draft', 'code_strategy' => 'source_id']);

    $this->getJson(route('admin.masterdata.records.type_options', ['query' => $prefix]))
        ->assertOk()
        ->assertExactJson([
            'options'  => [['id' => $plant->code, 'label' => 'Plant', 'url' => route('admin.masterdata.records.index', $plant->code)]],
            'page'     => 1,
            'lastPage' => 1,
        ]);
});

it('hands the title picker one page of entity types at a time', function () {
    $this->loginAsAdmin();

    $repository = app(EntityTypeRepository::class);
    $prefix = $this->uniqueCode('page');

    foreach (range(1, 21) as $number) {
        $repository->create(['code' => $prefix.'_'.$number, 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]);
    }

    $first = $this->getJson(route('admin.masterdata.records.type_options', ['query' => $prefix]))->assertOk();
    $second = $this->getJson(route('admin.masterdata.records.type_options', ['query' => $prefix, 'page' => 2]))->assertOk();

    expect($first->json('options'))->toHaveCount(20)
        ->and($first->json('lastPage'))->toBe(2)
        ->and($second->json('options'))->toHaveCount(1)
        ->and($second->json('lastPage'))->toBe(2);
});

it('refuses the entity type options without the records permission', function () {
    $this->loginWithPermissions('custom', ['dashboard']);

    $this->getJson(route('admin.masterdata.records.type_options'))->assertForbidden();
});

it('escapes the entity type name in the page title', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('dept'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'name' => '<b>R&D</b>']);

    $this->get(route('admin.masterdata.records.index', $type->code))
        ->assertOk()
        ->assertDontSee('<b>R&D</b>', false)
        ->assertSee('&lt;b&gt;R&amp;D&lt;/b&gt;', false);
});

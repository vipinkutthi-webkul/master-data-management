<?php

use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Services\FieldService;

beforeEach(function () {
    $this->type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('scoped'), 'code_strategy' => 'source_id']);

    $this->fields = collect(range(1, 21))->map(fn (int $number) => app(FieldService::class)->create($this->type, ['code' => sprintf('part_%02d', $number), 'type' => 'text']));
});

it('hands the alias field picker one page of fields at a time', function () {
    $this->loginAsAdmin();

    $first = $this->getJson(route('admin.masterdata.aliases.field_options', ['query' => $this->type->code]))->assertOk();
    $second = $this->getJson(route('admin.masterdata.aliases.field_options', ['query' => $this->type->code, 'page' => 2]))->assertOk();

    expect($first->json('options'))->toHaveCount(20)
        ->and($first->json('lastPage'))->toBe(2)
        ->and($second->json('options'))->toHaveCount(1);
});

it('searches fields by their type and field code', function () {
    $this->loginAsAdmin();

    $this->getJson(route('admin.masterdata.aliases.field_options', ['query' => $this->type->code.'.part_07']))
        ->assertOk()
        ->assertJsonPath('options', [['id' => $this->fields[6]->id, 'label' => $this->type->code.'.part_07']]);
});

it('restores the saved field of an alias', function () {
    $this->loginAsAdmin();

    $this->getJson(route('admin.masterdata.aliases.field_options', ['identifiers' => ['values' => $this->fields[20]->id]]))
        ->assertOk()
        ->assertJsonPath('options', [['id' => $this->fields[20]->id, 'label' => $this->type->code.'.part_21']]);
});

it('refuses the field options without the code list edit permission', function () {
    $this->loginWithPermissions('custom', ['dashboard']);

    $this->getJson(route('admin.masterdata.aliases.field_options'))->assertForbidden();
});

it('does not print the fields into the alias page', function () {
    $this->loginAsAdmin();

    $this->get(route('admin.masterdata.aliases.index'))
        ->assertOk()
        ->assertDontSee($this->type->code.'.part_07', false)
        ->assertSee(route('admin.masterdata.aliases.field_options'), false);
});

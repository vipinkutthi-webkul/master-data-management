<?php

use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Enums\GrantPrincipal;
use Webkul\MasterDataManagement\Models\AccessGrant;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Services\RecordWriter;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

beforeEach(function () {
    $this->prefix = $this->uniqueCode('opt');
    $repository = app(EntityTypeRepository::class);

    $this->types = collect(range(1, 21))->map(fn (int $number) => $repository->create(['code' => sprintf('%s_%02d', $this->prefix, $number), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value]));
    $this->draft = $repository->create(['code' => $this->prefix.'_draft', 'code_strategy' => 'source_id']);
});

it('pages the entity types of a dropdown and keys them as its screen submits them', function (string $for, string $key) {
    $this->loginAsAdmin();

    $first = $this->getJson(route('admin.masterdata.option_lists.entity_types', ['for' => $for, 'query' => $this->prefix]))->assertOk();
    $second = $this->getJson(route('admin.masterdata.option_lists.entity_types', ['for' => $for, 'query' => $this->prefix, 'page' => 2]))->assertOk();

    expect($first->json('options'))->toHaveCount(20)
        ->and($first->json('options.0.id'))->toBe($this->types[0]->{$key})
        ->and($first->json('lastPage'))->toBe(2)
        ->and($second->json('options'))->toHaveCount(1);
})->with([
    ['crosswalk', 'id'],
    ['matching', 'id'],
    ['catalog', 'id'],
    ['webhooks', 'code'],
]);

it('leads the data access dropdown with every scoped type', function () {
    $this->loginAsAdmin();

    $this->getJson(route('admin.masterdata.option_lists.entity_types', ['for' => 'access']))
        ->assertOk()
        ->assertJsonPath('options.0', ['id' => '', 'label' => trans('masterdata::app.access.form.any-entity-type')]);
});

it('refuses a dropdown whose screen the admin may not use', function (string $for) {
    $this->loginWithPermissions('custom', ['dashboard']);

    $this->getJson(route('admin.masterdata.option_lists.entity_types', ['for' => $for]))->assertForbidden();
})->with(['crosswalk', 'matching', 'access', 'webhooks', 'catalog']);

it('pages the source systems the webhook filter ignores by code', function () {
    $this->loginAsAdmin();

    $system = app(SourceSystemRepository::class)->create(['code' => $this->prefix, 'name' => 'Picked', 'type' => 'erp']);

    $this->getJson(route('admin.masterdata.option_lists.source_codes', ['query' => $this->prefix]))
        ->assertOk()
        ->assertJsonPath('options.0.code', $system->code);
});

it('does not print the entity types into the dropdown screens', function (string $route) {
    $this->loginAsAdmin();

    $this->get(route($route))
        ->assertOk()
        ->assertDontSee($this->types[20]->code, false);
})->with(['admin.masterdata.crosswalk.index', 'admin.masterdata.matching.index', 'admin.masterdata.access.create']);

it('pages the admins an owner or a grant can name', function (string $for) {
    $this->loginAsAdmin();

    Admin::factory()->count(21)->create(['name' => $this->prefix]);

    $first = $this->getJson(route('admin.masterdata.option_lists.form_options', ['for' => $for, 'query' => $this->prefix]))->assertOk();
    $second = $this->getJson(route('admin.masterdata.option_lists.form_options', ['for' => $for, 'query' => $this->prefix, 'page' => 2]))->assertOk();

    expect($first->json('lastPage'))->toBe(2)
        ->and($second->json('options'))->toHaveCount(1);
})->with(['owner', 'access-user']);

it('offers only custom roles to a grant', function () {
    $this->loginAsAdmin();

    $custom = Role::factory()->create(['name' => $this->prefix.' custom', 'permission_type' => 'custom']);
    Role::factory()->create(['name' => $this->prefix.' full', 'permission_type' => 'all']);

    $this->getJson(route('admin.masterdata.option_lists.form_options', ['for' => 'access-role', 'query' => $this->prefix]))
        ->assertOk()
        ->assertJsonPath('options', [['id' => $custom->id, 'label' => $custom->name]]);
});

it('refuses a form dropdown whose screen the admin may not use', function (string $for) {
    $this->loginWithPermissions('custom', ['dashboard']);

    $this->getJson(route('admin.masterdata.option_lists.form_options', ['for' => $for]))->assertForbidden();
})->with(['owner', 'parents', 'access-user', 'access-role']);

it('shows the saved principal and entity type when a grant is edited', function (GrantPrincipal $principal) {
    $this->loginAsAdmin();

    $named = $principal === GrantPrincipal::User
        ? Admin::factory()->create(['name' => $this->prefix.' principal'])
        : Role::factory()->create(['name' => $this->prefix.' principal', 'permission_type' => 'custom']);
    $record = app(RecordWriter::class)->create($this->types[0], ['code' => 'A-1', 'label' => 'A'], null);
    $grant = AccessGrant::query()->create(['principal_type' => $principal, 'principal_id' => $named->id, 'record_id' => $record->id, 'entity_type_id' => $this->types[0]->id, 'actions' => ['view']]);

    $this->get(route('admin.masterdata.access.edit', $grant->id))
        ->assertOk()
        ->assertSee($this->prefix.' principal')
        ->assertSee($this->types[0]->code);
})->with([GrantPrincipal::User, GrantPrincipal::Role]);

it('authorizes the dropdown it serves, not the one named in the address', function (string $route, string $permission, string $named, string $sent) {
    $this->loginWithPermissions('custom', ['dashboard', $permission]);

    $this->json('GET', route($route, ['for' => $named]), ['for' => $sent])->assertForbidden();
})->with([
    ['admin.masterdata.option_lists.form_options', 'masterdata.entity_types.create', 'parents', 'access-user'],
    ['admin.masterdata.option_lists.entity_types', 'catalog.attributes.create', 'catalog', 'access'],
]);

it('refuses a dropdown named by something other than text', function () {
    $this->loginAsAdmin();

    $this->getJson(route('admin.masterdata.option_lists.form_options', ['for' => ['owner']]))->assertForbidden();
});

it('leaves an empty picker without a value, so its required rule still applies', function (string $route) {
    $this->loginAsAdmin();

    $this->get(route($route))
        ->assertOk()
        ->assertDontSee('value="null"', false);
})->with(['admin.masterdata.crosswalk.index', 'admin.masterdata.access.create']);

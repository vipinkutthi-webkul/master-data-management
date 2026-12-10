<?php

use Webkul\AdminApi\Tests\Traits\ApiHelperTrait;
use Webkul\MasterDataManagement\Enums\GrantPrincipal;
use Webkul\MasterDataManagement\Models\Hierarchy;
use Webkul\MasterDataManagement\Models\HierarchyNode;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Repositories\AccessGrantRepository;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\HierarchyRepository;
use Webkul\MasterDataManagement\Repositories\RoleEntityPermissionRepository;
use Webkul\MasterDataManagement\Security\AccessGrantResolver;
use Webkul\MasterDataManagement\Security\EntityTypePermissions;
use Webkul\MasterDataManagement\Services\HierarchyPresenter;
use Webkul\MasterDataManagement\Services\HierarchyService;
use Webkul\MasterDataManagement\Services\RecordWriter;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(ApiHelperTrait::class);

beforeEach(function () {
    $this->type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('site'), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true]);
    $this->writer = app(RecordWriter::class);
    $this->hierarchies = app(HierarchyRepository::class);
    $this->storeUrl = route('admin.masterdata.hierarchies.store', $this->type->id);

    $this->alternate = fn (string $code = 'sales'): Hierarchy => $this->hierarchies->create(['entity_type_id' => $this->type->id, 'code' => $code, 'en_US' => ['label' => ucfirst($code)]])->fresh();
});

it('shows the hierarchies tab with the primary hierarchy in its grid', function () {
    $this->loginAsAdmin();

    $this->get(route('admin.masterdata.entity_types.edit', ['id' => $this->type->id, 'hierarchies' => 1]))
        ->assertOk()
        ->assertSee(trans('masterdata::app.hierarchies.title'))
        ->assertSee('v-masterdata-hierarchies', false);

    $this->ajaxGrid(route('admin.masterdata.hierarchies.index', $this->type->id))
        ->assertOk()
        ->assertJsonPath('records.0.code', Hierarchy::PRIMARY_CODE);
});

it('creates, updates and deletes an alternate hierarchy', function () {
    $this->loginAsAdmin();

    $this->postJson($this->storeUrl, ['code' => 'sales', 'label' => ['en_US' => 'Sales Territories']])
        ->assertOk()
        ->assertJsonStructure(['redirect_url', 'message']);

    $hierarchy = Hierarchy::query()->where('entity_type_id', $this->type->id)->where('code', 'sales')->sole();

    expect($hierarchy->is_primary)->toBeFalse()
        ->and($hierarchy->translate('en_US')->label)->toBe('Sales Territories');

    $this->putJson(route('admin.masterdata.hierarchies.update', [$this->type->id, $hierarchy->id]), ['label' => ['en_US' => 'Sales']])->assertOk();

    expect($hierarchy->fresh()->translate('en_US')->label)->toBe('Sales');

    $this->deleteJson(route('admin.masterdata.hierarchies.destroy', [$this->type->id, $hierarchy->id]))->assertOk();

    expect(Hierarchy::query()->whereKey($hierarchy->id)->exists())->toBeFalse();
});

it('rejects invalid hierarchies and keeps the primary one', function () {
    $this->loginAsAdmin();

    ($this->alternate)('sales');

    $this->postJson($this->storeUrl, ['code' => 'sales', 'label' => ['en_US' => 'Again']])->assertJsonValidationErrors('code');
    $this->postJson($this->storeUrl, ['code' => Hierarchy::PRIMARY_CODE, 'label' => ['en_US' => 'Main']])->assertJsonValidationErrors('code');
    $this->postJson($this->storeUrl, ['code' => 'Bad Code', 'label' => ['en_US' => 'Bad']])->assertJsonValidationErrors('code');
    $this->postJson($this->storeUrl, ['code' => 'nolabel'])->assertJsonValidationErrors('label');

    $primary = app(HierarchyService::class)->ensurePrimary($this->type);

    $this->deleteJson(route('admin.masterdata.hierarchies.destroy', [$this->type->id, $primary->id]))->assertUnprocessable();

    expect(Hierarchy::query()->whereKey($primary->id)->exists())->toBeTrue();
});

it('denies the hierarchy routes without the entity type edit permission', function () {
    $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.entity_types']);

    $this->postJson($this->storeUrl, ['code' => 'sales', 'label' => ['en_US' => 'Sales']])->assertForbidden();

    $this->getJson(route('admin.masterdata.hierarchies.index', $this->type->id))->assertForbidden();

    expect(Hierarchy::query()->where('entity_type_id', $this->type->id)->where('code', 'sales')->exists())->toBeFalse();
});

it('places and removes a record in an alternate hierarchy from the record page', function () {
    $this->loginAsAdmin();

    $hierarchy = ($this->alternate)();
    $north = $this->writer->create($this->type, ['code' => 'NORTH'], null);
    $site = $this->writer->create($this->type, ['code' => 'SITE-1'], null);

    $this->get(route('admin.masterdata.records.edit', $site->uuid))
        ->assertOk()
        ->assertSee(trans('masterdata::app.hierarchies.record.title'))
        ->assertSee(route('admin.masterdata.records.hierarchies.update', [$site->uuid, $hierarchy->id]), false);

    $this->getJson(route('admin.masterdata.records.hierarchies.options', [$site->uuid, $hierarchy->id]))
        ->assertOk()
        ->assertJsonFragment(['id' => $north->uuid])
        ->assertJsonMissing(['id' => $site->uuid]);

    $this->putJson(route('admin.masterdata.records.hierarchies.update', [$site->uuid, $hierarchy->id]), ['parent' => $north->uuid])
        ->assertOk()
        ->assertJsonStructure(['redirect_url', 'message']);

    expect(HierarchyNode::query()->where('hierarchy_id', $hierarchy->id)->where('record_id', $site->id)->value('parent_id'))->toBe($north->id);

    $this->putJson(route('admin.masterdata.records.hierarchies.update', [$north->uuid, $hierarchy->id]), ['parent' => $site->uuid])
        ->assertJsonValidationErrors('parent');

    $this->deleteJson(route('admin.masterdata.records.hierarchies.destroy', [$site->uuid, $hierarchy->id]))->assertOk();

    expect(HierarchyNode::query()->where('hierarchy_id', $hierarchy->id)->where('record_id', $site->id)->exists())->toBeFalse();
});

it('denies placing records without the record edit permission', function () {
    $hierarchy = ($this->alternate)();
    $site = $this->writer->create($this->type, ['code' => 'SITE-1'], null);

    $this->loginWithPermissions('custom', ['dashboard', 'masterdata', 'masterdata.records', 'masterdata.records.view']);

    $this->putJson(route('admin.masterdata.records.hierarchies.update', [$site->uuid, $hierarchy->id]), ['parent' => null])->assertForbidden();

    expect(HierarchyNode::query()->where('hierarchy_id', $hierarchy->id)->exists())->toBeFalse();
});

it('shows the tree of a hierarchy one level at a time', function () {
    $this->loginAsAdmin();

    $root = $this->writer->create($this->type, ['code' => 'ROOT'], null);
    $child = $this->writer->create($this->type, ['code' => 'CHILD', 'parent' => $root->uuid], null);

    $hierarchy = ($this->alternate)();
    app(HierarchyService::class)->place($hierarchy, $root, $child);

    $primary = $this->hierarchies->primaryFor($this->type->id);

    $this->get(route('admin.masterdata.records.tree', ['entity_type' => $this->type->code, 'hierarchy' => $hierarchy->id]))
        ->assertOk()
        ->assertSee('v-masterdata-tree-level', false);

    $nodesUrl = route('admin.masterdata.records.tree.nodes', $this->type->code);

    $this->getJson($nodesUrl.'?hierarchy='.$primary->id)
        ->assertOk()
        ->assertJsonPath('nodes.0.code', 'ROOT')
        ->assertJsonPath('nodes.0.children', 1)
        ->assertJsonPath('nodes.0.status_key', 'active')
        ->assertJsonCount(1, 'nodes');

    $this->getJson($nodesUrl.'?hierarchy='.$primary->id.'&parent='.$root->uuid)
        ->assertOk()
        ->assertJsonPath('nodes.0.code', 'CHILD');

    $this->getJson($nodesUrl.'?hierarchy='.$hierarchy->id)
        ->assertOk()
        ->assertJsonPath('nodes.0.code', 'CHILD')
        ->assertJsonPath('nodes.0.children', 1);
});

it('keeps the tree within the subtrees granted to a scoped admin', function () {
    $scoped = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('plant'), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true, 'is_scoped' => true]);

    $plantA = $this->writer->create($scoped, ['code' => 'PLANT-A'], null);
    $this->writer->create($scoped, ['code' => 'PLANT-B'], null);
    $this->writer->create($scoped, ['code' => 'UNIT-A1', 'parent' => $plantA->uuid], null);

    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['masterdata', 'masterdata.records', 'masterdata.records.view', 'masterdata.records.edit']]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($scoped->id, [$role->id => ['view', 'edit']]);
    app(EntityTypePermissions::class)->flush();

    $admin = Admin::factory()->create(['role_id' => $role->id]);

    app(AccessGrantRepository::class)->create([
        'principal_type' => GrantPrincipal::User,
        'principal_id'   => $admin->id,
        'entity_type_id' => null,
        'record_id'      => $plantA->id,
        'actions'        => ['view', 'edit'],
    ]);
    app(AccessGrantResolver::class)->flush();

    $primary = app(HierarchyService::class)->ensurePrimary($scoped);

    $this->loginAsAdmin($admin);

    $codes = collect($this->getJson(route('admin.masterdata.records.tree.nodes', $scoped->code).'?hierarchy='.$primary->id)->assertOk()->json('nodes'))->pluck('code')->all();

    expect($codes)->toBe(['PLANT-A']);
});

it('shows the ancestors of other entity types above the records of the type in its primary tree', function () {
    $this->loginAsAdmin();

    $make = fn (string $prefix, array $parents = []) => app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode($prefix), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true, 'allowed_parent_type_ids' => $parents]);

    $platformType = $make('platform');
    $lineType = $make('line', [$platformType->id]);
    $machineType = $make('machine', [$lineType->id]);

    $platform = $this->writer->create($platformType, ['code' => 'PLAT'], null);
    $lineA = $this->writer->create($lineType, ['code' => 'LINE-A', 'parent' => $platform->uuid], null);
    $lineB = $this->writer->create($lineType, ['code' => 'LINE-B', 'parent' => $platform->uuid], null);
    $this->writer->create($machineType, ['code' => 'M-1', 'parent' => $lineA->uuid], null);
    $this->writer->create($machineType, ['code' => 'M-2', 'parent' => $lineA->uuid], null);
    $this->writer->create($machineType, ['code' => 'M-3', 'parent' => $lineB->uuid], null);
    $this->writer->create($machineType, ['code' => 'M-LOOSE'], null);

    $primary = $this->hierarchies->primaryFor($machineType->id);
    $nodesUrl = route('admin.masterdata.records.tree.nodes', $machineType->code);

    $roots = $this->getJson($nodesUrl.'?hierarchy='.$primary->id)->assertOk()->json('nodes');

    expect(collect($roots)->pluck('code')->all())->toBe(['PLAT', 'M-LOOSE'])
        ->and($roots[0]['context'])->toBeTrue()
        ->and($roots[0]['children'])->toBe(2)
        ->and($roots[1]['context'])->toBeFalse();

    $lines = $this->getJson($nodesUrl.'?hierarchy='.$primary->id.'&parent='.$platform->uuid)->assertOk()->json('nodes');

    expect(collect($lines)->pluck('code')->all())->toBe(['LINE-A', 'LINE-B'])
        ->and(collect($lines)->pluck('children')->all())->toBe([2, 1]);

    $machines = $this->getJson($nodesUrl.'?hierarchy='.$primary->id.'&parent='.$lineA->uuid)->assertOk()->json('nodes');

    expect(collect($machines)->pluck('code')->all())->toBe(['M-1', 'M-2'])
        ->and(collect($machines)->pluck('context')->unique()->all())->toBe([false]);
});

it('skips ancestors the admin may not see and keeps the visible ones as context rows', function () {
    $make = fn (string $prefix, array $parents = []) => app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode($prefix), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true, 'allowed_parent_type_ids' => $parents]);

    $platformType = $make('platform');
    $lineType = $make('line', [$platformType->id]);
    $machineType = $make('machine', [$lineType->id]);

    $platform = $this->writer->create($platformType, ['code' => 'PLAT'], null);
    $line = $this->writer->create($lineType, ['code' => 'LINE-A', 'parent' => $platform->uuid], null);
    $this->writer->create($machineType, ['code' => 'M-1', 'parent' => $line->uuid], null);

    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['masterdata', 'masterdata.records', 'masterdata.records.view']]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($lineType->id, [$role->id => ['view']]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($machineType->id, [$role->id => ['view']]);
    app(EntityTypePermissions::class)->flush();

    $primary = $this->hierarchies->primaryFor($machineType->id);
    $nodesUrl = route('admin.masterdata.records.tree.nodes', $machineType->code);

    $this->loginAsAdmin(Admin::factory()->create(['role_id' => $role->id]));

    $roots = $this->getJson($nodesUrl.'?hierarchy='.$primary->id)->assertOk()->json('nodes');

    expect(collect($roots)->pluck('code')->all())->toBe(['LINE-A'])
        ->and($roots[0]['context'])->toBeTrue();

    $children = $this->getJson($nodesUrl.'?hierarchy='.$primary->id.'&parent='.$line->uuid)->assertOk()->json('nodes');

    expect(collect($children)->pluck('code')->all())->toBe(['M-1']);
});

it('lists a record at the top when none of its ancestors is visible to the admin', function () {
    $platformType = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('platform'), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true]);
    $machineType = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('machine'), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true, 'allowed_parent_type_ids' => [$platformType->id]]);

    $platform = $this->writer->create($platformType, ['code' => 'PLAT'], null);
    $this->writer->create($machineType, ['code' => 'M-1', 'parent' => $platform->uuid], null);

    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['masterdata', 'masterdata.records', 'masterdata.records.view']]);
    app(RoleEntityPermissionRepository::class)->syncForEntityType($machineType->id, [$role->id => ['view']]);
    app(EntityTypePermissions::class)->flush();

    $primary = $this->hierarchies->primaryFor($machineType->id);

    $this->loginAsAdmin(Admin::factory()->create(['role_id' => $role->id]));

    $roots = $this->getJson(route('admin.masterdata.records.tree.nodes', $machineType->code).'?hierarchy='.$primary->id)->assertOk()->json('nodes');

    expect(collect($roots)->pluck('code')->all())->toBe(['M-1'])
        ->and($roots[0]['context'])->toBeFalse();
});

it('keeps an alternate hierarchy to the records of the type with no context rows', function () {
    $this->loginAsAdmin();

    $parentType = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('platform'), 'status' => 'active', 'code_strategy' => 'source_id', 'is_hierarchical' => true]);
    $this->type->forceFill(['allowed_parent_type_ids' => [$parentType->id]])->save();

    $platform = $this->writer->create($parentType, ['code' => 'PLAT'], null);
    $one = $this->writer->create($this->type, ['code' => 'ONE', 'parent' => $platform->uuid], null);
    $two = $this->writer->create($this->type, ['code' => 'TWO'], null);

    $alternate = ($this->alternate)();
    app(HierarchyService::class)->place($alternate, $one, null);
    app(HierarchyService::class)->place($alternate, $two, $one);

    $nodesUrl = route('admin.masterdata.records.tree.nodes', $this->type->code);

    $roots = $this->getJson($nodesUrl.'?hierarchy='.$alternate->id)->assertOk()->json('nodes');

    expect(collect($roots)->pluck('code')->all())->toBe(['ONE'])
        ->and($roots[0]['context'])->toBeFalse()
        ->and($roots[0]['children'])->toBe(1);

    $primaryRoots = $this->getJson($nodesUrl.'?hierarchy='.$this->hierarchies->primaryFor($this->type->id)->id)->assertOk()->json('nodes');

    expect(collect($primaryRoots)->pluck('code')->all())->toBe(['PLAT', 'TWO']);
});

it('flags a tree level as limited once it holds the limit of top records and not before', function () {
    $this->loginAsAdmin();

    $primary = app(HierarchyService::class)->ensurePrimary($this->type);
    $limit = HierarchyPresenter::TREE_LIMIT;

    $now = now();

    $ids = [];

    for ($number = 1; $number <= $limit; $number++) {
        $ids[] = Record::query()->forceCreate([
            'entity_type_id' => $this->type->id,
            'code'           => sprintf('BULK-%03d', $number),
            'label'          => "Bulk $number",
            'status'         => 'active',
            'values'         => [],
        ])->id;
    }

    HierarchyNode::query()->insert(array_map(fn (int $id): array => [
        'hierarchy_id' => $primary->id,
        'record_id'    => $id,
        'parent_id'    => null,
        'path'         => '/'.$id.'/',
        'depth'        => 0,
        'created_at'   => $now,
        'updated_at'   => $now,
    ], array_slice($ids, 0, $limit - 1)));

    $nodesUrl = route('admin.masterdata.records.tree.nodes', $this->type->code).'?hierarchy='.$primary->id;

    $below = $this->getJson($nodesUrl)->assertOk();

    expect($below->json('nodes'))->toHaveCount($limit - 1)
        ->and($below->json('limited'))->toBeFalse();

    HierarchyNode::query()->insert([[
        'hierarchy_id' => $primary->id,
        'record_id'    => $ids[$limit - 1],
        'parent_id'    => null,
        'path'         => '/'.$ids[$limit - 1].'/',
        'depth'        => 0,
        'created_at'   => $now,
        'updated_at'   => $now,
    ]]);

    $at = $this->getJson($nodesUrl)->assertOk();

    expect($at->json('nodes'))->toHaveCount($limit)
        ->and($at->json('limited'))->toBeTrue();
});

it('pages the parent candidates of an alternate and of the primary hierarchy', function () {
    $this->loginAsAdmin();

    $hierarchy = ($this->alternate)();

    foreach (range(1, 22) as $number) {
        $site = $this->writer->create($this->type, ['code' => sprintf('PAGE-%02d', $number)], null);
    }

    foreach ([
        'admin.masterdata.records.hierarchies.options' => [$site->uuid, $hierarchy->id],
        'admin.masterdata.records.options'             => [$this->type->code, 'record' => $site->uuid],
    ] as $route => $parameters) {
        $this->type->update(['allowed_parent_type_ids' => [$this->type->id]]);

        $first = $this->getJson(route($route, $parameters))->assertOk();
        $second = $this->getJson(route($route, [...$parameters, 'page' => 2]))->assertOk();

        expect($first->json('options'))->toHaveCount(21)
            ->and($first->json('lastPage'))->toBe(2)
            ->and($second->json('options'))->toHaveCount(1)
            ->and($second->json('lastPage'))->toBe(2);
    }
});

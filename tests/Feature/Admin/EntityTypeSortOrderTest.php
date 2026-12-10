<?php

use Illuminate\Support\Facades\Cache;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;

it('lists entity types by sort order, then by code', function () {
    $prefix = $this->uniqueCode('order');
    $repository = app(EntityTypeRepository::class);

    $types = collect([['b', 20], ['a', 20], ['z', 5], ['m', 0]])->map(fn (array $definition): EntityType => $repository->create([
        'code'       => $prefix.'_'.$definition[0],
        'status'     => 'active',
        'sort_order' => $definition[1],
    ]));

    $ids = $types->pluck('id')->all();
    $expected = [$prefix.'_m', $prefix.'_z', $prefix.'_a', $prefix.'_b'];

    $nameOptions = collect($repository->searchOptions(null, [], 1, 1000)['options'])->pluck('label')->filter(fn (string $code): bool => str_starts_with($code, $prefix))->values()->all();

    expect($repository->listActive($ids)->pluck('code')->all())->toBe($expected)
        ->and(collect($repository->options($ids))->pluck('label')->all())->toBe($expected)
        ->and($nameOptions)->toBe($expected);
});

it('sorts the entity type grid by sort order, then by code, by default', function () {
    $this->loginAsAdmin();

    $prefix = $this->uniqueCode('gridorder');
    $repository = app(EntityTypeRepository::class);

    foreach ([['second', 10], ['first', 10], ['last', 30], ['zero', 0]] as [$suffix, $sortOrder]) {
        $repository->create(['code' => $prefix.'_'.$suffix, 'sort_order' => $sortOrder]);
    }

    $records = $this->ajaxGrid(route('admin.masterdata.entity_types.index', ['filters' => ['code' => [$prefix]]]))
        ->assertOk()
        ->json('records');

    expect(array_map(fn (array $row): string => strip_tags($row['code']), $records))
        ->toBe([$prefix.'_zero', $prefix.'_first', $prefix.'_second', $prefix.'_last'])
        ->and(array_column($records, 'sort_order'))->toBe([0, 10, 10, 30]);
});

it('stores the sort order from the entity type form', function () {
    $this->loginAsAdmin();

    $code = $this->uniqueCode('sorted');

    $this->postJson(route('admin.masterdata.entity_types.store'), ['code' => $code, 'name' => 'Sorted', 'sort_order' => 25])
        ->assertOk();

    $type = EntityType::query()->where('code', $code)->firstOrFail();

    expect($type->sort_order)->toBe(25);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['sort_order' => 9999])->assertOk();

    expect($type->refresh()->sort_order)->toBe(9999);

    $this->get(route('admin.masterdata.entity_types.edit', $type->id))
        ->assertOk()
        ->assertSee('name="sort_order"', false)
        ->assertSee(trans('masterdata::app.entity-types.form.sort-order'));
});

it('defaults the sort order to zero', function () {
    $this->loginAsAdmin();

    $code = $this->uniqueCode('unsorted');

    $this->postJson(route('admin.masterdata.entity_types.store'), ['code' => $code, 'name' => 'Unsorted'])->assertOk();

    expect(EntityType::query()->where('code', $code)->firstOrFail()->sort_order)->toBe(0);
});

it('rejects a sort order outside 0 to 9999', function (mixed $sortOrder) {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('badsort')]);

    $this->putJson(route('admin.masterdata.entity_types.update', $type->id), ['sort_order' => $sortOrder])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort_order');
})->with(['negative' => -1, 'too large' => 10000, 'decimal' => 1.5, 'text' => 'first', 'empty' => '']);

it('shows each record card with its description and placement, in sort order', function () {
    $this->loginAsAdmin();

    Cache::flush();

    $prefix = $this->uniqueCode('cards');
    $repository = app(EntityTypeRepository::class);
    $locale = core()->getRequestedLocaleCode();

    $site = $repository->create([
        'code'            => $prefix.'_site',
        'status'          => 'active',
        'sort_order'      => 9001,
        'is_hierarchical' => true,
        $locale           => ['name' => 'Card Site', 'description' => 'A factory or plant at one address.'],
    ]);

    $hidden = $repository->create(['code' => $prefix.'_draft', $locale => ['name' => 'Draft Parent']]);

    $repository->create([
        'code'                    => $prefix.'_line',
        'status'                  => 'active',
        'sort_order'              => 9002,
        'is_hierarchical'         => true,
        'allowed_parent_type_ids' => [$site->id, $hidden->id],
        $locale                   => ['name' => 'Card Line'],
    ]);

    $repository->create([
        'code'       => $prefix.'_platform',
        'status'     => 'active',
        'sort_order' => 9003,
        $locale      => ['name' => 'Card Platform', 'description' => 'A technology group of lines.'],
    ]);

    $this->get(route('admin.masterdata.dashboard.index'))
        ->assertOk()
        ->assertSeeInOrder([
            'Card Site',
            'A factory or plant at one address.',
            trans('masterdata::app.dashboard.top-level'),
            'Card Line',
            trans('masterdata::app.dashboard.inside', ['types' => 'Card Site, Draft Parent']),
            'Card Platform',
            'A technology group of lines.',
            trans('masterdata::app.dashboard.standalone'),
        ]);
});

it('shows three parent types on a record card and keeps the full list as its tooltip', function () {
    $this->loginAsAdmin();

    Cache::flush();

    $prefix = $this->uniqueCode('many');
    $repository = app(EntityTypeRepository::class);
    $locale = core()->getRequestedLocaleCode();

    $parents = collect(['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo'])->map(fn (string $name): EntityType => $repository->create([
        'code'  => $prefix.'_'.strtolower($name),
        $locale => ['name' => 'Many '.$name],
    ]));

    $repository->create([
        'code'                    => $prefix.'_child',
        'status'                  => 'active',
        'is_hierarchical'         => true,
        'allowed_parent_type_ids' => $parents->pluck('id')->all(),
        $locale                   => ['name' => 'Many Child'],
    ]);

    $short = trans('masterdata::app.dashboard.inside-more', ['types' => 'Many Alpha, Many Bravo, Many Charlie', 'count' => 2]);
    $full = trans('masterdata::app.dashboard.inside', ['types' => 'Many Alpha, Many Bravo, Many Charlie, Many Delta, Many Echo']);

    $this->get(route('admin.masterdata.dashboard.index'))
        ->assertOk()
        ->assertSee($short)
        ->assertSee('title="'.e($full).'"', false)
        ->assertDontSee('>'.e($full).'<', false);
});

it('loads record cards in batches of 24', function () {
    $this->loginAsAdmin();

    $prefix = $this->uniqueCode('paged');
    $repository = app(EntityTypeRepository::class);

    foreach (range(1, 25) as $number) {
        $repository->create(['code' => sprintf('%s_%02d', $prefix, $number), 'status' => 'active']);
    }

    $first = $this->getJson(route('admin.masterdata.dashboard.cards', ['search' => $prefix]))
        ->assertOk()
        ->assertJsonPath('has_more', true)
        ->json('html');

    $second = $this->getJson(route('admin.masterdata.dashboard.cards', ['search' => $prefix, 'page' => 2]))
        ->assertOk()
        ->assertJsonPath('has_more', false)
        ->json('html');

    expect(substr_count($first, route('admin.masterdata.records.index', $prefix.'_')))->toBe(24)
        ->and(substr_count($second, route('admin.masterdata.records.index', $prefix.'_')))->toBe(1)
        ->and($second)->toContain($prefix.'_25');

    $page = $this->get(route('admin.masterdata.dashboard.index'))
        ->assertOk()
        ->assertSee(trans('masterdata::app.quality-dashboard.index.search'))
        ->assertSee('repeat(auto-fill, minmax(min(320px, 100%), 1fr))', false);

    expect($page->viewData('entityTypes'))->toHaveCount(24)
        ->and($page->viewData('hasMore'))->toBeTrue();
});

it('searches record cards by name or code', function () {
    $this->loginAsAdmin();

    $prefix = $this->uniqueCode('found');
    $repository = app(EntityTypeRepository::class);
    $locale = core()->getRequestedLocaleCode();

    $repository->create(['code' => $prefix.'_pump', 'status' => 'active', $locale => ['name' => 'Zylophonic '.$prefix]]);
    $repository->create(['code' => $prefix.'_valve', 'status' => 'active']);
    $repository->create(['code' => $prefix.'_hidden', 'status' => 'draft']);

    $html = fn (string $search): string => $this->getJson(route('admin.masterdata.dashboard.cards', ['search' => $search]))->assertOk()->json('html');

    expect($html('Zylophonic '.$prefix))->toContain($prefix.'_pump')->not->toContain($prefix.'_valve')
        ->and($html($prefix.'_valve'))->toContain($prefix.'_valve')->not->toContain($prefix.'_pump')
        ->and($html($prefix))->not->toContain($prefix.'_hidden')
        ->and($html($prefix.'_nothing'))->toBe('');
});

it('rejects an invalid record card request', function (array $query, string $field) {
    $this->loginAsAdmin();

    $this->getJson(route('admin.masterdata.dashboard.cards', $query))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'long search' => [['search' => str_repeat('a', 101)], 'search'],
    'page zero'   => [['page' => 0], 'page'],
]);

it('keeps record cards behind the master data permission and the entity type grants', function () {
    $code = $this->uniqueCode('guarded');
    app(EntityTypeRepository::class)->create(['code' => $code, 'status' => 'active']);

    $this->loginWithPermissions('custom', ['dashboard']);

    $this->getJson(route('admin.masterdata.dashboard.cards'))->assertForbidden();

    $this->loginWithPermissions('custom', ['dashboard', 'masterdata']);

    $this->getJson(route('admin.masterdata.dashboard.cards', ['search' => $code]))
        ->assertOk()
        ->assertJsonPath('html', '');
});

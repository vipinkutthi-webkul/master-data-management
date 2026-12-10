<?php

use Webkul\Attribute\Models\Attribute;
use Webkul\MasterDataManagement\Enums\RecordStatus;
use Webkul\MasterDataManagement\Models\AttributeMasterDataReference;
use Webkul\MasterDataManagement\Models\Record;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;

beforeEach(function () {
    $this->loginAsAdmin();

    $this->type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('club')]);

    $this->attribute = Attribute::factory()->create(['type' => 'master_data_reference']);

    AttributeMasterDataReference::query()->create([
        'attribute_id'   => $this->attribute->id,
        'entity_type_id' => $this->type->id,
        'multiple'       => false,
    ]);

    $this->record = fn (string $code, string $label, RecordStatus $status = RecordStatus::Active, array $extra = []) => Record::query()
        ->forceCreate([
            'entity_type_id' => $this->type->id,
            'code'           => $code,
            'label'          => $label,
            'status'         => $status->value,
            'values'         => [],
        ] + $extra);

    $this->fetch = fn (array $query = []) => $this->getJson(route('admin.masterdata.attribute_references.options', $this->attribute->id).'?'.http_build_query($query));
});

it('lists live records of the attribute entity type by code', function () {
    ($this->record)('arsenal', 'Arsenal');
    ($this->record)('chelsea', 'Chelsea', RecordStatus::Retired);

    ($this->fetch)()->assertOk()->assertJsonPath('options.0.code', 'arsenal')->assertJsonCount(1, 'options');
});

it('searches records by label or code', function () {
    ($this->record)('arsenal', 'Gunners');
    ($this->record)('chelsea', 'Blues');

    ($this->fetch)(['query' => 'gunn'])->assertJsonCount(1, 'options')->assertJsonPath('options.0.code', 'arsenal');
    ($this->fetch)(['query' => 'chel'])->assertJsonCount(1, 'options')->assertJsonPath('options.0.code', 'chelsea');
});

it('labels stored codes and marks retired, merged and missing ones', function () {
    $survivor = ($this->record)('arsenal', 'Arsenal');
    ($this->record)('old_ars', 'Old Arsenal', RecordStatus::Merged, ['merged_into_id' => $survivor->id]);
    ($this->record)('chelsea', 'Chelsea', RecordStatus::Retired);

    $labels = collect(($this->fetch)(['identifiers' => ['values' => ['arsenal', 'old_ars', 'chelsea', 'ghost']]])->assertOk()->json('options'))->pluck('label', 'code');

    expect($labels['arsenal'])->toBe('Arsenal')
        ->and($labels['old_ars'])->toBe('Arsenal (merged)')
        ->and($labels['chelsea'])->toBe('Chelsea (retired)')
        ->and($labels['ghost'])->toBe('ghost (unavailable)');
});

it('resolves stored labels in a bounded number of queries', function () {
    foreach (range(1, 10) as $i) {
        ($this->record)("club_$i", "Club $i");
    }

    $codes = array_map(fn ($i) => "club_$i", range(1, 10));

    DB::enableQueryLog();

    ($this->fetch)(['identifiers' => ['values' => $codes]])->assertOk();

    $mdm = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'mdm_records'))->count();

    expect($mdm)->toBeLessThanOrEqual(3);
});

it('returns 404 for an attribute that is not a master data reference', function () {
    $other = Attribute::factory()->create();

    $this->getJson(route('admin.masterdata.attribute_references.options', $other->id))->assertNotFound();
});

it('rejects guests', function () {
    auth()->guard('admin')->logout();

    $this->getJson(route('admin.masterdata.attribute_references.options', $this->attribute->id))->assertRedirect();
});

it('pages the records the attribute can point at', function () {
    foreach (range(1, 21) as $number) {
        ($this->record)(sprintf('team_%02d', $number), 'Team');
    }

    ($this->fetch)()->assertOk()->assertJsonCount(20, 'options')->assertJsonPath('lastPage', 2);
    ($this->fetch)(['page' => 2])->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.code', 'team_21');
});

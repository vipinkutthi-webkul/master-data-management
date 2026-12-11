<?php

use Illuminate\Support\Facades\DB;
use Webkul\Attribute\Models\Attribute;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Models\AccessGrant;
use Webkul\MasterDataManagement\Models\AttributeMasterDataReference;
use Webkul\MasterDataManagement\Models\ChangeRequest;
use Webkul\MasterDataManagement\Models\CodeListAttributeLink;
use Webkul\MasterDataManagement\Repositories\CodeListRepository;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\HierarchyRepository;
use Webkul\MasterDataManagement\Repositories\MatchCandidateRepository;
use Webkul\MasterDataManagement\Repositories\RelationTypeRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Services\FieldService;
use Webkul\MasterDataManagement\Services\RecordWriter;
use Webkul\MasterDataManagement\Services\XrefService;
use Webkul\MasterDataManagement\Support\VueText;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

/**
 * The text nodes holding the probe that Vue would compile: those without a `v-pre` ancestor, outside title and scripts.
 */
function compiledProbes(string $html, string $probe): array
{
    $document = new DOMDocument;

    $html = preg_replace('/<script([^>]*type="text\/x-template"[^>]*)>(.*?)<\/script>/s', '<div$1>$2</div>', $html);

    @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);

    $compiled = [];

    foreach ((new DOMXPath($document))->query('//text()[not(ancestor::script) and not(ancestor::title)]') as $node) {
        if (! str_contains($node->textContent, $probe)) {
            continue;
        }

        for ($element = $node->parentNode; $element instanceof DOMElement; $element = $element->parentNode) {
            if ($element->hasAttribute('v-pre')) {
                continue 2;
            }
        }

        $compiled[] = trim($node->textContent);
    }

    return $compiled;
}

beforeEach(function () {
    $this->probe = '{{7*7}}';
    $this->type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('probe'), 'code_strategy' => 'source_id', 'label_field_code' => 'name', 'status' => EntityTypeStatus::Active->value]);
    app(FieldService::class)->create($this->type, ['code' => 'name', 'type' => 'text']);
    $this->system = app(SourceSystemRepository::class)->create(['code' => $this->uniqueCode('erp'), 'name' => 'ERP '.$this->probe, 'type' => 'erp']);

    $writer = app(RecordWriter::class);
    $this->survivor = $writer->create($this->type->fresh(), ['code' => 'A-1', 'values' => ['common' => ['name' => 'Survivor '.$this->probe]]], null);
    $this->duplicate = $writer->create($this->type->fresh(), ['code' => 'A-2', 'values' => ['common' => ['name' => 'Duplicate '.$this->probe]]], null);
    app(XrefService::class)->attach($this->survivor, $this->system, 'EXT '.$this->probe);
});

it('keeps stored and typed text of the crosswalk result out of the Vue template', function (string $externalId, bool $fragment) {
    $this->loginAsAdmin();

    $headers = $fragment ? ['X-Requested-With' => 'XMLHttpRequest'] : [];

    $html = $this->get(route('admin.masterdata.crosswalk.index', ['source_system_id' => $this->system->id, 'entity_type_id' => $this->type->id, 'external_id' => $externalId]), $headers)
        ->assertOk()
        ->assertSee($this->probe, false)
        ->getContent();

    expect(compiledProbes($html, $this->probe))->toBe([]);
})->with(['EXT {{7*7}}', 'missing {{7*7}}'])->with([false, true]);

it('keeps record values of the merge comparison out of the Vue template', function (bool $fragment) {
    $this->loginAsAdmin();

    $headers = $fragment ? ['X-Requested-With' => 'XMLHttpRequest'] : [];

    $html = $this->get(route('admin.masterdata.records.merge.create', [$this->survivor->uuid, 'with' => $this->duplicate->uuid]), $headers)
        ->assertOk()
        ->assertSee('Duplicate '.$this->probe, false)
        ->getContent();

    expect(compiledProbes($html, $this->probe))->toBe([]);
})->with([false, true]);

it('keeps stored text of every screen out of the Vue template', function () {
    $this->loginAsAdmin();

    $label = ['en_US' => ['label' => 'Label '.$this->probe]];
    $types = app(EntityTypeRepository::class);
    $type = $types->create(['code' => $this->uniqueCode('named'), 'code_strategy' => 'source_id', 'label_field_code' => 'name', 'status' => EntityTypeStatus::Active->value, 'is_hierarchical' => true, 'en_US' => ['name' => 'Type '.$this->probe, 'description' => 'About '.$this->probe]]);
    $fields = app(FieldService::class);
    $fields->create($type, ['code' => 'name', 'type' => 'text', 'group' => 'Group '.$this->probe, 'en_US' => ['label' => 'Name '.$this->probe, 'help' => 'Help '.$this->probe]]);
    $fields->create($type, ['code' => 'peer', 'type' => 'reference', 'reference_entity_type_id' => $type->id] + $label);

    $list = app(CodeListRepository::class)->create(['code' => $this->uniqueCode('list'), 'en_US' => ['name' => 'List '.$this->probe, 'description' => 'Desc '.$this->probe]]);
    $writer = app(RecordWriter::class);
    $parent = $writer->create($type->fresh(), ['code' => 'P-1', 'values' => ['common' => ['name' => 'Parent '.$this->probe]]], null);
    $record = $writer->create($type->fresh(), ['code' => 'P-2 '.$this->probe, 'parent' => $parent->uuid, 'values' => ['common' => ['name' => 'Child '.$this->probe, 'peer' => $parent->uuid]]], null);
    app(XrefService::class)->attach($record, $this->system, 'X-'.$this->probe);

    $role = Role::factory()->create(['name' => 'Role '.$this->probe, 'permission_type' => 'custom', 'permissions' => ['dashboard']]);
    $grant = AccessGrant::query()->create(['principal_type' => 'role', 'principal_id' => $role->id, 'record_id' => $record->id, 'actions' => ['view']]);
    $relation = app(RelationTypeRepository::class)->create(['code' => $this->uniqueCode('rel'), 'from_entity_type_id' => $type->id, 'to_entity_type_id' => $type->id, 'cardinality' => 'many', 'is_system' => false] + $label);
    app(HierarchyRepository::class)->create(['entity_type_id' => $type->id, 'code' => 'alt'] + $label);

    $candidate = app(MatchCandidateRepository::class)->create(['entity_type_id' => $type->id, 'source_system_id' => $this->system->id, 'external_id' => 'M-'.$this->probe, 'code' => 'M-'.$this->probe, 'label' => 'Incoming '.$this->probe, 'payload' => ['values' => ['name' => 'Incoming '.$this->probe]], 'matched_record_id' => $record->id, 'score' => 90, 'status' => 'pending']);

    $change = ChangeRequest::query()->create([
        'entity_type_id' => $type->id,
        'record_id'      => $record->id,
        'operation'      => 'update',
        'status'         => 'pending',
        'base_revision'  => $record->revision,
        'before'         => ['label' => 'Before '.$this->probe, 'values' => ['common' => ['name' => 'Before '.$this->probe]]],
        'after'          => ['label' => 'After '.$this->probe, 'values' => ['common' => ['name' => 'After '.$this->probe]]],
        'input'          => [],
        'requested_by'   => Admin::factory()->create(['name' => 'Requester '.$this->probe])->id,
        'comment'        => 'Comment '.$this->probe,
    ]);

    $type->update(['data_owner_id' => Admin::factory()->create(['name' => 'Steward '.$this->probe])->id]);

    $content = $this->get(route('admin.settings.roles.edit', $role->id))->assertOk()->assertSee($record->code, false)->getContent();
    expect(array_values(array_unique(compiledProbes($content, $this->probe))))->toBe([], 'roles.edit');

    foreach (['permissions', 'fields', 'relation-types', 'match-rules', 'survivorship-rules', 'validation-rules', 'field-transforms', 'hierarchies'] as $tab) {
        $content = $this->get(route('admin.masterdata.entity_types.edit', ['id' => $type->id, $tab => 1]))->assertOk()->getContent();
        expect(array_values(array_unique(compiledProbes($content, $this->probe))))->toBe([], $tab);
    }

    $pages = [
        'access.index'        => [], 'access.create' => [], 'access.edit' => [$grant->id],
        'approvals.index'     => [], 'aliases.index' => [],
        'code_lists.index'    => [], 'code_lists.create' => [], 'code_lists.edit' => [$list->id],
        'entity_types.index'  => [], 'entity_types.create' => [], 'entity_types.edit' => [$type->id],
        'matching.index'      => [], 'quality.index' => [], 'quality_dashboard.index' => [], 'dashboard.index' => [],
        'records.index'       => [$type->code], 'records.create' => [$type->code], 'records.tree' => [$type->code],
        'records.edit'        => [$record->uuid], 'records.merge.create' => [$record->uuid],
        'source_systems.index'=> [], 'source_systems.create' => [], 'source_systems.edit' => [$this->system->id],
        'icons.index'         => [],
        'matching.show'       => [$candidate->id], 'approvals.show' => [$change->id],
    ];

    $compiled = [];

    foreach ($pages as $name => $parameters) {
        $response = $this->get(route('admin.masterdata.'.$name, $parameters));

        if ($response->isRedirect()) {
            continue;
        }

        expect($response->getStatusCode())->toBe(200, $name);

        $releasedCore = str_replace('<span class="text-gray-400 dark:text-gray-500" v-pre>', '<span class="text-gray-400 dark:text-gray-500">', $response->getContent());

        if ($found = compiledProbes($releasedCore, $this->probe)) {
            $compiled[$name] = array_values(array_unique($found));
        }
    }

    expect($compiled)->toBe([]);
});

it('keeps option labels and type names of the catalog cards out of the Vue template', function () {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('ref'), 'code_strategy' => 'source_id', 'status' => EntityTypeStatus::Active->value, 'en_US' => ['name' => 'Type '.$this->probe]]);
    $list = app(CodeListRepository::class)->createWithDraft(['code' => $this->uniqueCode('maker'), 'en_US' => ['name' => 'Maker']]);

    $select = Attribute::factory()->create(['code' => $this->uniqueCode('maker'), 'type' => 'select']);
    DB::table('attribute_options')->where('attribute_id', $select->id)->delete();
    $option = DB::table('attribute_options')->insertGetId(['attribute_id' => $select->id, 'code' => 'old', 'sort_order' => 1]);
    DB::table('attribute_option_translations')->insert(['attribute_option_id' => $option, 'locale' => core()->getRequestedLocaleCode(), 'label' => 'Old '.$this->probe]);
    DB::table('mdm_code_list_option_states')->insert(['attribute_id' => $select->id, 'code_list_id' => $list->id, 'code' => 'old', 'synced_at' => now(), 'retired_at' => now()]);
    CodeListAttributeLink::create(['code_list_id' => $list->id, 'attribute_id' => $select->id, 'status' => 'failed', 'last_error' => 'Error '.$this->probe]);

    $referencing = Attribute::factory()->create(['code' => $this->uniqueCode('peer'), 'type' => AttributeMasterDataReference::ATTRIBUTE_TYPE]);
    AttributeMasterDataReference::query()->create(['attribute_id' => $referencing->id, 'entity_type_id' => $type->id, 'multiple' => false]);

    $cards = [
        'code list card' => view('masterdata::catalog.attributes.edit-code-list', ['attribute' => $select])->render(),
        'reference card' => view('masterdata::catalog.attributes.edit-reference', ['attribute' => $referencing])->render(),
        'retired notice' => view('masterdata::catalog.products.retired-option-notice', ['field' => $select, 'value' => 'old'])->render(),
        'attribute sync' => $this->get(route('admin.masterdata.code_lists.edit', $list->id))->assertOk()->getContent(),
    ];

    $compiled = [];

    foreach ($cards as $name => $html) {
        expect($html)->toContain($this->probe);

        $compiled[$name] = array_values(array_unique(compiledProbes($html, $this->probe)));
    }

    expect(array_filter($compiled))->toBe([]);
});

it('leaves no pair of braces in an inert title', function (string $text) {
    expect(VueText::inert($text))->not->toContain('{{')
        ->and(str_replace("\u{200B}", '', VueText::inert($text)))->toBe($text);
})->with(['{{7*7}}', '{{{7*7}}', '{{{{7*7}}', '{{{{{7*7}}', 'a {{ b }} {{{ c']);

it('keeps a title with extra braces out of the Vue template', function (string $route) {
    $this->loginAsAdmin();

    $type = app(EntityTypeRepository::class)->create(['code' => $this->uniqueCode('braces'), 'status' => EntityTypeStatus::Active->value, 'is_hierarchical' => true, 'en_US' => ['name' => '{'.$this->probe]]);

    $html = $this->get(route($route, $type->code))->assertOk()->assertSee($this->probe, false)->getContent();

    expect(compiledProbes($html, $this->probe))->toBe([]);
})->with(['admin.masterdata.records.create', 'admin.masterdata.records.tree']);

<?php

namespace Webkul\MasterDataManagement\DataGrids;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Filters\ProductFilterOperators;
use Webkul\DataGrid\DataGrid;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Enums\QualityIssueStatus;
use Webkul\MasterDataManagement\Enums\QualitySeverity;
use Webkul\MasterDataManagement\Enums\RecordStatus;
use Webkul\MasterDataManagement\Quality\Completeness;
use Webkul\MasterDataManagement\Security\EntityTypePermissions;
use Webkul\MasterDataManagement\Security\RecordScope;
use Webkul\MasterDataManagement\Support\AdminDate;
use Webkul\User\Models\Admin;

class QualityCompletenessDataGrid extends DataGrid
{
    protected $sortColumn = 'code';

    protected $sortOrder = 'asc';

    /**
     * The filter operators of the count columns. A count is never empty, so the empty checks are left out.
     */
    protected const array COUNT_OPERATORS = ['eq', 'lt', 'lte', 'gt', 'gte', 'within_range'];

    public function __construct(
        protected EntityTypePermissions $entityTypePermissions,
        protected RecordScope $recordScope,
    ) {}

    /**
     * Prepare query builder.
     *
     * One row per active entity type the admin may view, counting only records in the granted subtrees. The totals
     * are grouped sub-queries wrapped in an outer query, so every column can be filtered and sorted by its name on
     * any database.
     *
     * @return Builder
     */
    public function prepareQueryBuilder()
    {
        $admin = auth()->guard('admin')->user();

        $visible = $admin instanceof Admin ? $this->entityTypePermissions->visibleEntityTypeIds($admin) : [];

        $grammar = DB::connection()->getQueryGrammar();

        $completeness = $grammar->wrap('completeness');

        $records = DB::table('mdm_records')
            ->when($admin instanceof Admin, fn (Builder $query) => $this->recordScope->applyToRows($query, $admin, 'entity_type_id', 'path'))
            ->whereIn('status', [RecordStatus::Draft->value, RecordStatus::Active->value])
            ->groupBy('entity_type_id')
            ->select('entity_type_id')
            ->selectRaw('count(*) as records')
            ->selectRaw('round(avg('.$completeness.')) as average')
            ->selectRaw('sum(case when '.$completeness.' >= '.Completeness::COMPLETE.' then 1 else 0 end) as complete');

        $severity = $grammar->wrap('severity');

        $issues = DB::table('mdm_dq_issues')
            ->join('mdm_records', 'mdm_records.id', '=', 'mdm_dq_issues.record_id')
            ->when($admin instanceof Admin, fn (Builder $query) => $this->recordScope->applyToRows($query, $admin, 'mdm_dq_issues.entity_type_id', 'mdm_records.path'))
            ->where('mdm_dq_issues.status', QualityIssueStatus::Open->value)
            ->groupBy('mdm_dq_issues.entity_type_id')
            ->select('mdm_dq_issues.entity_type_id')
            ->selectRaw('sum(case when '.$severity.' = ? then 1 else 0 end) as errors', [QualitySeverity::Error->value])
            ->selectRaw('sum(case when '.$severity.' = ? then 0 else 1 end) as warnings', [QualitySeverity::Error->value]);

        $name = 'coalesce('.$grammar->wrap('requested_translation.name').', '.$grammar->wrap('fallback_translation.name').', '.$grammar->wrap('mdm_entity_types.code').')';

        $types = DB::table('mdm_entity_types')
            ->leftJoin('mdm_entity_type_translations as requested_translation', function ($join): void {
                $join->on('requested_translation.entity_type_id', '=', 'mdm_entity_types.id')
                    ->where('requested_translation.locale', core()->getRequestedLocaleCode());
            })
            ->leftJoin('mdm_entity_type_translations as fallback_translation', function ($join): void {
                $join->on('fallback_translation.entity_type_id', '=', 'mdm_entity_types.id')
                    ->where('fallback_translation.locale', config('app.fallback_locale'));
            })
            ->leftJoinSub($records, 'record_totals', 'record_totals.entity_type_id', '=', 'mdm_entity_types.id')
            ->leftJoinSub($issues, 'issue_totals', 'issue_totals.entity_type_id', '=', 'mdm_entity_types.id')
            ->where('mdm_entity_types.status', EntityTypeStatus::Active->value)
            ->when($visible !== null, fn (Builder $query) => $query->whereIn('mdm_entity_types.id', $visible))
            ->select('mdm_entity_types.id', 'mdm_entity_types.code', 'mdm_entity_types.quality_scanned_at', 'record_totals.average')
            ->selectRaw($name.' as '.$grammar->wrap('name'))
            ->selectRaw('coalesce('.$grammar->wrap('record_totals.records').', 0) as records')
            ->selectRaw('coalesce('.$grammar->wrap('record_totals.complete').', 0) as complete')
            ->selectRaw('coalesce('.$grammar->wrap('issue_totals.errors').', 0) as errors')
            ->selectRaw('coalesce('.$grammar->wrap('issue_totals.warnings').', 0) as warnings');

        $this->addFilter('average', DB::raw(Completeness::bandCase($grammar->wrap('average'))));

        return DB::query()->fromSub($types, 'quality_types');
    }

    /**
     * Prepare columns.
     */
    public function prepareColumns(): void
    {
        $countFilter = $this->countFilter();

        $this->addColumn([
            'index'      => 'name',
            'label'      => trans('masterdata::app.quality.index.entity-type'),
            'type'       => 'string',
            'searchable' => true,
            'filterable' => true,
            'sortable'   => true,
            'closure'    => fn ($row): string => '<a class="text-primary-600 hover:underline dark:text-primary-400" href="'
                .e(route('admin.masterdata.records.index', $row->code)).'">'.e($row->name).'</a>',
        ]);

        $this->addColumn([
            'index'      => 'code',
            'label'      => trans('masterdata::app.entity-types.datagrid.code'),
            'type'       => 'string',
            'searchable' => true,
            'filterable' => true,
            'sortable'   => true,
            'visible'    => false,
        ]);

        $this->addColumn([
            'index'      => 'records',
            'label'      => trans('masterdata::app.quality.index.records'),
            'type'       => 'integer',
            'searchable' => false,
            'filterable' => true,
            'sortable'   => true,
            ...$countFilter,
        ]);

        $this->addColumn([
            'index'      => 'average',
            'label'      => trans('masterdata::app.quality.index.average'),
            'type'       => 'dropdown',
            'searchable' => false,
            'filterable' => true,
            'sortable'   => true,
            'options'    => [
                'type'   => 'basic',
                'params' => [
                    'options' => array_map(
                        fn (string $band): array => [
                            'label' => trans('masterdata::app.quality.completeness.bands.'.$band),
                            'value' => $band,
                        ],
                        Completeness::BANDS,
                    ),
                ],
            ],
            'closure'    => fn ($row): string => $row->average === null
                ? e(trans('masterdata::app.quality.completeness.not-scored'))
                : $this->badge(
                    Completeness::variant((int) $row->average),
                    trans('masterdata::app.quality.completeness.percent', ['score' => (int) $row->average]),
                ),
        ]);

        $this->addColumn([
            'index'      => 'complete',
            'label'      => trans('masterdata::app.quality.index.complete'),
            'type'       => 'integer',
            'searchable' => false,
            'filterable' => true,
            'sortable'   => true,
            'closure'    => fn ($row): string => e(trans('masterdata::app.quality.index.complete-of', [
                'complete' => (int) $row->complete,
                'records'  => (int) $row->records,
            ])),
            ...$countFilter,
        ]);

        $this->addColumn([
            'index'      => 'errors',
            'label'      => trans('masterdata::app.quality.index.errors'),
            'type'       => 'integer',
            'searchable' => false,
            'filterable' => true,
            'sortable'   => true,
            'closure'    => fn ($row): string => $this->badge((int) $row->errors > 0 ? 'danger' : 'neutral', (string) (int) $row->errors),
            ...$countFilter,
        ]);

        $this->addColumn([
            'index'      => 'warnings',
            'label'      => trans('masterdata::app.quality.index.warnings'),
            'type'       => 'integer',
            'searchable' => false,
            'filterable' => true,
            'sortable'   => true,
            'closure'    => fn ($row): string => $this->badge((int) $row->warnings > 0 ? 'warning' : 'neutral', (string) (int) $row->warnings),
            ...$countFilter,
        ]);

        $this->addColumn([
            'index'      => 'quality_scanned_at',
            'label'      => trans('masterdata::app.quality.index.last-scan'),
            'type'       => 'date_range',
            'searchable' => false,
            'filterable' => true,
            'sortable'   => true,
            'closure'    => fn ($row): string => e(AdminDate::format(
                $row->quality_scanned_at ? Date::parse($row->quality_scanned_at) : null,
                trans('masterdata::app.quality.index.never'),
            )),
        ]);

        if (bouncer()->hasPermission('masterdata.quality.scan')) {
            $this->addScanColumn();
        }
    }

    /**
     * The column settings that give a count an operator and a value in the filter panel. The panel offers operators
     * only on a removable filter.
     *
     * @return array{attribute_type: string, operators: list<array{value: string, label: string, control: string}>, removable_filter: bool}
     */
    protected function countFilter(): array
    {
        return [
            'attribute_type'   => 'integer',
            'operators'        => array_values(array_filter(
                ProductFilterOperators::optionsForType('integer'),
                fn (array $operator): bool => in_array($operator['value'], self::COUNT_OPERATORS, true),
            )),
            'removable_filter' => true,
        ];
    }

    /**
     * Add the scan button. Grid actions are icons only, so the labelled button is a column of its own; the page
     * handles its click.
     */
    protected function addScanColumn(): void
    {
        $this->addColumn([
            'index'      => 'scan',
            'label'      => trans('masterdata::app.quality.index.actions'),
            'type'       => 'string',
            'searchable' => false,
            'filterable' => false,
            'sortable'   => false,
            'closure'    => fn ($row): string => '<button type="button" class="secondary-button" data-masterdata-scan="'
                .e(route('admin.masterdata.quality.scan', $row->id)).'">'.e(trans('masterdata::app.quality.scan.btn')).'</button>',
        ]);
    }

    /**
     * Render the admin badge component.
     */
    protected function badge(string $variant, string $text): string
    {
        return Blade::render('<x-admin::badge :variant="$variant">{{ $text }}</x-admin::badge>', compact('variant', 'text'));
    }
}

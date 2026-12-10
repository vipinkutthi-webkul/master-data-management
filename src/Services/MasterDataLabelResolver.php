<?php

namespace Webkul\MasterDataManagement\Services;

use Webkul\MasterDataManagement\Enums\RecordStatus;
use Webkul\MasterDataManagement\Repositories\RecordRepository;

/**
 * Turns the record codes stored in master data reference values into labels, in one query per entity type.
 */
class MasterDataLabelResolver
{
    /**
     * The async select shares one option template with the swatch attributes, which reads the swatch type of every option.
     */
    public const array NO_SWATCH = ['swatch_type' => null];

    public const string STATE_LIVE = 'live';

    public const string STATE_RETIRED = 'retired';

    public const string STATE_MERGED = 'merged';

    public const string STATE_UNAVAILABLE = 'unavailable';

    /**
     * Resolved entries of this request, keyed by entity type id and code.
     *
     * @var array<int, array<string, array{code: string, label: string, state: string}>>
     */
    protected array $memo = [];

    public function __construct(protected RecordRepository $recordRepository) {}

    /**
     * Resolve the codes to their current label and state.
     *
     * A code with no visible record, or an erased one, is unavailable; a merged one shows its survivor.
     *
     * @param  list<string>  $codes
     * @return array<string, array{code: string, label: string, state: string}> Keyed by code.
     */
    public function resolve(int $entityTypeId, array $codes): array
    {
        $codes = array_values(array_unique(array_map(strval(...), $codes)));

        $missing = array_values(array_filter($codes, fn (string $code): bool => ! isset($this->memo[$entityTypeId][$code])));

        if ($missing !== []) {
            $this->load($entityTypeId, $missing);
        }

        $resolved = [];

        foreach ($codes as $code) {
            $resolved[$code] = $this->memo[$entityTypeId][$code];
        }

        return $resolved;
    }

    /**
     * The stored codes as picker options, with the ones that can no longer be picked marked in their label.
     *
     * @param  list<string>  $codes
     * @return list<array{code: string, label: string, attribute: array{swatch_type: null}}>
     */
    public function options(int $entityTypeId, array $codes): array
    {
        return array_values(array_map(
            fn (array $entry): array => [
                'code'      => $entry['code'],
                'attribute' => self::NO_SWATCH,
                'label'     => $entry['state'] === self::STATE_LIVE
                    ? $entry['label']
                    : trans('masterdata::app.attribute-type.state-'.$entry['state'], ['label' => $entry['label']]),
            ],
            $this->resolve($entityTypeId, $codes),
        ));
    }

    /**
     * Search the records a product may pick: draft and active ones, matched on code or label.
     *
     * @return list<array{code: string, label: string, attribute: array{swatch_type: null}}>
     */
    public function search(int $entityTypeId, string $term, int $limit, int $offset = 0): array
    {
        $term = trim($term);

        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        return $this->recordRepository->scopedQuery($entityTypeId)
            ->whereIn('status', [RecordStatus::Draft->value, RecordStatus::Active->value])
            ->when($term !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('code', $pattern)
                ->orWhereLike('label', $pattern)))
            ->orderBy('code')
            ->orderBy('id')
            ->offset($offset)
            ->limit($limit)
            ->get(['code', 'label'])
            ->map(fn ($record): array => ['code' => (string) $record->code, 'attribute' => self::NO_SWATCH, 'label' => $this->display((string) $record->code, (string) $record->label)])
            ->all();
    }

    /**
     * Whether the code names a draft or active record the admin may see.
     */
    public function isPickable(int $entityTypeId, string $code): bool
    {
        return ($this->resolve($entityTypeId, [$code])[$code]['state'] ?? null) === self::STATE_LIVE;
    }

    /**
     * @param  list<string>  $codes
     */
    protected function load(int $entityTypeId, array $codes): void
    {
        $records = $this->recordRepository->findManyByCodes($entityTypeId, $codes);

        $survivors = $this->recordRepository->scopedQuery($entityTypeId)
            ->whereKey($records->pluck('merged_into_id')->filter()->unique()->all())
            ->get(['id', 'code', 'label'])
            ->keyBy('id');

        foreach ($codes as $code) {
            $record = $records->get($code);

            $this->memo[$entityTypeId][$code] = match (true) {
                $record === null || $record->status === RecordStatus::Erased => $this->entry($code, $code, self::STATE_UNAVAILABLE),
                $record->status === RecordStatus::Retired                    => $this->entry($code, $this->display($code, (string) $record->label), self::STATE_RETIRED),
                $record->status === RecordStatus::Merged                     => $this->mergedEntry($code, $survivors->get($record->merged_into_id)),
                default                                                      => $this->entry($code, $this->display($code, (string) $record->label), self::STATE_LIVE),
            };
        }
    }

    /**
     * @return array{code: string, label: string, state: string}
     */
    protected function mergedEntry(string $code, mixed $survivor): array
    {
        if ($survivor === null) {
            return $this->entry($code, $code, self::STATE_UNAVAILABLE);
        }

        return $this->entry($code, $this->display((string) $survivor->code, (string) $survivor->label), self::STATE_MERGED);
    }

    /**
     * @return array{code: string, label: string, state: string}
     */
    protected function entry(string $code, string $label, string $state): array
    {
        return ['code' => $code, 'label' => $label, 'state' => $state];
    }

    protected function display(string $code, string $label): string
    {
        return $label === '' ? $code : $label;
    }
}

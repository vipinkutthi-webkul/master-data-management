<?php

namespace Webkul\MasterDataManagement\Repositories;

use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Webkul\Core\Eloquent\Repository;
use Webkul\MasterDataManagement\Contracts\EntityType;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Models\EntityType as EntityTypeModel;
use Webkul\MasterDataManagement\Repositories\Concerns\PagesSelectOptions;

class EntityTypeRepository extends Repository
{
    use PagesSelectOptions;

    /**
     * Get model class name.
     */
    public function model(): string
    {
        return EntityType::class;
    }

    /**
     * Delete the entity type. Its reference fields pointing at itself go first, since the reference foreign key
     * restricts the delete even though the type would cascade to those fields.
     */
    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            DB::table('mdm_fields')->where('entity_type_id', $id)->where('reference_entity_type_id', $id)->delete();

            return parent::delete($id);
        });
    }

    /**
     * The given types that a reference field of another type points at.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function idsReferencedByFields(array $ids): array
    {
        return DB::table('mdm_fields')
            ->whereIn('reference_entity_type_id', $ids)
            ->whereColumn('entity_type_id', '!=', 'reference_entity_type_id')
            ->distinct()
            ->pluck('reference_entity_type_id')
            ->map(intval(...))
            ->all();
    }

    /**
     * The given types that have incoming match rows, whatever their status.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function idsWithMatchCandidates(array $ids): array
    {
        return DB::table('mdm_match_candidates')
            ->whereIn('entity_type_id', $ids)
            ->distinct()
            ->pluck('entity_type_id')
            ->map(intval(...))
            ->all();
    }

    /**
     * List the active entity types with their translations, in display order.
     *
     * @param  list<int>|null  $ids  Limit the list to these types; null lists every active type.
     * @return Collection<int, EntityTypeModel>
     */
    public function listActive(?array $ids = null): Collection
    {
        return $this->model->newQuery()
            ->with(['translations', 'libraryIcon'])
            ->where('status', EntityTypeStatus::Active->value)
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->ordered()
            ->get();
    }

    /**
     * Entity types of any status with the given codes, with their translations, in display order.
     *
     * @param  list<string>  $codes
     * @return Collection<int, EntityTypeModel>
     */
    public function listByCodes(array $codes): Collection
    {
        if ($codes === []) {
            return new Collection;
        }

        return $this->model->newQuery()
            ->with('translations')
            ->whereIn('code', $codes)
            ->ordered()
            ->get();
    }

    /**
     * One page of the active entity types in display order whose code or name matches the search.
     *
     * @param  list<int>|null  $ids  Limit to these ids when not null.
     * @param  list<int>  $exceptIds
     */
    public function pageOfActive(?array $ids, array $exceptIds, string $search, int $page, int $perPage): Paginator
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return $this->activeAmong($ids, $exceptIds)
            ->with(['translations', 'libraryIcon'])
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('code', $like)
                ->orWhereHas('translations', fn ($translations) => $translations->whereLike('name', $like))))
            ->ordered()
            ->simplePaginate($perPage, ['*'], 'page', $page);
    }

    /**
     * The active entity type with the id, or the first in display order when no id is given.
     *
     * @param  list<int>|null  $ids  Limit to these ids when not null.
     * @param  list<int>  $exceptIds
     */
    public function firstActive(?array $ids, array $exceptIds, ?int $id = null): ?EntityTypeModel
    {
        return $this->activeAmong($ids, $exceptIds)
            ->with('translations')
            ->when($id !== null, fn ($query) => $query->whereKey($id))
            ->ordered()
            ->first();
    }

    /**
     * @param  list<int>|null  $ids
     * @param  list<int>  $exceptIds
     */
    protected function activeAmong(?array $ids, array $exceptIds): Builder
    {
        return $this->model->newQuery()
            ->where('status', EntityTypeStatus::Active->value)
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->when($exceptIds !== [], fn ($query) => $query->whereNotIn('id', $exceptIds));
    }

    /**
     * The ids of the entity types whose records are restricted to the subtrees assigned to each admin.
     *
     * @return list<int>
     */
    public function scopedIds(): array
    {
        return $this->model->newQuery()
            ->where('is_scoped', true)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Store when the entity type's records were last quality scanned, without touching its history or updated_at.
     */
    public function markQualityScanned(int $id): void
    {
        $this->model->newQuery()->whereKey($id)->toBase()->update(['quality_scanned_at' => now()]);
    }

    /**
     * The active entity types as select options of id and name, limited to the given ids when not null.
     *
     * @param  list<int>|null  $ids
     * @return list<array{id: int, label: string}>
     */
    public function options(?array $ids = null): array
    {
        return $this->listActive($ids)
            ->map(fn (EntityTypeModel $type): array => ['id' => (int) $type->id, 'label' => $type->name ?: $type->code])
            ->values()
            ->all();
    }

    /**
     * Names of the given entity types of any status keyed by id, falling back to the code when untranslated.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function namesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->model->newQuery()
            ->with('translations')
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (EntityTypeModel $type): array => [(int) $type->id => (string) ($type->name ?: $type->code)])
            ->all();
    }

    /**
     * One page of entity type options of any status, searched by code or name, or the options of the given ids.
     *
     * @param  list<int>  $ids
     * @return array{options: list<array<string, mixed>>, page: int, lastPage: int}
     */
    public function searchOptions(?string $term, array $ids, int $page, int $perPage, ?int $exceptId = null): array
    {
        $query = $this->model->newQuery()
            ->with('translations')
            ->when($exceptId !== null, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->ordered();

        if ($ids === [] && $term !== null && $term !== '') {
            $like = '%'.addcslashes($term, '%_\\').'%';

            $query->where(fn (Builder $inner) => $inner
                ->whereLike('code', $like)
                ->orWhereHas('translations', fn (Builder $translations) => $translations->whereLike('name', $like)));
        }

        return $this->optionsPage($query, [], null, $ids, $page, $perPage, $this->toNameOption(...));
    }

    /**
     * The entity type as a select option, falling back to the code when untranslated.
     *
     * @return array{id: int, label: string}
     */
    protected function toNameOption(EntityTypeModel $type): array
    {
        return ['id' => (int) $type->id, 'label' => (string) ($type->name ?: $type->code)];
    }

    /**
     * Entity types of any status with their names and active fields (labels, code list, reference type, validation
     * rules and transforms loaded), in display order, for the REST schema endpoints.
     *
     * @param  list<int>|null  $ids  Limit the list to these types; null lists every type.
     * @return Collection<int, EntityTypeModel>
     */
    public function listWithSchema(?array $ids = null, ?string $code = null): Collection
    {
        return $this->model->newQuery()
            ->with([
                'translations',
                'fields' => fn ($query) => $query->where('is_archived', false)->orderBy('position')->orderBy('id'),
                'fields.translations',
                'fields.codeList:id,code',
                'fields.referenceEntityType:id,code',
                'fields.validationRules',
                'fields.transforms',
                'matchRules',
                'survivorshipRules',
            ])
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->when($code !== null, fn ($query) => $query->where('code', $code))
            ->ordered()
            ->get();
    }

    /**
     * Codes of the given entity types keyed by id.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function codesByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->model->newQuery()
            ->whereIn('id', $ids)
            ->toBase()
            ->pluck('code', 'id')
            ->mapWithKeys(fn (mixed $code, mixed $id): array => [(int) $id => (string) $code])
            ->all();
    }

    /**
     * Find the entity type under a row lock; call it inside a transaction.
     */
    public function findForUpdate(int $id): EntityTypeModel
    {
        return $this->model->newQuery()->lockForUpdate()->findOrFail($id);
    }

    /**
     * Allocate the next record code for the entity type and format it with the type's code pattern.
     *
     * The sequence row is created idempotently and then read under a row lock so concurrent
     * workers on any supported engine never hand out the same number.
     */
    public function nextCode(EntityTypeModel $type): string
    {
        $next = DB::transaction(function () use ($type): int {
            DB::table('mdm_code_sequences')->insertOrIgnore([
                'entity_type_id' => $type->id,
                'last_value'     => 0,
            ]);

            $current = (int) DB::table('mdm_code_sequences')
                ->where('entity_type_id', $type->id)
                ->lockForUpdate()
                ->value('last_value');

            DB::table('mdm_code_sequences')
                ->where('entity_type_id', $type->id)
                ->update(['last_value' => $current + 1]);

            return $current + 1;
        });

        return $this->formatCode($type, $next);
    }

    /**
     * Read the number the next generated record code will use, without allocating it.
     */
    public function nextSequenceValue(EntityTypeModel $type): int
    {
        if (! $type->exists) {
            return 1;
        }

        return (int) DB::table('mdm_code_sequences')
            ->where('entity_type_id', $type->id)
            ->value('last_value') + 1;
    }

    /**
     * Expand the {TYPE} and {seq:N} placeholders of the type's code pattern.
     */
    protected function formatCode(EntityTypeModel $type, int $sequence): string
    {
        $pattern = str_replace('{TYPE}', strtoupper($type->code), $type->code_pattern);

        return (string) preg_replace_callback(
            '/\{seq(?::(\d{1,2}))?\}/',
            fn (array $match): string => str_pad((string) $sequence, (int) ($match[1] ?? 0), '0', STR_PAD_LEFT),
            $pattern
        );
    }
}

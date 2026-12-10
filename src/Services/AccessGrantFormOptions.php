<?php

namespace Webkul\MasterDataManagement\Services;

use Webkul\MasterDataManagement\Enums\GrantAction;
use Webkul\MasterDataManagement\Enums\GrantPrincipal;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;

/**
 * Builds the select options of the data access forms: on the Data access screen and on the role page card.
 */
class AccessGrantFormOptions
{
    public function __construct(
        protected EntityTypeFormOptions $entityTypeFormOptions,
        protected EntityTypeRepository $entityTypeRepository,
    ) {}

    /**
     * @return list<array{id: string, label: string}>
     */
    public function principalTypes(): array
    {
        return array_map(
            fn (GrantPrincipal $type): array => ['id' => $type->value, 'label' => trans('masterdata::app.access.principals.'.$type->value)],
            GrantPrincipal::cases(),
        );
    }

    /**
     * The option of the entity type a grant is limited to, or null for every scoped type.
     *
     * @return array{id: int, label: string}|null
     */
    public function entityType(mixed $id): ?array
    {
        $type = is_numeric($id) ? $this->entityTypeRepository->find((int) $id) : null;

        return $type instanceof EntityType ? ['id' => (int) $type->id, 'label' => (string) ($type->name ?: $type->code)] : null;
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    public function actions(): array
    {
        return array_map(
            fn (GrantAction $action): array => ['id' => $action->value, 'label' => trans('masterdata::app.access.actions.'.$action->value)],
            GrantAction::cases(),
        );
    }
}

<?php

namespace Webkul\MasterDataManagement\Http\ViewComposers;

use Illuminate\View\View;
use Webkul\MasterDataManagement\Enums\EntityTypeStatus;
use Webkul\MasterDataManagement\Models\EntityType;
use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;
use Webkul\MasterDataManagement\Repositories\SourceSystemRepository;
use Webkul\MasterDataManagement\Services\WebhookRecordFilters;
use Webkul\Webhook\Models\Webhook;

/**
 * Feeds the "Master data" card of the webhook form with the edited webhook's filters and the select options.
 */
class WebhookFiltersCardComposer
{
    public function __construct(
        protected EntityTypeRepository $entityTypeRepository,
        protected SourceSystemRepository $sourceSystemRepository,
        protected WebhookRecordFilters $webhookRecordFilters,
    ) {}

    /**
     * Bind the card data to the view.
     */
    public function compose(View $view): void
    {
        $webhook = $view->getData()['webhook'] ?? null;

        $filters = $this->webhookRecordFilters->current($webhook instanceof Webhook ? $webhook : null);

        $typeCodes = $this->codes(old('masterdata_webhook.entity_types', $filters['entity_types']));
        $systemCodes = $this->codes(old('masterdata_webhook.ignore_source_systems', $filters['ignore_source_systems']));

        $view->with([
            'selectedEntityTypes' => $this->entityTypeRepository->listByCodes($typeCodes)
                ->map($this->typeOption(...))
                ->values()
                ->all(),
            'selectedSourceSystems' => $systemCodes === [] ? [] : $this->sourceSystemRepository->searchCodeOptions(null, $systemCodes, 1, count($systemCodes))['options'],
        ]);
    }

    /**
     * A saved entity type as a select option; one no longer active stays selected, marked as inactive, so saving
     * does not widen the filter.
     *
     * @return array{id: string, label: string}
     */
    protected function typeOption(EntityType $type): array
    {
        $label = (string) ($type->name ?: $type->code);

        if ($type->status !== EntityTypeStatus::Active) {
            $label = trans('masterdata::app.webhooks.card.inactive-option', ['label' => $label]);
        }

        return ['id' => (string) $type->code, 'label' => $label];
    }

    /**
     * The codes of a saved filter or of a submitted multiselect value.
     *
     * @return list<string>
     */
    protected function codes(mixed $value): array
    {
        $decoded = is_string($value) ? (json_decode($value, true) ?? explode(',', $value)) : $value;

        return array_values(array_filter((array) $decoded, fn (mixed $code): bool => is_string($code) && $code !== ''));
    }
}

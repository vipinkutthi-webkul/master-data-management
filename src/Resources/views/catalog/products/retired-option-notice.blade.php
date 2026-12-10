@php
    $lookup = resolve(\Webkul\MasterDataManagement\Services\RetiredOptionLookup::class);

    $retired = $lookup->retired((int) $field->id, $lookup->selectedCodes($value));
@endphp

@if ($retired !== [])
    <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" v-pre>
        @lang('masterdata::app.product-notice.retired', ['options' => implode(', ', $retired)])
    </p>
@endif

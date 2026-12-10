@php
    use Webkul\MasterDataManagement\Models\CodeListAttributeLink;
    use Webkul\MasterDataManagement\Services\AttributeSyncSummary;

    $summary = in_array($attribute->type, ['select', 'multiselect'], true)
        ? resolve(AttributeSyncSummary::class)->for((int) $attribute->id)
        : null;

    $link = $summary['link'] ?? null;

    $statusVariant = match ($link?->status) {
        CodeListAttributeLink::STATUS_SYNCED => 'success',
        CodeListAttributeLink::STATUS_FAILED => 'danger',
        CodeListAttributeLink::STATUS_QUEUED => 'info',
        default                              => 'neutral',
    };
@endphp

@if ($summary)
    <x-admin::accordion :title="trans('masterdata::app.attribute-card.title')">
        <x-slot:content>
        @if ($summary['total'] > 0)
            <x-masterdata::hint class="mb-4">
                @lang('masterdata::app.attribute-card.hint')
            </x-masterdata::hint>
        @endif

        @if ($link)
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-gray-800 dark:text-white">
                <span>@lang('masterdata::app.attribute-card.linked')</span>

                @if (bouncer()->hasPermission('masterdata.code_lists.edit'))
                    <a
                        href="{{ route('admin.masterdata.code_lists.edit', $link->code_list_id) }}"
                        class="font-semibold text-primary-700 dark:text-primary-400 hover:underline"
                    >{{ $link->codeList?->code }}</a>
                @else
                    <span class="font-semibold">{{ $link->codeList?->code }}</span>
                @endif

                <x-admin::badge :variant="$statusVariant">
                    @lang('masterdata::app.code-lists.attribute-sync.statuses.'.($link->status ?? 'never'))
                </x-admin::badge>
            </div>
        @endif

        @if ($summary['total'] > 0)
            <p class="mt-4 mb-2 text-sm font-semibold text-gray-800 dark:text-white">
                @lang('masterdata::app.attribute-card.retired', ['count' => $summary['total']])
            </p>

            <ul class="flex flex-col gap-1 text-sm text-gray-800 dark:text-white" v-pre>
                @foreach ($summary['retired'] as $code => $label)
                    <li>
                        {{ $label }}

                        @if ($label !== $code)
                            <span class="text-xs text-gray-500 dark:text-gray-400">({{ $code }})</span>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($summary['total'] > count($summary['retired']))
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    @lang('masterdata::app.attribute-card.more', ['count' => $summary['total'] - count($summary['retired'])])
                </p>
            @endif
        @endif
        </x-slot>
    </x-admin::accordion>
@endif

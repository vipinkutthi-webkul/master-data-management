@foreach ($entityTypes as $entityType)
    <x-admin::card
        :url="route('admin.masterdata.records.index', $entityType->code)"
        target="_self"
        class="dark:!bg-cherry-700"
        :icon="$entityType->icon ?: 'icon-dashboard'"
        :icon-url="$entityType->libraryIcon?->url()"
        :icon-mask="$entityType->libraryIcon?->isVector() ?? true"
        :title="$entityType->name ?: $entityType->code"
    >
        @if (filled($entityType->description))
            <span class="block mb-2 line-clamp-2">{{ $entityType->description }}</span>
        @endif

        <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
            <span
                class="font-semibold text-gray-600 dark:text-gray-300"
                @if (filled($placements[$entityType->id]['title'] ?? null)) title="{{ $placements[$entityType->id]['title'] }}" @endif
            >{{ $placements[$entityType->id]['label'] ?? '' }}</span>

            <span aria-hidden="true">&middot;</span>

            <span>{{ trans_choice('masterdata::app.dashboard.record-count', $counts[$entityType->id] ?? 0) }}</span>
        </span>
    </x-admin::card>
@endforeach

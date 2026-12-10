<x-admin::layouts>
    <x-slot:title>
        {{ trans('masterdata::app.records.index.title', ['type' => $entityType->name ?: $entityType->code]) }}
    </x-slot>

    <x-admin::layouts.edit-page-header
        :title="\Webkul\MasterDataManagement\Support\VueText::inert(trans('masterdata::app.records.index.title', ['type' => $entityType->name ?: $entityType->code]))"
        :sticky="false"
    >
        @if ($canSwitchType)
            <x-slot:heading>
                <span class="sr-only" v-pre>{{ trans('masterdata::app.records.index.title', ['type' => $entityType->name ?: $entityType->code]) }}</span>

                <div class="w-72 max-w-full text-sm font-normal">
                    <x-masterdata::picker-wrapper>
                        <x-admin::form.control-group.control
                            type="select"
                            async="true"
                            name="entity_type"
                            :value="json_encode(['id' => $entityType->code, 'label' => $entityType->name ?: $entityType->code])"
                            :list-route="route('admin.masterdata.records.type_options')"
                            track-by="id"
                            label-by="label"
                            :placeholder="$entityType->name ?: $entityType->code"
                            aria-label="{{ trans('masterdata::app.records.index.switch-type') }}"
                            @select-option="$navigate($event.target.value.url)"
                        />
                    </x-masterdata::picker-wrapper>
                </div>
            </x-slot>
        @endif

        <x-slot:actions>
            @if ($entityType->is_hierarchical)
                <a
                    href="{{ route('admin.masterdata.records.tree', $entityType->code) }}"
                    class="secondary-button"
                >
                    @lang('masterdata::app.hierarchies.tree.open')
                </a>
            @endif

            @if ($topLevelUrl)
                <a
                    href="{{ $topLevelUrl }}"
                    class="secondary-button"
                >
                    @lang('masterdata::app.records.index.top-level')
                </a>
            @endif

            @if ($canCreate)
                <a
                    href="{{ route('admin.masterdata.records.create', $entityType->code) }}"
                    class="primary-button"
                >
                    @lang('masterdata::app.records.index.create-btn')
                </a>
            @endif
        </x-slot>
    </x-admin::layouts.edit-page-header>

    <x-admin::datagrid :src="route('admin.masterdata.records.index', $entityType->code)" />

</x-admin::layouts>

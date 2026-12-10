@php
    use Webkul\MasterDataManagement\Models\CodeListAttributeLink;

    $canSync = bouncer()->hasPermission('masterdata.code_lists.sync');

    $attributeValue = old('attribute_id') ?? $link?->attribute_id;

    $statusVariant = match ($link?->status) {
        CodeListAttributeLink::STATUS_SYNCED => 'success',
        CodeListAttributeLink::STATUS_FAILED => 'danger',
        CodeListAttributeLink::STATUS_QUEUED => 'info',
        default                              => 'neutral',
    };
@endphp

<v-masterdata-attribute-link :initially-linked="{{ $attributeValue ? 'true' : 'false' }}" v-slot="{ linked, setLinked }">
    <x-admin::form.control-group>
        <x-admin::form.control-group.label>
            @lang('masterdata::app.code-lists.attribute-sync.attribute')
        </x-admin::form.control-group.label>

        <x-masterdata::picker-wrapper>
            <x-admin::form.control-group.control
                type="select"
                name="attribute_id"
                async="true"
                :list-route="route('admin.masterdata.code_lists.attribute_options', $codeList->id)"
                :value="$attributeValue ? json_encode($attributeValue) : ''"
                :label="trans('masterdata::app.code-lists.attribute-sync.attribute')"
                :placeholder="trans('masterdata::app.code-lists.attribute-sync.attribute-placeholder')"
                track-by="id"
                label-by="label"
                @select-option="setLinked(true)"
                @remove-option="setLinked(false)"
            />
        </x-masterdata::picker-wrapper>

        <x-masterdata::hint class="mt-1">
            @lang('masterdata::app.help.code-lists.attribute')
        </x-masterdata::hint>

        <x-admin::form.control-group.error control-name="attribute_id" />
    </x-admin::form.control-group>

    <x-admin::form.control-group class="{{ $link ? '' : '!mb-0' }}">
        <x-admin::form.control-group.label>
            @lang('masterdata::app.code-lists.attribute-sync.sync-enabled')
        </x-admin::form.control-group.label>

        <x-admin::form.control-group.control
            type="hidden"
            name="sync_enabled"
            value="0"
        />

        <x-admin::form.control-group.control
            type="switch"
            name="sync_enabled"
            value="1"
            :label="trans('masterdata::app.code-lists.attribute-sync.sync-enabled')"
            :checked="(bool) (old('sync_enabled') ?? $link?->sync_enabled ?? false)"
            ::disabled="! linked"
        />

        <x-masterdata::hint class="mt-1">
            @lang('masterdata::app.help.code-lists.sync-enabled')
        </x-masterdata::hint>
    </x-admin::form.control-group>
</v-masterdata-attribute-link>

@if ($link)
    <x-admin::form.control-group class="!mb-0">
        <x-admin::form.control-group.label>
            @lang('masterdata::app.code-lists.attribute-sync.status')
        </x-admin::form.control-group.label>

        <div class="flex items-center gap-3">
            <x-admin::badge :variant="$statusVariant">
                @lang('masterdata::app.code-lists.attribute-sync.statuses.'.($link->status ?? 'never'))
            </x-admin::badge>

            @if ($canSync && $link->status !== CodeListAttributeLink::STATUS_QUEUED)
                <v-masterdata-sync-now
                    url="{{ route('admin.masterdata.code_lists.sync', $codeList->id) }}"
                    label="{{ trans($link->status === CodeListAttributeLink::STATUS_FAILED ? 'masterdata::app.code-lists.attribute-sync.retry' : 'masterdata::app.code-lists.attribute-sync.sync-now') }}"
                ></v-masterdata-sync-now>
            @endif
        </div>

        @if ($link->last_synced_at)
            <p class="mt-2 text-xs text-gray-600 dark:text-gray-300">
                @if ($link->status === CodeListAttributeLink::STATUS_FAILED)
                    @lang('masterdata::app.code-lists.attribute-sync.last-attempt', ['at' => $link->last_synced_at->format('d M H:i')])
                @else
                    @lang('masterdata::app.code-lists.attribute-sync.last-sync', ['at' => $link->last_synced_at->format('d M H:i'), 'options' => number_format($link->option_count), 'retired' => $link->retired_count])
                @endif
            </p>
        @endif

        @if ($link->status === CodeListAttributeLink::STATUS_FAILED && $link->last_error)
            <p class="mt-1 text-xs text-red-600 dark:text-red-400" v-pre>
                {{ $link->last_error }}
            </p>
        @endif
    </x-admin::form.control-group>
@endif

@pushOnce('scripts')
    <script type="module">
        app.component('v-masterdata-attribute-link', {
            template: '<slot :linked="linked" :set-linked="setLinked"></slot>',

            props: {
                initiallyLinked: { type: Boolean, default: false },
            },

            data() {
                return { linked: this.initiallyLinked };
            },

            methods: {
                setLinked(linked) {
                    this.linked = linked;
                },
            },
        });

        app.component('v-masterdata-sync-now', {
            template: '<button type="button" class="text-xs font-semibold text-primary-700 dark:text-primary-400 hover:underline" :disabled="isSubmitting" @click="queue" v-text="label"></button>',

            props: {
                url: { type: String, required: true },

                label: { type: String, required: true },
            },

            data() {
                return { isSubmitting: false };
            },

            methods: {
                queue() {
                    this.isSubmitting = true;

                    this.$axios.post(this.url)
                        .then((response) => this.$navigate(response.data.redirect_url))
                        .catch((error) => {
                            this.isSubmitting = false;

                            this.$emitter.emit('add-flash', { type: 'error', message: error.response?.data?.message });
                        });
                },
            },
        });
    </script>
@endPushOnce

<x-admin::layouts>
    <x-slot:title>
        @lang('masterdata::app.quality.index.title')
    </x-slot>

    <x-admin::layouts.page-header :title="trans('masterdata::app.quality.index.title')" />

    <p class="mt-3.5 text-sm text-gray-600 dark:text-gray-300">
        @lang('masterdata::app.quality.index.info')
    </p>

    <div class="flex gap-4 mt-3.5 mb-4 pt-2 border-b dark:border-gray-600">
        @foreach (['completeness' => 'summary', 'issues' => 'issues'] as $key => $label)
            <a
                href="{{ route('admin.masterdata.quality.index', ['tab' => $key]) }}"
                class="pb-3.5 px-2.5 text-base font-medium border-b-2 {{ $tab === $key ? 'border-primary-700 text-primary-700 dark:text-primary-400' : 'border-transparent text-gray-600 dark:text-gray-300' }}"
                @if ($tab === $key) aria-current="page" @endif
            >
                @lang('masterdata::app.quality.index.'.$label)
            </a>
        @endforeach
    </div>

    <v-masterdata-quality-grid>
        <x-admin::datagrid :src="route('admin.masterdata.quality.index', ['tab' => $tab])" />
    </v-masterdata-quality-grid>

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-masterdata-quality-grid-template"
        >
            <div @click="onClick">
                <slot></slot>
            </div>
        </script>

        <script type="module">
            app.component('v-masterdata-quality-grid', {
                template: '#v-masterdata-quality-grid-template',

                methods: {
                    onClick(event) {
                        const button = event.target.closest('[data-masterdata-scan]');

                        if (! button) {
                            return;
                        }

                        this.$emitter.emit('open-confirm-modal', {
                            title: @json(trans('masterdata::app.quality.scan.confirm-title')),
                            message: @json(trans('masterdata::app.quality.scan.confirm-message')),
                            agree: () => this.scan(button),
                        });
                    },

                    scan(button) {
                        button.disabled = true;

                        this.$axios.post(button.dataset.masterdataScan)
                            .then((response) => {
                                this.$emitter.emit('add-flash', { type: 'success', message: response.data.message });

                                this.$emitter.emit('share-link-changed');
                            })
                            .catch((error) => {
                                this.$emitter.emit('add-flash', { type: 'error', message: error.response?.data?.message });
                            })
                            .finally(() => button.disabled = false);
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>

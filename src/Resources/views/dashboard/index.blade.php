<x-admin::layouts>
    <x-slot:title>
        @lang('masterdata::app.dashboard.title')
    </x-slot>

    <x-admin::layouts.page-header :title="trans('masterdata::app.dashboard.title')" />

    @if ($entityTypes->isEmpty())
        <div class="mt-3.5 p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
            <x-admin::list.empty-state
                icon="icon-folder"
                :title="trans('masterdata::app.dashboard.empty')"
            />
        </div>
    @else
        <v-masterdata-record-cards :more="{{ $hasMore ? 'true' : 'false' }}">
            <template #cards>
                <div
                    class="contents"
                    v-pre
                >
                    @include('masterdata::dashboard._cards')
                </div>
            </template>
        </v-masterdata-record-cards>
    @endif

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-masterdata-record-cards-template"
        >
            <div class="mt-3.5">
                <div class="flex justify-end mb-4">
                    <input
                        type="search"
                        class="w-full max-w-xs px-3 py-2 text-sm text-gray-600 dark:text-gray-300 bg-white dark:bg-cherry-900 border dark:border-gray-600 rounded-md"
                        maxlength="100"
                        v-model="search"
                        placeholder="@lang('masterdata::app.quality-dashboard.index.search')"
                        aria-label="@lang('masterdata::app.quality-dashboard.index.search')"
                        @input="onSearch"
                    >
                </div>

                <div
                    class="grid gap-4"
                    style="grid-template-columns: repeat(auto-fill, minmax(min(320px, 100%), 1fr))"
                >
                    <slot
                        name="cards"
                        v-if="! replaced"
                    ></slot>

                    <div
                        class="contents"
                        v-for="batch in batches"
                        :key="batch.key"
                        v-html="batch.html"
                    ></div>
                </div>

                <p
                    class="py-3 text-sm text-center text-gray-600 dark:text-gray-300"
                    role="status"
                    v-if="loading"
                >
                    @lang('masterdata::app.quality-dashboard.index.loading')
                </p>

                <p
                    class="py-3 text-sm text-center text-gray-600 dark:text-gray-300"
                    v-else-if="failed"
                >
                    @lang('masterdata::app.quality-dashboard.index.load-failed')

                    <button
                        type="button"
                        class="secondary-button"
                        @click="load"
                    >
                        @lang('masterdata::app.quality-dashboard.index.retry')
                    </button>
                </p>

                <p
                    class="py-3 text-sm text-center text-gray-600 dark:text-gray-300"
                    v-else-if="replaced && ! batches.length"
                >
                    @lang('masterdata::app.quality-dashboard.index.no-match')
                </p>

                <div
                    ref="end"
                    style="height: 1px"
                ></div>
            </div>
        </script>

        <script type="module">
            app.component('v-masterdata-record-cards', {
                template: '#v-masterdata-record-cards-template',

                props: {
                    more: { type: Boolean, required: true },
                },

                data() {
                    return {
                        search: '',
                        term: '',
                        replaced: false,
                        batches: [],
                        page: 1,
                        hasMore: this.more,
                        loading: false,
                        failed: false,
                    };
                },

                created() {
                    this.cardsRequest = 0;
                },

                mounted() {
                    this.observer = new IntersectionObserver(([entry]) => {
                        if (entry.isIntersecting && this.hasMore && ! this.loading && ! this.failed) {
                            this.page++;

                            this.load();
                        }
                    }, { rootMargin: '200px' });

                    this.observer.observe(this.$refs.end);
                },

                beforeUnmount() {
                    clearTimeout(this.searchTimer);

                    this.cardsAbort?.abort();

                    this.observer?.disconnect();
                },

                methods: {
                    onSearch() {
                        clearTimeout(this.searchTimer);

                        this.searchTimer = setTimeout(() => {
                            const term = this.search.trim();

                            if (term === this.term) {
                                return;
                            }

                            this.term = term;
                            this.replaced = true;
                            this.batches = [];
                            this.page = 1;
                            this.hasMore = false;

                            this.load();
                        }, 300);
                    },

                    load() {
                        const request = ++this.cardsRequest;

                        this.cardsAbort?.abort();
                        this.cardsAbort = new AbortController();

                        this.loading = true;
                        this.failed = false;

                        this.$axios.get(@json(route('admin.masterdata.dashboard.cards')), {
                            params: { page: this.page, search: this.term },
                            signal: this.cardsAbort.signal,
                        })
                            .then(({ data }) => {
                                if (request !== this.cardsRequest) {
                                    return;
                                }

                                if (data.html) {
                                    this.batches.push({ key: request, html: data.html });
                                }

                                this.hasMore = data.has_more;
                                this.loading = false;

                                this.$nextTick(() => {
                                    this.observer.unobserve(this.$refs.end);
                                    this.observer.observe(this.$refs.end);
                                });
                            })
                            .catch(() => {
                                if (request !== this.cardsRequest) {
                                    return;
                                }

                                this.loading = false;
                                this.failed = true;
                            });
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>

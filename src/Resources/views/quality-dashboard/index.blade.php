@use('Webkul\MasterDataManagement\Enums\WorkloadAgeBucket')

<x-admin::layouts>
    <x-slot:title>
        @lang('masterdata::app.quality-dashboard.index.title')
    </x-slot>

    <x-admin::layouts.page-header :title="trans('masterdata::app.quality-dashboard.index.title')" />

    <p class="mt-3.5 text-sm text-gray-600 dark:text-gray-300">
        @lang('masterdata::app.quality-dashboard.index.info')
    </p>

    @if ($selected === null)
        <div class="mt-3.5 p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
            <x-admin::list.empty-state :title="trans('masterdata::app.quality-dashboard.index.empty')" />
        </div>
    @else
        <v-masterdata-quality-dashboard
            :type-id="{{ (int) $selected?->id }}"
            :days="{{ $range->value }}"
            :more="{{ $hasMore ? 'true' : 'false' }}"
        >
            <template #cards>
                <div
                    class="contents"
                    v-pre
                >
                    @include('masterdata::quality-dashboard._cards')
                </div>
            </template>

            <template #trend>
                <div v-pre>
                    @include('masterdata::quality-dashboard._trend')
                </div>
            </template>
        </v-masterdata-quality-dashboard>
    @endif

    <div class="mt-6 p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
        <p class="mb-4 text-base text-gray-800 dark:text-white font-semibold">
            @lang('masterdata::app.quality-dashboard.index.workload')
        </p>

        @if ($workload === [])
            <x-admin::list.empty-state :title="trans('masterdata::app.quality-dashboard.workload.empty')" />
        @else
            <div class="overflow-x-auto">
                <x-admin::table>
                    <x-admin::table.thead class="text-sm font-medium dark:bg-gray-800">
                        <x-admin::table.thead.tr>
                            <x-admin::table.th>@lang('masterdata::app.quality-dashboard.workload.steward')</x-admin::table.th>
                            <x-admin::table.th>@lang('masterdata::app.quality-dashboard.workload.change-requests')</x-admin::table.th>
                            <x-admin::table.th>@lang('masterdata::app.quality-dashboard.workload.match-candidates')</x-admin::table.th>

                            @foreach (WorkloadAgeBucket::cases() as $bucket)
                                <x-admin::table.th>{{ $bucket->label() }}</x-admin::table.th>
                            @endforeach
                        </x-admin::table.thead.tr>
                    </x-admin::table.thead>

                    <x-admin::table.tbody>
                        @foreach ($workload as $row)
                            <x-admin::table.tbody.tr>
                                <x-admin::table.td v-pre>
                                    {{ $row['steward_name'] ?? trans('masterdata::app.quality-dashboard.workload.unassigned') }}
                                </x-admin::table.td>

                                <x-admin::table.td>{{ $row['change_requests'] }}</x-admin::table.td>

                                <x-admin::table.td>{{ $row['match_candidates'] }}</x-admin::table.td>

                                @foreach (WorkloadAgeBucket::cases() as $bucket)
                                    <x-admin::table.td>
                                        <x-admin::badge :variant="$bucket === WorkloadAgeBucket::Older && $row['buckets'][$bucket->value] > 0 ? 'danger' : 'neutral'">
                                            {{ $row['buckets'][$bucket->value] }}
                                        </x-admin::badge>
                                    </x-admin::table.td>
                                @endforeach
                            </x-admin::table.tbody.tr>
                        @endforeach
                    </x-admin::table.tbody>
                </x-admin::table>
            </div>
        @endif
    </div>

    @pushOnce('scripts')
        <script
            type="text/x-template"
            id="v-masterdata-quality-dashboard-template"
        >
            <div @click="onClick">
                <div class="mt-6 p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                        <p class="text-base text-gray-800 dark:text-white font-semibold">
                            @lang('masterdata::app.quality-dashboard.index.scorecards')
                        </p>

                        <input
                            type="search"
                            class="w-full max-w-xs px-3 py-2 text-sm text-gray-600 dark:text-gray-300 bg-white dark:bg-cherry-800 border dark:border-gray-600 rounded-md"
                            maxlength="100"
                            v-model="search"
                            placeholder="@lang('masterdata::app.quality-dashboard.index.search')"
                            aria-label="@lang('masterdata::app.quality-dashboard.index.search')"
                            @input="onSearch"
                        >
                    </div>

                    <div
                        class="max-h-[520px] overflow-y-auto p-1"
                        ref="box"
                        @scroll.passive="onScroll"
                    >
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
                    </div>
                </div>

                <div :class="{ 'opacity-50 pointer-events-none': trendLoading }">
                    <slot
                        name="trend"
                        v-if="trendHtml === null"
                    ></slot>

                    <div
                        v-else
                        v-html="trendHtml"
                    ></div>
                </div>
            </div>
        </script>

        <script type="module">
            app.component('v-masterdata-quality-dashboard', {
                template: '#v-masterdata-quality-dashboard-template',

                props: {
                    typeId: { type: Number, required: true },
                    days: { type: Number, required: true },
                    more: { type: Boolean, required: true },
                },

                data() {
                    return {
                        selectedId: this.typeId,
                        range: this.days,
                        search: '',
                        term: '',
                        replaced: false,
                        batches: [],
                        page: 1,
                        hasMore: this.more,
                        loading: false,
                        failed: false,
                        trendHtml: null,
                        trendLoading: false,
                    };
                },

                created() {
                    this.cardsRequest = 0;
                    this.trendRequest = 0;
                },

                beforeUnmount() {
                    clearTimeout(this.searchTimer);

                    this.cardsAbort?.abort();
                },

                methods: {
                    onScroll() {
                        const box = this.$refs.box;

                        if (this.hasMore && ! this.loading && ! this.failed && box.scrollTop + box.clientHeight >= box.scrollHeight - 200) {
                            this.page++;

                            this.load();
                        }
                    },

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
                            this.$refs.box.scrollTop = 0;

                            this.load();
                        }, 300);
                    },

                    load() {
                        const request = ++this.cardsRequest;

                        this.cardsAbort?.abort();
                        this.cardsAbort = new AbortController();

                        this.loading = true;
                        this.failed = false;

                        this.$axios.get(@json(route('admin.masterdata.quality_dashboard.cards')), {
                            params: { page: this.page, search: this.term, entity_type: this.selectedId, days: this.range },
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
                            })
                            .catch(() => {
                                if (request !== this.cardsRequest) {
                                    return;
                                }

                                this.loading = false;
                                this.failed = true;
                            });
                    },

                    onClick(event) {
                        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                            return;
                        }

                        const card = event.target.closest('[data-masterdata-type]');

                        const range = event.target.closest('[data-masterdata-days]');

                        if (! card && ! range) {
                            return;
                        }

                        event.preventDefault();

                        if (card) {
                            this.$el.querySelectorAll('[data-masterdata-type]').forEach((node) => node.classList.toggle('!border-primary-600', node === card));

                            this.selectedId = Number(card.dataset.masterdataType);
                        } else {
                            this.range = Number(range.dataset.masterdataDays);
                        }

                        this.loadTrend((card || range).href);
                    },

                    loadTrend(pageUrl) {
                        const request = ++this.trendRequest;

                        const params = { entity_type: this.selectedId, days: this.range };

                        this.trendLoading = true;

                        this.$axios.get(@json(route('admin.masterdata.quality_dashboard.trend')), { params })
                            .then(({ data }) => {
                                if (request !== this.trendRequest) {
                                    return;
                                }

                                this.trendHtml = data.html;
                                this.trendLoading = false;

                                const url = new URL(pageUrl);

                                url.search = new URLSearchParams(params).toString();

                                window.history.replaceState(window.history.state, '', url);
                            })
                            .catch((error) => {
                                if (request !== this.trendRequest) {
                                    return;
                                }

                                this.trendLoading = false;

                                this.$emitter.emit('add-flash', {
                                    type: 'error',
                                    message: error.response?.data?.message || @json(trans('masterdata::app.quality-dashboard.index.load-failed')),
                                });
                            });
                    },
                },
            });
        </script>
    @endPushOnce
</x-admin::layouts>

@php
    $sides = collect([
        ['id' => \Webkul\MasterDataManagement\Services\SurvivorshipResolver::SURVIVOR, 'label' => trans('masterdata::app.records.merge.keep-survivor')],
        ['id' => \Webkul\MasterDataManagement\Services\SurvivorshipResolver::MERGED, 'label' => trans('masterdata::app.records.merge.keep-merged')],
    ]);
@endphp

<x-admin::layouts>
    <x-slot:title>
        {{ trans('masterdata::app.records.merge.title', ['code' => $survivor->code]) }}
    </x-slot>

    <x-admin::layouts.edit-page-header
        :title="\Webkul\MasterDataManagement\Support\VueText::inert(trans('masterdata::app.records.merge.title', ['code' => $survivor->code]))"
        :back-url="route('admin.masterdata.records.edit', $survivor->uuid)"
        :back-label="trans('admin::app.account.edit.back-btn')"
        :sticky="false"
    />

    @include('masterdata::partials.live-result')

    <v-masterdata-live-result form-id="record-merge-compare-form">
    <div class="mt-3.5 p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
        <p class="mb-4 text-sm text-gray-600 dark:text-gray-300" v-pre>
            {{ trans('masterdata::app.records.merge.info', ['code' => $survivor->code]) }}
        </p>

        <x-admin::form
            id="record-merge-compare-form"
            method="GET"
            :action="route('admin.masterdata.records.merge.create', $survivor->uuid)"
            @submit="(values, { evt }) => $emitter.emit('masterdata-live-submit', evt.target)"
        >
            <x-admin::form.control-group>
                <x-admin::form.control-group.label class="required">
                    @lang('masterdata::app.records.merge.duplicate')
                </x-admin::form.control-group.label>

                <x-masterdata::picker-wrapper>
                    <x-admin::form.control-group.control
                        type="select"
                        name="with"
                        rules="required"
                        :value="$merged?->uuid"
                        :label="trans('masterdata::app.records.merge.duplicate')"
                        :placeholder="trans('masterdata::app.records.merge.select-duplicate')"
                        async="true"
                        :list-route="route('admin.masterdata.records.merge.options', $survivor->uuid)"
                        track-by="id"
                        label-by="label"
                    />
                </x-masterdata::picker-wrapper>

                <x-masterdata::hint class="mt-1">
                    @lang('masterdata::app.help.records.merge-duplicate')
                </x-masterdata::hint>

                <x-admin::form.control-group.error control-name="with" />
            </x-admin::form.control-group>

            <button
                type="submit"
                class="secondary-button"
            >
                @lang('masterdata::app.records.merge.compare')
            </button>
        </x-admin::form>
    </div>

    <template v-slot:result>
    @fragment('result')
    @if ($merged !== null)
        <div class="flex justify-end mt-3.5">
            <button
                type="submit"
                form="record-merge-form"
                class="primary-button"
            >
                @lang('masterdata::app.records.merge.submit')
            </button>
        </div>

        <x-admin::form
            id="record-merge-form"
            :action="route('admin.masterdata.records.merge.store', $survivor->uuid)"
            ajax="true"
            :track-dirty="false"
        >
            <x-admin::form.control-group.control type="hidden" name="merged" :value="$merged->uuid" />
            <x-admin::form.control-group.control type="hidden" name="survivor_revision" :value="$survivor->revision" />
            <x-admin::form.control-group.control type="hidden" name="merged_revision" :value="$merged->revision" />

            <div class="mt-3.5 p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
                <p class="mb-4 text-sm text-gray-600 dark:text-gray-300" v-pre>
                    {{ trans('masterdata::app.records.merge.moves-info', ['survivor' => $survivor->code, 'merged' => $merged->code]) }}
                </p>

                <x-admin::form.control-group.error control-name="merged" />

                @if ($preview === [])
                    <x-admin::list.empty-state :title="trans('masterdata::app.records.merge.no-values')" />
                @else
                    <x-admin::table>
                        <x-admin::table.thead v-pre class="text-sm font-medium dark:bg-gray-800">
                            <x-admin::table.thead.tr>
                                <x-admin::table.th>@lang('masterdata::app.records.merge.field')</x-admin::table.th>
                                <x-admin::table.th>{{ trans('masterdata::app.records.merge.survivor-value', ['code' => $survivor->code]) }}</x-admin::table.th>
                                <x-admin::table.th>{{ trans('masterdata::app.records.merge.merged-value', ['code' => $merged->code]) }}</x-admin::table.th>
                                <x-admin::table.th>@lang('masterdata::app.records.merge.keep')</x-admin::table.th>
                            </x-admin::table.thead.tr>
                        </x-admin::table.thead>

                        <x-admin::table.tbody>
                            @foreach ($preview as $code => $row)
                                <x-admin::table.tbody.tr>
                                    <x-admin::table.td v-pre>{{ $fieldLabels[$code] ?? $code }}</x-admin::table.td>
                                    <x-admin::table.td v-pre class="!whitespace-normal">{{ $row['survivor'] }}</x-admin::table.td>
                                    <x-admin::table.td v-pre class="!whitespace-normal">{{ $row['merged'] }}</x-admin::table.td>
                                    <x-admin::table.td class="min-w-[220px]">
                                        <x-admin::form.control-group class="!mb-0">
                                            <x-admin::form.control-group.control
                                                type="select"
                                                :name="'choices['.$code.']'"
                                                :value="$row['suggested']"
                                                :label="trans('masterdata::app.records.merge.keep')"
                                                :options="json_encode($sides)"
                                                track-by="id"
                                                label-by="label"
                                            />
                                        </x-admin::form.control-group>
                                    </x-admin::table.td>
                                </x-admin::table.tbody.tr>
                            @endforeach
                        </x-admin::table.tbody>
                    </x-admin::table>
                @endif
            </div>
        </x-admin::form>
    @endif
    @endfragment
    </template>
    </v-masterdata-live-result>
</x-admin::layouts>

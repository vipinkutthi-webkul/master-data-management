@pushOnce('scripts')
    <script type="text/x-template" id="v-mdm-reference-fields-template">
        <span ref="anchor" class="hidden"></span>

        <Teleport :to="target || 'body'" :disabled="! floating || ! target">
            <div
                v-if="isReference"
                :class="floating && target ? 'p-4 mt-2 bg-white dark:bg-cherry-900 box-shadow rounded' : ''"
            >
                <p v-if="floating && target" class="mb-4 text-base text-gray-800 dark:text-white font-semibold">
                    @lang('masterdata::app.attribute-type.settings')
                </p>

                <x-admin::form.control-group>
                    <x-admin::form.control-group.label
                        class="required"
                        :title="trans('masterdata::app.attribute-type.entity-type-hint')"
                    >
                        @lang('masterdata::app.attribute-type.entity-type')

                        <span class="icon-information text-base align-middle cursor-help"></span>
                    </x-admin::form.control-group.label>

                    <x-masterdata::picker-wrapper>
                        <x-admin::form.control-group.control
                            type="select"
                            id="master_data_entity_type"
                            class="cursor-pointer"
                            name="master_data_entity_type"
                            rules="required"
                            v-model="entityType"
                            :label="trans('masterdata::app.attribute-type.entity-type')"
                            async="true"
                            :list-route="route('admin.masterdata.option_lists.entity_types', ['for' => 'catalog'])"
                            track-by="id"
                            label-by="label"
                            :placeholder="trans('masterdata::app.attribute-type.select-entity-type')"
                        />
                    </x-masterdata::picker-wrapper>

                    <input type="hidden" name="master_data_entity_type_id" :value="entityTypeId">

                    <x-admin::form.control-group.error control-name="master_data_entity_type" />
                </x-admin::form.control-group>

                <x-admin::form.control-group>
                    <x-admin::form.control-group.label
                        class="required"
                        :title="trans('masterdata::app.attribute-type.locked-hint')"
                    >
                        @lang('masterdata::app.attribute-type.selection')

                        <span class="icon-information text-base align-middle cursor-help"></span>
                    </x-admin::form.control-group.label>

                    <div class="flex gap-6 items-center">
                        <div class="flex gap-1.5 items-center">
                            <x-admin::form.control-group.control
                                type="radio"
                                id="master_data_selection_single"
                                name="master_data_selection"
                                value="single"
                                v-model="selection"
                                for="master_data_selection_single"
                            />

                            <label for="master_data_selection_single" class="text-sm text-gray-600 dark:text-gray-300 cursor-pointer">
                                @lang('masterdata::app.attribute-type.selection-single')
                            </label>
                        </div>

                        <div class="flex gap-1.5 items-center">
                            <x-admin::form.control-group.control
                                type="radio"
                                id="master_data_selection_multiple"
                                name="master_data_selection"
                                value="multiple"
                                v-model="selection"
                                for="master_data_selection_multiple"
                            />

                            <label for="master_data_selection_multiple" class="text-sm text-gray-600 dark:text-gray-300 cursor-pointer">
                                @lang('masterdata::app.attribute-type.selection-multiple')
                            </label>
                        </div>
                    </div>
                </x-admin::form.control-group>
            </div>
        </Teleport>
    </script>

    <script type="module">
        app.component('v-mdm-reference-fields', {
            template: '#v-mdm-reference-fields-template',

            props: {
                selectedType: { type: String, default: '' },
                floating: { type: Boolean, default: false },
            },

            data() {
                return {
                    target: null,
                    entityType: '',
                    selection: 'single',
                };
            },

            computed: {
                entityTypeId() {
                    try {
                        const parsed = typeof this.entityType === 'string' ? JSON.parse(this.entityType) : this.entityType;

                        return parsed?.id ?? '';
                    } catch (error) {
                        return this.entityType ?? '';
                    }
                },

                isReference() {
                    return this.selectedType === 'master_data_reference';
                },
            },

            mounted() {
                this.target = this.$refs.anchor?.nextElementSibling ?? null;
            },
        });
    </script>
@endPushOnce

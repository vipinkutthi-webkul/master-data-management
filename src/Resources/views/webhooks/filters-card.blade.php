<div class="p-4 bg-white dark:bg-cherry-900 rounded box-shadow">
    <x-admin::heading
        class="mb-4"
        :title="trans('masterdata::app.webhooks.card.title')"
        :subtitle="trans('masterdata::app.webhooks.card.info')"
    />

    <x-admin::form.control-group.control
        type="hidden"
        name="masterdata_webhook[present]"
        value="1"
    />

    <x-admin::form.control-group>
        <x-admin::form.control-group.label>
            @lang('masterdata::app.webhooks.card.entity-types')
        </x-admin::form.control-group.label>

        <x-masterdata::picker-wrapper>
            <x-admin::form.control-group.control
                type="multiselect"
                name="masterdata_webhook[entity_types]"
                :value="json_encode($selectedEntityTypes)"
                :label="trans('masterdata::app.webhooks.card.entity-types')"
                :placeholder="trans('masterdata::app.webhooks.card.all-entity-types')"
                async="true"
                :list-route="route('admin.masterdata.option_lists.entity_types', ['for' => 'webhooks'])"
                track-by="id"
                label-by="label"
            />
        </x-masterdata::picker-wrapper>

        <x-admin::form.control-group.error control-name="masterdata_webhook.entity_types" />
    </x-admin::form.control-group>

    <x-admin::form.control-group class="!mb-0">
        <x-admin::form.control-group.label>
            @lang('masterdata::app.webhooks.card.ignore-source-systems')
        </x-admin::form.control-group.label>

        <x-masterdata::picker-wrapper>
            <x-admin::form.control-group.control
                type="multiselect"
                name="masterdata_webhook[ignore_source_systems]"
                :value="json_encode($selectedSourceSystems)"
                :label="trans('masterdata::app.webhooks.card.ignore-source-systems')"
                :placeholder="trans('masterdata::app.webhooks.card.no-source-systems')"
                async="true"
                :list-route="route('admin.masterdata.option_lists.source_codes')"
                track-by="code"
                label-by="label"
            />
        </x-masterdata::picker-wrapper>

        <x-admin::form.control-group.error control-name="masterdata_webhook.ignore_source_systems" />

        <x-masterdata::hint class="mt-1">
            @lang('masterdata::app.webhooks.card.ignore-source-systems-hint')
        </x-masterdata::hint>
    </x-admin::form.control-group>
</div>

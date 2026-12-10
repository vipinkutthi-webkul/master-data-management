@php
    use Webkul\MasterDataManagement\Models\AttributeMasterDataReference;
    use Webkul\MasterDataManagement\Repositories\EntityTypeRepository;

    $reference = $attribute->type === AttributeMasterDataReference::ATTRIBUTE_TYPE
        ? AttributeMasterDataReference::query()->where('attribute_id', $attribute->id)->first()
        : null;

    $entityTypeName = $reference
        ? (resolve(EntityTypeRepository::class)->namesByIds([(int) $reference->entity_type_id])[(int) $reference->entity_type_id] ?? '')
        : '';
@endphp

@if ($reference)
    <x-admin::accordion :title="trans('masterdata::app.attribute-type.settings')">
        <x-slot:content>
            <dl class="flex flex-col gap-3 text-sm text-gray-800 dark:text-white" v-pre>
                <div>
                    <dt class="text-xs text-gray-500 dark:text-gray-400">@lang('masterdata::app.attribute-type.entity-type')</dt>
                    <dd class="font-semibold">{{ $entityTypeName }}</dd>
                </div>

                <div>
                    <dt class="text-xs text-gray-500 dark:text-gray-400">@lang('masterdata::app.attribute-type.selection')</dt>
                    <dd class="font-semibold">
                        @lang('masterdata::app.attribute-type.selection-'.($reference->multiple ? 'multiple' : 'single'))
                    </dd>
                </div>
            </dl>

            <x-masterdata::hint class="mt-4">
                @lang('masterdata::app.attribute-type.locked-hint')
            </x-masterdata::hint>
        </x-slot>
    </x-admin::accordion>
@endif

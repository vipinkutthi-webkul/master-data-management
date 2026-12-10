<div {{ $attributes->class('mdm-picker') }}>
    {{ $slot }}
</div>

@pushOnce('styles', 'mdm-picker')
    <style>
        .mdm-picker .multiselect__content-wrapper {
            max-height: 20rem !important;
            overflow-x: hidden;
        }
    </style>
@endPushOnce

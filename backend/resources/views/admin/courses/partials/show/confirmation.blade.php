<x-filament::modal id="courseStudioConfirmation" width="sm" icon="heroicon-o-exclamation-triangle" icon-color="warning" :close-by-clicking-away="false">
    <x-slot name="heading"><span data-confirm-heading></span></x-slot>
    <x-slot name="description"><span data-confirm-description></span></x-slot>
    <x-slot name="footerActions">
        <x-filament::button color="gray" data-confirm-cancel>إلغاء</x-filament::button>
        <x-filament::button color="danger" data-confirm-accept></x-filament::button>
    </x-slot>
</x-filament::modal>

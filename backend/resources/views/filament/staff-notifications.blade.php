@if(app(\App\Auth\AdminPermissionMatrix::class)->isAdministrator(auth('web')->user()))
    @php($inbox = app(\App\Services\AdminHeaderNotificationService::class)->for(auth('web')->user()))
    <x-filament::dropdown placement="bottom-end">
        <x-slot name="trigger">
            <x-filament::icon-button icon="heroicon-o-bell" color="gray" label="الإشعارات" :badge="$inbox['unread_count'] ?: null" />
        </x-slot>
        <x-filament::dropdown.list>
            @forelse($inbox['items'] as $notification)
                <x-filament::dropdown.list.item tag="a" :href="$notification['url']">{{ $notification['label'] }}</x-filament::dropdown.list.item>
            @empty
                <p role="status">لا توجد إشعارات جديدة</p>
            @endforelse
        </x-filament::dropdown.list>
    </x-filament::dropdown>
@endif
<form method="post" action="{{ route('logout') }}" id="logoutForm">
    @csrf
    <x-filament::button type="submit" color="gray" icon="heroicon-o-arrow-right-on-rectangle">تسجيل الخروج</x-filament::button>
</form>

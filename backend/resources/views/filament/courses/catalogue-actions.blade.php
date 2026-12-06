@php($record = $getRecord())
<div>
    @unless($record['archived'])
        <x-filament::link :href="route('admin.courses.show', $record['studio_id'])">فتح الاستوديو</x-filament::link>
    @endunless
    @if(app(\App\Auth\AdminPermissionMatrix::class)->isAdministrator(auth('web')->user()))
        @if($record['archived'])
            <form method="post" action="{{ route('admin.courses.restore', $record['id']) }}">
                @csrf
                <x-filament::button type="submit" color="gray">استعادة كمسودة</x-filament::button>
            </form>
        @elseif($record['hidden'])
            <x-filament::badge color="gray">مخفي</x-filament::badge>
        @else
            <x-filament::modal :heading="$record['published'] ? 'إخفاء الكورس' : 'أرشفة المسودة'">
                <x-slot name="trigger">
                    <x-filament::button color="gray" data-archive-form="deleteForm{{ $record['id'] }}">{{ $record['published'] ? 'إخفاء' : 'أرشفة' }}</x-filament::button>
                </x-slot>
                <p>{{ $record['published'] ? 'سيتوقف ظهوره والشراء الجديد ويستمر الطلاب الحاليون في فتح ما اشتروه' : 'ستُنقل المسودة غير المنشورة إلى الأرشيف ويمكنك استعادتها لاحقًا' }}</p>
                <x-slot name="footer">
                    <x-filament::button class="btn-cancel" color="gray" autofocus x-on:click="close()">إلغاء</x-filament::button>
                    <form method="post" id="deleteForm{{ $record['id'] }}" action="{{ route('admin.courses.destroy', $record['id']) }}">
                        @method('DELETE')
                        @csrf
                        <input type="hidden" name="authoring_version" value="{{ $record['version'] }}">
                        <x-filament::button type="submit" class="btn-confirm" color="danger">{{ $record['published'] ? 'إخفاء الكورس' : 'نقل إلى الأرشيف' }}</x-filament::button>
                    </form>
                </x-slot>
            </x-filament::modal>
        @endif
    @endif
</div>

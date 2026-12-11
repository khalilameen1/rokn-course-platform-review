<section class="course-outline" aria-labelledby="courseOutlineTitle" data-native-course-outline data-outline-revision="{{ $revision }}">
    @php($editable = $this->course->allowsContentEditing())
    <div class="course-outline__header">
        <h2 id="courseOutlineTitle">محتوى الكورس</h2>
        @if($editable)
            <x-filament::button type="button" icon="heroicon-o-plus" wire:click="mountAction('module')">وحدة جديدة</x-filament::button>
        @endif
    </div>
    <div wire:key="outline-order-{{ $courseId }}-{{ $sortAttempt }}" @if($editable) wire:sort="moveModule" @endif>
        @forelse($this->outline as $module)
            <x-filament::section collapsible :heading="$module['title']" :key="'course-module-'.$module['id']"
                wire:key="course-module-{{ $module['id'] }}" :data-course-module-id="$module['id']"
                :data-module-title="$module['title']" :wire:sort:item="$module['id']">
                @if($editable)
                    <div class="fi-ac">
                        <x-filament::icon-button wire:sort:handle icon="heroicon-o-arrows-up-down" label="ترتيب الوحدة" />
                        <x-filament::button type="button" color="gray" wire:click="mountAction('module', {id: {{ $module['id'] }}})">تعديل الوحدة</x-filament::button>
                        <x-filament::icon-button icon="heroicon-o-trash" color="danger" label="حذف الوحدة" wire:click="mountAction('deleteItem', {module: {{ $module['id'] }}})" />
                    </div>
                @endif
                <div @if($editable) wire:sort="moveSection" wire:sort:group="course-sections" wire:sort:group-id="{{ $module['id'] }}" @endif>
                    @foreach($module['sections'] as $item)
                        <div wire:key="course-section-{{ $item['id'] }}" wire:sort:item="{{ $item['id'] }}" class="outline-item" data-section-type="{{ $item['type'] }}">
                            @if($editable)
                                <x-filament::icon-button wire:sort:handle icon="heroicon-o-arrows-up-down" label="ترتيب العنصر" />
                            @endif
                            <div class="outline-item__copy"><strong>{{ $item['title'] }}</strong><small>{{ $item['row_label'] }}</small></div>
                            @if($editable)
                                <x-filament::icon-button icon="heroicon-o-pencil-square" label="تعديل {{ $item['title'] }}" wire:click="mountAction('{{ $item['type'] === 'project' ? 'project' : 'reel' }}', {id: {{ $item['id'] }}})" />
                                <x-filament::icon-button icon="heroicon-o-trash" color="danger" label="حذف {{ $item['title'] }}" wire:click="mountAction('deleteItem', {section: {{ $item['id'] }}})" />
                            @endif
                        </div>
                    @endforeach
                </div>
                @if($editable)
                    <div class="fi-ac">
                        <x-filament::button type="button" wire:click="mountAction('reel', {module: {{ $module['id'] }}})" icon="heroicon-o-plus">إضافة ريل</x-filament::button>
                        <x-filament::button type="button" color="gray" data-reel-queue-open :data-module-id="$module['id']" icon="heroicon-o-arrow-up-tray">رفع عدة مقاطع</x-filament::button>
                        @unless(collect($module['sections'])->contains('type', 'project'))
                            <x-filament::button type="button" color="gray" wire:click="mountAction('project', {module: {{ $module['id'] }}})">إضافة مشروع عبور</x-filament::button>
                        @endunless
                    </div>
                @endif
            </x-filament::section>
        @empty
            <p>لا توجد وحدات بعد</p>
        @endforelse
    </div>
    <x-filament-actions::modals />
</section>

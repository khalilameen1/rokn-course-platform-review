<x-filament-panels::page>
    @include('filament.staff-flash')
    <x-filament::section>
        <form method="GET" action="{{ $this::getUrl() }}" class="fi-sc-form">
            <label for="courseSearch">البحث في الكورسات</label>
            <x-filament::input.wrapper><x-filament::input type="search" name="search" id="courseSearch" maxlength="120" :value="$filters['search'] ?? ''" /></x-filament::input.wrapper>
            <label for="classificationFilter">التصنيف</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="classificationFilter" name="classification_id" onchange="this.form.requestSubmit()">
                    <option value="">جميع التصنيفات</option>
                    @foreach($this->catalogue($this->getPage())['classificationOptions'] as $option)
                        <option value="{{ $option->id }}" @selected((string) ($filters['classification_id'] ?? '') === (string) $option->id)>{{ $option->name_ar }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @if($this->administrator())
                <label for="courseState">الحالة</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="courseState" name="state" onchange="this.form.requestSubmit()">
                        @foreach(['active' => 'الكورسات الحالية', 'archived' => 'الأرشيف', 'all' => 'الكل'] as $state => $label)
                            <option value="{{ $state }}" @selected(($filters['state'] ?? 'active') === $state)>{{ $label }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            @endif
            <x-filament::button type="submit">بحث</x-filament::button>
            @if($filters)<x-filament::link :href="$this::getUrl()">إعادة تعيين</x-filament::link>@endif
        </form>
    </x-filament::section>
    {{ $this->table }}
</x-filament-panels::page>

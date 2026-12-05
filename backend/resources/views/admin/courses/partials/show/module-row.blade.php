<article class="outline-module" data-module-id="{{ $module['id'] }}">
    <header class="outline-module__header">
        @if($editable)<button type="button" class="outline-module__drag studio-authoring-control" aria-label="اسحب لترتيب الوحدة"><i class="fa fa-bars" aria-hidden="true"></i></button>@endif
        <button type="button" class="outline-module__toggle" aria-expanded="true" aria-controls="module-{{ $module['id'] }}-content"><span class="outline-module__number">{{ $position }}</span><span class="outline-module__name"><small>الوحدة {{ $position }}</small><strong>{{ $module['title'] ?: 'وحدة بلا عنوان' }}</strong></span><span class="outline-module__count">{{ count($module['sections']) }} عناصر</span><i class="fa fa-chevron-up" aria-hidden="true"></i></button>
        @if($editable)<button type="button" data-inline-module-edit data-module-id="{{ $module['id'] }}" class="outline-module__edit studio-authoring-control" aria-label="تعديل الوحدة"><i class="fa fa-pencil" aria-hidden="true"></i></button>@endif
    </header>
    <div class="outline-module__content studio-sortable-sections" id="module-{{ $module['id'] }}-content" data-module-id="{{ $module['id'] }}">
        @foreach($module['sections'] as $section)
            @if($editable)
                <button type="button" class="outline-item-insert studio-authoring-control" data-inline-editor-open="lesson" data-module-id="{{ $module['id'] }}" data-insert-order="{{ $loop->iteration }}" aria-label="إضافة مقطع هنا"><i class="fa fa-plus" aria-hidden="true"></i><span>مقطع هنا</span></button>
            @endif
            @include('admin.courses.partials.show.section-row', ['section' => $section, 'editable' => $editable])
        @endforeach
        @if($editable)<div class="outline-item-actions studio-authoring-control" data-module-actions="{{ $module['id'] }}">
            <button type="button" data-reel-queue-open data-module-id="{{ $module['id'] }}"><i class="fa fa-upload" aria-hidden="true"></i> رفع عدة مقاطع</button>
            @include('admin.courses.partials.project-action', ['moduleId' => $module['id'], 'hasProject' => in_array('project', array_column($module['sections'], 'type'), true)])
        </div>@endif
    </div>
</article>

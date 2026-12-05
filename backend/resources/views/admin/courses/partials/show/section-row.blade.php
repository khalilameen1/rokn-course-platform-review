@php
    [$kind, $icon] = match ($section['type']) {
        'lesson' => ['lesson', 'fa-play-circle'],
        'project' => ['project', 'fa-briefcase'],
        default => ['other', 'fa-file-o'],
    };
@endphp
<div class="outline-item" data-section-id="{{ $section['id'] }}" data-section-type="{{ $section['type'] }}">
    @if($editable && $section['type'] === 'lesson')<button type="button" class="outline-item__drag studio-authoring-control" aria-label="اسحب لترتيب المقطع"><i class="fa fa-ellipsis-v" aria-hidden="true"></i></button>@endif
    <span class="outline-item__icon outline-item__icon--{{ $kind }}"><i class="fa {{ $icon }}" aria-hidden="true"></i></span>
    <span class="outline-item__copy"><strong>{{ $section['title'] }}</strong><small>{{ $section['row_label'] }}</small></span>
    @if($editable)<button type="button" data-inline-section-edit="{{ $section['id'] }}" class="outline-item__edit studio-authoring-control"><i class="fa fa-pencil" aria-hidden="true"></i><span>تعديل</span></button>@endif
</div>

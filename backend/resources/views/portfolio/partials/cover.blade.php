@php($cover = $project['cover'])
<a class="cover" href="{{ $project['url'] ?? '#' }}" aria-label="{{ $project['title'] }}">
    @if($cover['file_type'] === 'image')
        <img src="{{ $cover['cover_url'] ?? $cover['image_url'] }}" alt="{{ ($cover['caption'] ?? null) ?: $project['title'] }}" @if($cover['width'] && $cover['height']) width="{{ $cover['width'] }}" height="{{ $cover['height'] }}" @endif loading="{{ ($eager ?? false) ? 'eager' : 'lazy' }}" decoding="async" onerror="this.remove()">
    @else
        <span class="video" @if($cover['width'] && $cover['height']) style="aspect-ratio:{{ (int) $cover['width'] }} / {{ (int) $cover['height'] }}" @endif>
            @if(!empty($cover['poster_url']))<img src="{{ $cover['poster_url'] }}" alt="" loading="lazy" decoding="async" onerror="this.remove()" style="position:absolute;inset:0;width:100%;height:100%;object-fit:contain">@endif
            <span class="cover-play" aria-hidden="true"><span class="play-icon">&#9654;</span></span>
        </span>
    @endif
    @if(count($project['media']) > 1)<span class="cover-count">{{ count($project['media']) }} ملفات</span>@endif
</a>

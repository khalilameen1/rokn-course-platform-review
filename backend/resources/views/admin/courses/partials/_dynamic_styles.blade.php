@php
    $colors = collect([
        '--rokn-admin-primary' => $designSettings?->color_1,
        '--course-brand-secondary' => $designSettings?->color_2,
        '--course-brand-neutral' => $designSettings?->color_3,
        '--course-brand-accent' => $designSettings?->color_4,
    ])->filter(fn ($value) => is_string($value) && preg_match('/^#[0-9a-f]{6}$/iD', $value));
@endphp
@if($colors->isNotEmpty())
    <style>
        #courseStudio {
            @foreach($colors as $property => $color)
                {{ $property }}: {{ $color }};
            @endforeach
        }
        #courseStudio .info-section h3 i { color: var(--course-brand-accent, currentColor); }
        #courseStudio .btn-secondary { background-color: var(--course-brand-secondary, var(--rokn-admin-primary)); }
        #courseStudio .section-title .section-icon { background-color: var(--course-brand-neutral, var(--rokn-admin-surface-soft)); }
    </style>
@endif

@extends('layouts.landing')

@section('title', $document['title'] . ' — ' . ($setting?->{'site_name_' . $locale} ?: 'Rokn'))
@section('meta_description', $document['meta_description'])

@section('content')
    <div class="page-content legal-page">
        <h1>{{ $document['heading'] }}</h1>
        <article class="policy-content">
            @if($managedHtml !== null)
                {!! $managedHtml !!}
            @else
                @if(!empty($document['last_updated']))
                    <p class="terms-meta">{{ $document['last_updated'] }}</p>
                @endif
                @if(filled($document['intro_title'] ?? null))
                    <h2>{{ $document['intro_title'] }}</h2>
                @endif
                @if(filled($document['intro_text'] ?? null))
                    <p>{{ $document['intro_text'] }}</p>
                @endif
                @foreach($document['sections'] as $section)
                    <section>
                        <h2>{{ $section['title'] }}</h2>
                        @foreach((array) ($section['body'] ?? []) as $paragraph)
                            <p>{{ $paragraph }}</p>
                        @endforeach
                    </section>
                @endforeach
                @if(filled($document['closing'] ?? null))
                    <p class="policy-closing">{{ $document['closing'] }}</p>
                @endif
            @endif
        </article>
        <nav class="policy-links" aria-label="{{ $document['title'] }}">
            @if($page === 'terms')
                <a href="{{ route('privacy') }}">{{ __('privacy.title') }}</a>
                <a href="{{ route('returns-policy') }}">{{ __('returns.title') }}</a>
            @elseif($page === 'privacy')
                <a href="{{ route('account-deletion.show') }}">{{ $locale === 'ar' ? 'حذف الحساب' : 'Delete account' }}</a>
            @endif
            <a href="{{ route('contact') }}">{{ $document['contact_label'] }}</a>
        </nav>
    </div>
@endsection

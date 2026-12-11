@if($replyUrl)
    <x-filament::link :href="$replyUrl" dir="ltr">{{ $contact->email }}</x-filament::link>
@else
    <a href="{{ \App\Filament\Resources\ContactResource::getUrl('view', ['record' => $contact]) }}">{{ $contact->email }}</a>
@endif

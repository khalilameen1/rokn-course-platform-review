<span @class(['text-warning' => $warning])>{{ $value }}</span>
@if($change !== null) @include('admin.reports.growth', ['change' => $change, 'lowerIsBetter' => $lowerIsBetter]) @endif
@foreach($notes as $note)<small class="d-block text-muted">{{ $note }}</small>@endforeach

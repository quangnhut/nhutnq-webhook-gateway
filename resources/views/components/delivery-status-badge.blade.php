@props(['status', 'count' => null])

<flux:badge size="sm" :color="$status->color()" {{ $attributes }}>{{ $status->label() }}@if ($count !== null) × {{ $count }}@endif</flux:badge>

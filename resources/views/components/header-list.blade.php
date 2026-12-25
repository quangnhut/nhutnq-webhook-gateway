@props(['headers'])

<dl {{ $attributes->class('grid grid-cols-[minmax(0,14rem)_1fr] gap-x-4 gap-y-1 font-mono text-xs') }}>
    @forelse ($headers ?? [] as $name => $value)
        <dt class="truncate text-zinc-500 dark:text-zinc-400">{{ $name }}</dt>
        <dd class="break-all">{{ implode(', ', (array) $value) }}</dd>
    @empty
        <dd class="col-span-2 text-zinc-500">{{ __('none') }}</dd>
    @endforelse
</dl>

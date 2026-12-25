<?php

use App\Models\Event;
use App\Payloads\EventPayloads;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Event $event;

    public function mount(Event $event): void
    {
        Gate::authorize('view', $event);

        $this->event = $event->load([
            'source:id,name',
            'deliveries' => fn ($query) => $query->oldest()->orderBy('id'),
            'deliveries.destination:id,name',
            'deliveries.attempts' => fn ($query) => $query->orderBy('attempt_number'),
        ]);
    }

    /**
     * The body as stored, or null when the payload has expired.
     */
    #[Computed]
    public function body(): ?string
    {
        return app(EventPayloads::class)->body($this->event);
    }

    /**
     * The body as stored, with bytes that are not valid UTF-8 replaced so it can be shown.
     */
    public function rawBody(): string
    {
        return mb_scrub((string) $this->body, 'UTF-8');
    }

    /**
     * The body re-indented for reading, or null when it is not JSON or has expired.
     */
    public function prettyBody(): ?string
    {
        if ($this->body === null || ! json_validate($this->body)) {
            return null;
        }

        return json_encode(json_decode($this->body), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?: null;
    }

    public function render()
    {
        return $this->view()->title(__('Event :id', ['id' => $this->event->id]));
    }
}; ?>

@php($prettyBody = $this->prettyBody())

<section class="w-full max-w-5xl space-y-8">
    <div>
        <flux:heading size="xl" level="1">{{ __('Event') }} <span class="font-mono">{{ $event->id }}</span></flux:heading>
        <flux:subheading>{{ __('Received :time from :source', ['time' => $event->received_at->toDateTimeString(), 'source' => $event->source->name]) }}</flux:subheading>
    </div>

    <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
        <dt class="text-zinc-500">{{ __('Method') }}</dt>
        <dd>{{ $event->method }}</dd>
        <dt class="text-zinc-500">{{ __('Content type') }}</dt>
        <dd>{{ $event->content_type ?? '—' }}</dd>
        <dt class="text-zinc-500">{{ __('Size') }}</dt>
        <dd>{{ Number::fileSize($event->size_bytes) }}</dd>
        <dt class="text-zinc-500">{{ __('Idempotency key') }}</dt>
        <dd class="font-mono break-all">{{ $event->idempotency_key }}</dd>
        <dt class="text-zinc-500">{{ __('Sender IP') }}</dt>
        <dd>{{ $event->source_ip ?? '—' }}</dd>
    </dl>

    <div class="space-y-3">
        <flux:heading size="lg">{{ __('Headers') }}</flux:heading>
        <x-header-list :headers="$event->headers" data-test="event-headers" />
    </div>

    <div class="space-y-3" x-data="{ raw: {{ $prettyBody === null ? 'true' : 'false' }} }">
        <div class="flex items-center justify-between gap-4">
            <flux:heading size="lg">{{ __('Body') }}</flux:heading>
            @if ($prettyBody !== null)
                <flux:button size="sm" variant="ghost" x-on:click="raw = ! raw" data-test="toggle-raw-body">
                    <span x-show="! raw">{{ __('Show raw') }}</span>
                    <span x-show="raw" x-cloak>{{ __('Show formatted') }}</span>
                </flux:button>
            @endif
        </div>

        @if ($this->body === null)
            <flux:text class="text-sm" data-test="payload-expired">{{ __('The payload of this event has expired. Its headers and deliveries are kept, but it can no longer be shown or sent again.') }}</flux:text>
        @else
            @unless (mb_check_encoding($this->body, 'UTF-8'))
                <flux:text class="text-sm">{{ __('The body is not valid UTF-8 text. Bytes that cannot be shown are replaced.') }}</flux:text>
            @endunless

            @if ($prettyBody !== null)
                <pre x-show="! raw" class="max-h-[32rem] overflow-auto rounded-lg bg-zinc-100 p-4 font-mono text-xs dark:bg-zinc-800" data-test="pretty-body">{{ $prettyBody }}</pre>
            @endif
            <pre x-show="raw" @if ($prettyBody !== null) x-cloak @endif class="max-h-[32rem] overflow-auto whitespace-pre-wrap break-all rounded-lg bg-zinc-100 p-4 font-mono text-xs dark:bg-zinc-800" data-test="raw-body">{{ $this->rawBody() }}</pre>
        @endif
    </div>

    <div class="space-y-4">
        <flux:heading size="lg">{{ __('Deliveries') }}</flux:heading>

        @forelse ($event->deliveries as $delivery)
            <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" wire:key="delivery-{{ $delivery->id }}" data-test="event-delivery">
                <div class="flex flex-wrap items-center gap-2">
                    <flux:link :href="route('destinations.show', $delivery->destination)" wire:navigate class="font-medium">{{ $delivery->destination->name }}</flux:link>
                    <x-delivery-status-badge :status="$delivery->status" />
                    @if ($delivery->is_replay)
                        <flux:badge size="sm" color="violet">{{ __('replay') }}</flux:badge>
                    @endif
                    <flux:text class="text-sm">
                        {{ trans_choice('{0} no attempts yet|{1} :count attempt|[2,*] :count attempts', $delivery->attempt_count) }}
                        @if ($delivery->next_attempt_at)
                            · {{ __('next attempt :time', ['time' => $delivery->next_attempt_at->toDateTimeString()]) }}
                        @endif
                    </flux:text>
                </div>

                @foreach ($delivery->attempts as $attempt)
                    <details class="rounded-md border border-zinc-100 p-3 dark:border-zinc-800" wire:key="attempt-{{ $attempt->id }}" data-test="delivery-attempt">
                        <summary class="cursor-pointer text-sm">
                            #{{ $attempt->attempt_number }} · {{ $attempt->attempted_at->toDateTimeString() }} ·
                            {{ $attempt->response_status ?? $attempt->error ?? '—' }}
                            @if ($attempt->duration_ms !== null)
                                · {{ $attempt->duration_ms }} ms
                            @endif
                        </summary>

                        <div class="mt-3 space-y-4">
                            @if ($attempt->error)
                                <flux:text class="text-sm text-red-600 dark:text-red-400">{{ $attempt->error }}</flux:text>
                            @endif

                            <div class="space-y-1">
                                <flux:heading size="sm">{{ __('Request headers') }}</flux:heading>
                                <x-header-list :headers="$attempt->request_headers" />
                            </div>

                            <div class="space-y-1">
                                <flux:heading size="sm">{{ __('Response headers') }}</flux:heading>
                                <x-header-list :headers="$attempt->response_headers" />
                            </div>

                            <div class="space-y-1">
                                <flux:heading size="sm">{{ __('Response body (first :size)', ['size' => Number::fileSize(config('gateway.response_snippet_bytes'))]) }}</flux:heading>
                                <pre class="max-h-64 overflow-auto whitespace-pre-wrap break-all rounded bg-zinc-100 p-3 font-mono text-xs dark:bg-zinc-800">{{ $attempt->response_body_snippet ?? '' }}</pre>
                            </div>
                        </div>
                    </details>
                @endforeach
            </div>
        @empty
            <flux:text>{{ __('No deliveries: no connection matched this event, or it is still being routed.') }}</flux:text>
        @endforelse
    </div>
</section>

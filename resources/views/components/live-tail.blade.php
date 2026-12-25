<?php

use App\Models\Event;
use App\Support\CurrentTeam;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The team's newest events with the status of each delivery. It refreshes when the team's private channel
 * reports a new event or a delivery status change, at most once a second.
 */
new class extends Component {
    #[Locked]
    public int $teamId;

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('viewAny', [Event::class, $currentTeam->get()]);

        $this->teamId = $currentTeam->id();
    }

    /**
     * @return Collection<int, Event>
     */
    #[Computed]
    public function events(): Collection
    {
        return Event::query()
            ->select(['id', 'team_id', 'source_id', 'received_at'])
            ->with(['source:id,name', 'deliveries:id,event_id,destination_id,status', 'deliveries.destination:id,name'])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();
    }
}; ?>

<div
    class="space-y-3"
    x-data="{
        channel: 'team.{{ $teamId }}',
        queued: false,
        refresh() {
            if (this.queued) return;
            this.queued = true;
            setTimeout(() => { this.queued = false; $wire.$refresh(); }, 1000);
        },
        init() {
            window.Echo?.private(this.channel)
                .listen('.event.received', () => this.refresh())
                .listen('.delivery.status-changed', () => this.refresh());
        },
        destroy() {
            window.Echo?.leave(this.channel);
        },
    }"
    data-test="live-tail"
>
    <div class="flex items-center gap-2">
        <flux:heading size="lg">{{ __('Live events') }}</flux:heading>
        <span class="size-2 animate-pulse rounded-full bg-green-500" aria-hidden="true"></span>
    </div>

    @if ($this->events->isEmpty())
        <flux:text>{{ __('No events yet. They appear here as soon as they arrive.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Received') }}</flux:table.column>
                <flux:table.column>{{ __('Source') }}</flux:table.column>
                <flux:table.column>{{ __('Deliveries') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->events as $event)
                    <flux:table.row :key="$event->id" data-test="live-tail-row">
                        <flux:table.cell>
                            <flux:link :href="route('events.show', $event)" wire:navigate>{{ $event->received_at->toDateTimeString() }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $event->source->name }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex flex-wrap gap-1">
                                @forelse ($event->deliveries as $delivery)
                                    <flux:badge size="sm" :color="$delivery->status->color()" wire:key="delivery-{{ $delivery->id }}">{{ $delivery->destination->name }}: {{ $delivery->status->label() }}</flux:badge>
                                @empty
                                    <flux:text class="text-sm">{{ __('none') }}</flux:text>
                                @endforelse
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</div>

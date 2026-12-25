<?php

use App\Enums\DeliveryStatus;
use App\Models\Event;
use App\Models\Source;
use App\Support\CurrentTeam;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Events')] class extends Component {
    use WithPagination;

    #[Url]
    public string $source_id = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $search = '';

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('viewAny', [Event::class, $currentTeam->get()]);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['source_id', 'status', 'from', 'to', 'search'], true)) {
            $this->resetPage();
        }
    }

    /**
     * The filters that hold a valid value. Others are ignored rather than failing the page.
     *
     * @return array{source_id?: string, status?: string, from?: string, to?: string, search?: string}
     */
    public function filters(): array
    {
        $isDate = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;

        return array_filter([
            'source_id' => $this->source_id,
            'status' => $this->status === 'none' ? 'none' : (DeliveryStatus::tryFrom($this->status)?->value ?? ''),
            'from' => $isDate($this->from) ? $this->from : '',
            'to' => $isDate($this->to) ? $this->to : '',
            'search' => trim($this->search),
        ], fn (string $value) => $value !== '');
    }

    /**
     * @return CursorPaginator<int, Event>
     */
    #[Computed]
    public function events(): CursorPaginator
    {
        return Event::query()
            ->select(['id', 'team_id', 'source_id', 'idempotency_key', 'method', 'content_type', 'size_bytes', 'received_at'])
            ->with(['source:id,name', 'deliveries:id,event_id,status'])
            ->matching($this->filters())
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->cursorPaginate(25);
    }

    /**
     * @return Collection<int, Source>
     */
    #[Computed]
    public function sources(): Collection
    {
        return Source::query()->orderBy('name')->get();
    }
}; ?>

<section class="w-full space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Events') }}</flux:heading>
        <flux:subheading>{{ __('Every webhook received, exactly as it arrived') }}</flux:subheading>
    </div>

    <div class="flex flex-wrap items-end gap-4">
        <flux:input wire:model.live.debounce.400ms="search" :label="__('Event id or idempotency key')" icon="magnifying-glass" class="max-w-sm" data-test="event-search" />

        <flux:select wire:model.live="source_id" :label="__('Source')" class="max-w-xs">
            <flux:select.option value="">{{ __('All sources') }}</flux:select.option>
            @foreach ($this->sources as $source)
                <flux:select.option :value="$source->id" wire:key="source-{{ $source->id }}">{{ $source->name }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="status" :label="__('Delivery status')" class="max-w-xs">
            <flux:select.option value="">{{ __('Any') }}</flux:select.option>
            @foreach (DeliveryStatus::cases() as $case)
                <flux:select.option :value="$case->value" wire:key="status-{{ $case->value }}">{{ str_replace('_', ' ', ucfirst($case->value)) }}</flux:select.option>
            @endforeach
            <flux:select.option value="none">{{ __('No deliveries') }}</flux:select.option>
        </flux:select>

        <flux:input type="date" wire:model.live="from" :label="__('From')" class="max-w-xs" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" class="max-w-xs" />
    </div>

    @if ($this->events->isEmpty())
        <flux:text>{{ __('No events match.') }}</flux:text>
    @else
        <flux:table :paginate="$this->events">
            <flux:table.columns>
                <flux:table.column>{{ __('Received') }}</flux:table.column>
                <flux:table.column>{{ __('Event') }}</flux:table.column>
                <flux:table.column>{{ __('Source') }}</flux:table.column>
                <flux:table.column>{{ __('Size') }}</flux:table.column>
                <flux:table.column>{{ __('Deliveries') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->events as $event)
                    <flux:table.row :key="$event->id" data-test="event-row">
                        <flux:table.cell>{{ $event->received_at->toDateTimeString() }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:link :href="route('events.show', $event)" wire:navigate class="font-mono text-sm">{{ $event->id }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $event->source->name }}</flux:table.cell>
                        <flux:table.cell>{{ Number::fileSize($event->size_bytes) }}</flux:table.cell>
                        <flux:table.cell>
                            <div class="flex flex-wrap gap-1">
                                @forelse ($event->deliveries->countBy(fn ($delivery) => $delivery->status->value) as $deliveryStatus => $count)
                                    <x-delivery-status-badge :status="DeliveryStatus::from($deliveryStatus)" :count="$count" />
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
</section>

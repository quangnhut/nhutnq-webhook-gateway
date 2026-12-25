<?php

use App\Actions\Deliveries\CancelDeliveries;
use App\Actions\Replays\BulkReplayRejected;
use App\Actions\Replays\CancelBulkReplay;
use App\Actions\Replays\PayloadExpired;
use App\Actions\Replays\ReplayEvent;
use App\Actions\Replays\StartBulkReplay;
use App\Enums\DeliveryStatus;
use App\Models\BulkReplay;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\Source;
use App\Support\CurrentTeam;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Deliveries')] class extends Component {
    use WithPagination;

    #[Url]
    public string $source_id = '';

    #[Url]
    public string $destination_id = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** @var array<int, string> */
    public array $selected = [];

    public ?string $replayToDeliveryId = null;

    public string $replayDestinationId = '';

    public int $bulkCount = 0;

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('viewAny', [Delivery::class, $currentTeam->get()]);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['source_id', 'destination_id', 'status', 'from', 'to'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    public function replay(string $deliveryId, ReplayEvent $replayEvent): void
    {
        $delivery = Delivery::query()->findOrFail($deliveryId);

        Gate::authorize('replay', $delivery);

        try {
            $replayEvent->handle($delivery->event, $delivery->destination, Auth::user(), replayOf: $delivery);
        } catch (PayloadExpired $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        unset($this->deliveries);

        Flux::toast(variant: 'success', text: __('Replay queued.'));
    }

    public function chooseReplayDestination(string $deliveryId): void
    {
        Gate::authorize('replay', Delivery::query()->findOrFail($deliveryId)->event);

        $this->replayToDeliveryId = $deliveryId;
        $this->replayDestinationId = '';
        $this->resetErrorBag();

        Flux::modal('replay-to')->show();
    }

    public function replayTo(CurrentTeam $currentTeam, ReplayEvent $replayEvent): void
    {
        $event = Delivery::query()->findOrFail($this->replayToDeliveryId)->event;

        Gate::authorize('replay', $event);

        $this->validate([
            'replayDestinationId' => ['required', 'string', Rule::exists('destinations', 'id')->where('team_id', $currentTeam->id())],
        ], attributes: ['replayDestinationId' => __('destination')]);

        try {
            $replayEvent->handle($event, Destination::query()->findOrFail($this->replayDestinationId), Auth::user());
        } catch (PayloadExpired $exception) {
            Flux::modal('replay-to')->close();
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        unset($this->deliveries);

        Flux::modal('replay-to')->close();
        Flux::toast(variant: 'success', text: __('Replay queued.'));
    }

    public function cancelSelected(CurrentTeam $currentTeam, CancelDeliveries $cancelDeliveries): void
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        $cancelled = $cancelDeliveries->handle($currentTeam->get(), Auth::user(), array_values(array_filter($this->selected, 'is_string')));
        $this->selected = [];
        unset($this->deliveries);

        Flux::toast(text: trans_choice('{0} No waiting deliveries were selected.|{1} :count delivery cancelled.|[2,*] :count deliveries cancelled.', $cancelled));
    }

    public function confirmBulkReplay(CurrentTeam $currentTeam, StartBulkReplay $startBulkReplay): void
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        $this->bulkCount = $startBulkReplay->query($currentTeam->get(), $this->filters())->count();

        Flux::modal('bulk-replay')->show();
    }

    public function startBulkReplay(CurrentTeam $currentTeam, StartBulkReplay $startBulkReplay): void
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        Flux::modal('bulk-replay')->close();

        try {
            $startBulkReplay->handle($currentTeam->get(), Auth::user(), $this->filters());
        } catch (BulkReplayRejected $exception) {
            Flux::toast(variant: 'danger', text: $exception->getMessage());

            return;
        }

        unset($this->runningBulkReplay);
        Flux::toast(variant: 'success', text: __('Bulk replay started.'));
    }

    public function cancelBulkReplay(CurrentTeam $currentTeam, CancelBulkReplay $cancelBulkReplay): void
    {
        Gate::authorize('manage', [Delivery::class, $currentTeam->get()]);

        if ($this->runningBulkReplay !== null) {
            $cancelBulkReplay->handle($this->runningBulkReplay, Auth::user());
        }

        unset($this->runningBulkReplay);
        Flux::toast(text: __('Bulk replay cancelled.'));
    }

    /**
     * The filters that hold a valid value. Others are ignored rather than failing the page.
     *
     * @return array{source_id?: string, destination_id?: string, status?: string, from?: string, to?: string}
     */
    public function filters(): array
    {
        $isDate = fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false;

        return array_filter([
            'source_id' => $this->source_id,
            'destination_id' => $this->destination_id,
            'status' => DeliveryStatus::tryFrom($this->status)?->value ?? '',
            'from' => $isDate($this->from) ? $this->from : '',
            'to' => $isDate($this->to) ? $this->to : '',
        ], fn (string $value) => $value !== '');
    }

    /**
     * @return LengthAwarePaginator<int, Delivery>
     */
    #[Computed]
    public function deliveries(): LengthAwarePaginator
    {
        return Delivery::query()
            ->with(['event.source', 'destination'])
            ->matching($this->filters())
            ->latest()
            ->orderByDesc('id')
            ->paginate(25);
    }

    #[Computed]
    public function runningBulkReplay(): ?BulkReplay
    {
        return BulkReplay::query()->whereNull('finished_at')->latest()->first();
    }

    /**
     * @return Collection<int, Source>
     */
    #[Computed]
    public function sources(): Collection
    {
        return Source::query()->orderBy('name')->get();
    }

    /**
     * @return Collection<int, Destination>
     */
    #[Computed]
    public function destinations(): Collection
    {
        return Destination::query()->orderBy('name')->get();
    }
}; ?>

@php($canManage = Gate::allows('manage', [Delivery::class, app(CurrentTeam::class)->get()]))

<section class="w-full space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Deliveries') }}</flux:heading>
        <flux:subheading>{{ __('Every event sent to every destination, with replays') }}</flux:subheading>
    </div>

    @if ($this->runningBulkReplay)
        <div wire:poll.2s class="space-y-2 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700" data-test="bulk-replay-progress">
            <div class="flex items-center justify-between gap-4">
                <flux:text>
                    {{ __('Bulk replay of :count deliveries: :progress% created', ['count' => number_format($this->runningBulkReplay->total), 'progress' => $this->runningBulkReplay->progress()]) }}
                </flux:text>

                @if ($canManage)
                    <flux:button size="sm" wire:click="cancelBulkReplay" wire:confirm="{{ __('Stop this bulk replay? Replays already created are still sent.') }}">
                        {{ __('Cancel') }}
                    </flux:button>
                @endif
            </div>

            <flux:progress :value="$this->runningBulkReplay->progress()" />
        </div>
    @endif

    <div class="flex flex-wrap items-end gap-4">
        <flux:select wire:model.live="source_id" :label="__('Source')" class="max-w-xs">
            <flux:select.option value="">{{ __('All sources') }}</flux:select.option>
            @foreach ($this->sources as $source)
                <flux:select.option :value="$source->id" wire:key="source-{{ $source->id }}">{{ $source->name }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="destination_id" :label="__('Destination')" class="max-w-xs">
            <flux:select.option value="">{{ __('All destinations') }}</flux:select.option>
            @foreach ($this->destinations as $destination)
                <flux:select.option :value="$destination->id" wire:key="destination-{{ $destination->id }}">{{ $destination->name }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="status" :label="__('Status')" class="max-w-xs">
            <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
            @foreach (DeliveryStatus::cases() as $case)
                <flux:select.option :value="$case->value" wire:key="status-{{ $case->value }}">{{ str_replace('_', ' ', ucfirst($case->value)) }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:input type="date" wire:model.live="from" :label="__('From')" class="max-w-xs" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" class="max-w-xs" />

        @if ($canManage)
            <flux:button wire:click="confirmBulkReplay" icon="arrow-path" data-test="bulk-replay-button">{{ __('Replay all matching') }}</flux:button>

            @if ($selected !== [])
                <flux:button wire:click="cancelSelected" variant="danger" wire:confirm="{{ __('Cancel the selected deliveries that are still waiting?') }}" data-test="cancel-selected-button">
                    {{ __('Cancel selected') }}
                </flux:button>
            @endif
        @endif
    </div>

    @if ($this->deliveries->isEmpty())
        <flux:text>{{ __('No deliveries match.') }}</flux:text>
    @else
        <flux:table :paginate="$this->deliveries">
            <flux:table.columns>
                @if ($canManage)
                    <flux:table.column />
                @endif
                <flux:table.column>{{ __('Created') }}</flux:table.column>
                <flux:table.column>{{ __('Source') }}</flux:table.column>
                <flux:table.column>{{ __('Destination') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Attempts') }}</flux:table.column>
                <flux:table.column>{{ __('Last response') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->deliveries as $delivery)
                    <flux:table.row :key="$delivery->id" data-test="delivery-row">
                        @if ($canManage)
                            <flux:table.cell>
                                @if (in_array($delivery->status, [DeliveryStatus::Pending, DeliveryStatus::RetryScheduled], true))
                                    <flux:checkbox wire:model.live="selected" :value="$delivery->id" :aria-label="__('Select delivery')" />
                                @endif
                            </flux:table.cell>
                        @endif
                        <flux:table.cell>
                            <flux:link :href="route('events.show', $delivery->event)" wire:navigate>{{ $delivery->created_at?->toDateTimeString() }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $delivery->event->source->name }}</flux:table.cell>
                        <flux:table.cell>{{ $delivery->destination->name }}</flux:table.cell>
                        <flux:table.cell>
                            <x-delivery-status-badge :status="$delivery->status" />
                            @if ($delivery->is_replay)
                                <flux:badge size="sm" color="violet">{{ __('replay') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $delivery->attempt_count }}</flux:table.cell>
                        <flux:table.cell>{{ $delivery->last_status_code ?? $delivery->last_error ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end">
                            @if ($canManage)
                                <flux:button size="sm" variant="ghost" wire:click="replay('{{ $delivery->id }}')" data-test="replay-button">{{ __('Replay') }}</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="chooseReplayDestination('{{ $delivery->id }}')">{{ __('Replay to…') }}</flux:button>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif

    <flux:modal name="replay-to" class="max-w-md">
        <form wire:submit="replayTo" class="space-y-6">
            <flux:heading size="lg">{{ __('Replay to another destination') }}</flux:heading>

            <flux:select wire:model="replayDestinationId" :label="__('Destination')" :placeholder="__('Choose a destination')">
                @foreach ($this->destinations as $destination)
                    <flux:select.option :value="$destination->id" wire:key="replay-destination-{{ $destination->id }}">{{ $destination->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Replay') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="bulk-replay" class="max-w-md">
        <div class="space-y-6">
            <flux:heading size="lg">{{ __('Replay all matching deliveries?') }}</flux:heading>

            @if ($bulkCount === 0)
                <flux:text>{{ __('No deliveries match these filters, or they were all replayed already.') }}</flux:text>
            @elseif ($bulkCount > config('gateway.bulk_replay_max_deliveries'))
                <flux:text>{{ __(':count deliveries match. A bulk replay can send at most :max: narrow the filters.', ['count' => number_format($bulkCount), 'max' => number_format(config('gateway.bulk_replay_max_deliveries'))]) }}</flux:text>
            @else
                <flux:text data-test="bulk-replay-count">{{ trans_choice('{1} :count delivery will be sent again.|[2,*] :count deliveries will be sent again.', $bulkCount, ['count' => number_format($bulkCount)]) }}</flux:text>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                @if ($bulkCount > 0 && $bulkCount <= config('gateway.bulk_replay_max_deliveries'))
                    <flux:button variant="primary" wire:click="startBulkReplay" data-test="start-bulk-replay-button">{{ __('Replay :count', ['count' => number_format($bulkCount)]) }}</flux:button>
                @endif
            </div>
        </div>
    </flux:modal>
</section>

<?php

use App\Actions\Dashboard\TeamStats;
use App\Enums\DestinationStatus;
use App\Support\CurrentTeam;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    /**
     * @return array{events_today: int, success_rate: float|null, failing_destinations: array<int, array{id: string, name: string, status: string, consecutive_failures: int}>}
     */
    #[Computed]
    public function stats(): array
    {
        return app(TeamStats::class)->handle(app(CurrentTeam::class)->get());
    }
}; ?>

<div class="flex h-full w-full flex-1 flex-col gap-6">
    <livewire:pages::teams.pending-invitations-modal />

    <div class="grid gap-4 md:grid-cols-3">
        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-test="events-today">
            <flux:text class="text-sm">{{ __('Events today') }}</flux:text>
            <flux:heading size="xl" class="mt-2">{{ number_format($this->stats['events_today']) }}</flux:heading>
        </div>

        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-test="success-rate">
            <flux:text class="text-sm">{{ __('Deliveries succeeded today') }}</flux:text>
            <flux:heading size="xl" class="mt-2">{{ $this->stats['success_rate'] === null ? '—' : $this->stats['success_rate'].'%' }}</flux:heading>
        </div>

        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-test="failing-destinations">
            <flux:text class="text-sm">{{ __('Failing destinations') }}</flux:text>
            <flux:heading size="xl" class="mt-2">{{ count($this->stats['failing_destinations']) }}</flux:heading>
            <div class="mt-2 space-y-1">
                @foreach (array_slice($this->stats['failing_destinations'], 0, 5) as $destination)
                    <div class="flex items-center gap-2 text-sm" wire:key="failing-{{ $destination['id'] }}">
                        <flux:link :href="route('destinations.show', $destination['id'])" wire:navigate>{{ $destination['name'] }}</flux:link>
                        @if ($destination['status'] === DestinationStatus::CircuitOpen->value)
                            <flux:badge size="sm" color="red">{{ __('circuit open') }}</flux:badge>
                        @else
                            <flux:text class="text-xs">{{ trans_choice('{1} :count failure|[2,*] :count failures', $destination['consecutive_failures']) }}</flux:text>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    <flux:text class="text-xs">{{ __('Figures are refreshed every :seconds seconds.', ['seconds' => TeamStats::CACHE_SECONDS]) }}</flux:text>

    <livewire:live-tail />
</div>

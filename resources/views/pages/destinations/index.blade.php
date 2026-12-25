<?php

use App\Models\Destination;
use App\Support\CurrentTeam;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Destinations')] class extends Component {
    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('viewAny', [Destination::class, $currentTeam->get()]);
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

<section class="w-full space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Destinations') }}</flux:heading>
            <flux:subheading>{{ __('Where your webhooks are delivered') }}</flux:subheading>
        </div>

        @can('create', [Destination::class, app(CurrentTeam::class)->get()])
            <flux:button variant="primary" icon="plus" :href="route('destinations.create')" wire:navigate data-test="new-destination-button">
                {{ __('New destination') }}
            </flux:button>
        @endcan
    </div>

    @if ($this->destinations->isEmpty())
        <flux:text>{{ __('No destinations yet.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('URL') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->destinations as $destination)
                    <flux:table.row :key="$destination->id" data-test="destination-row">
                        <flux:table.cell>
                            <flux:link :href="route('destinations.show', ['destination' => $destination])" wire:navigate>{{ $destination->name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell class="max-w-xs truncate">{{ $destination->http_method->value }} {{ $destination->url }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge size="sm">{{ str($destination->status->value)->replace('_', ' ')->ucfirst() }}</flux:badge>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>

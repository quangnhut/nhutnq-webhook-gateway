<?php

use App\Models\Connection;
use App\Models\Destination;
use App\Models\Source;
use App\Support\CurrentTeam;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Connections')] class extends Component {
    public string $source_id = '';

    public string $destination_id = '';

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('viewAny', [Connection::class, $currentTeam->get()]);
    }

    public function create(CurrentTeam $currentTeam): void
    {
        $team = $currentTeam->get();

        Gate::authorize('create', [Connection::class, $team]);

        $validated = $this->validate([
            'source_id' => ['required', 'string', Rule::exists('sources', 'id')->where('team_id', $team->id)],
            'destination_id' => [
                'required', 'string',
                Rule::exists('destinations', 'id')->where('team_id', $team->id),
                Rule::unique('connections')->where('source_id', $this->source_id),
            ],
        ], [
            'destination_id.unique' => __('This source is already connected to this destination.'),
        ]);

        $team->connections()->create($validated);

        $this->reset('source_id', 'destination_id');
        unset($this->connections);

        Flux::toast(variant: 'success', text: __('Connection created.'));
    }

    public function toggle(int $connectionId): void
    {
        $connection = Connection::findOrFail($connectionId);

        Gate::authorize('update', $connection);

        $connection->update(['is_active' => ! $connection->is_active]);
        unset($this->connections);
    }

    public function delete(int $connectionId): void
    {
        $connection = Connection::findOrFail($connectionId);

        Gate::authorize('delete', $connection);

        $connection->delete();
        unset($this->connections);

        Flux::toast(variant: 'success', text: __('Connection deleted.'));
    }

    /**
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return Connection::query()->with(['source', 'destination'])->latest('id')->get();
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

<section class="w-full space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Connections') }}</flux:heading>
        <flux:subheading>{{ __('Which sources deliver to which destinations') }}</flux:subheading>
    </div>

    @can('create', [Connection::class, app(CurrentTeam::class)->get()])
        <form wire:submit="create" class="flex flex-wrap items-end gap-4">
            <flux:select wire:model="source_id" :label="__('Source')" :placeholder="__('Choose a source')" class="max-w-xs">
                @foreach ($this->sources as $source)
                    <flux:select.option :value="$source->id">{{ $source->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model="destination_id" :label="__('Destination')" :placeholder="__('Choose a destination')" class="max-w-xs">
                @foreach ($this->destinations as $destination)
                    <flux:select.option :value="$destination->id">{{ $destination->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:button variant="primary" type="submit" icon="plus" data-test="create-connection-button">{{ __('Connect') }}</flux:button>
        </form>
    @endcan

    @if ($this->connections->isEmpty())
        <flux:text>{{ __('No connections yet.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Source') }}</flux:table.column>
                <flux:table.column>{{ __('Destination') }}</flux:table.column>
                <flux:table.column>{{ __('Active') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->connections as $connection)
                    <flux:table.row :key="$connection->id" data-test="connection-row">
                        <flux:table.cell>{{ $connection->source->name }}</flux:table.cell>
                        <flux:table.cell>{{ $connection->destination->name }}</flux:table.cell>
                        <flux:table.cell>
                            @can('update', $connection)
                                <flux:switch :checked="$connection->is_active" wire:click="toggle({{ $connection->id }})" :aria-label="__('Active')" />
                            @else
                                {{ $connection->is_active ? __('Yes') : __('No') }}
                            @endcan
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            @can('delete', $connection)
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    wire:click="delete({{ $connection->id }})"
                                    wire:confirm="{{ __('Delete this connection?') }}"
                                    :aria-label="__('Delete connection')"
                                />
                            @endcan
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>

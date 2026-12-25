<?php

use App\Models\Source;
use App\Support\CurrentTeam;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Sources')] class extends Component {
    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('viewAny', [Source::class, $currentTeam->get()]);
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
    <div class="flex items-center justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Sources') }}</flux:heading>
            <flux:subheading>{{ __('Where your webhooks come from') }}</flux:subheading>
        </div>

        @can('create', [Source::class, app(CurrentTeam::class)->get()])
            <flux:button variant="primary" icon="plus" :href="route('sources.create')" wire:navigate data-test="new-source-button">
                {{ __('New source') }}
            </flux:button>
        @endcan
    </div>

    @if ($this->sources->isEmpty())
        <flux:text>{{ __('No sources yet.') }}</flux:text>
    @else
        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Name') }}</flux:table.column>
                <flux:table.column>{{ __('Verifier') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @foreach ($this->sources as $source)
                    <flux:table.row :key="$source->id" data-test="source-row">
                        <flux:table.cell>
                            <flux:link :href="route('sources.show', ['source' => $source])" wire:navigate>{{ $source->name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell>{{ $source->verifier->label() }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($source->is_active)
                                <flux:badge color="green" size="sm">{{ __('Active') }}</flux:badge>
                            @else
                                <flux:badge size="sm">{{ __('Inactive') }}</flux:badge>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</section>

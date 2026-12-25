<?php

use App\Actions\Destinations\CreateDestination;
use App\Enums\HttpMethod;
use App\Livewire\Forms\DestinationForm;
use App\Models\Destination;
use App\Support\CurrentTeam;
use Flux\Flux;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('New destination')] class extends Component {
    public DestinationForm $form;

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('create', [Destination::class, $currentTeam->get()]);
    }

    public function addHeader(): void
    {
        $this->form->addHeader();
    }

    public function removeHeader(int $index): void
    {
        $this->form->removeHeader($index);
    }

    public function save(CurrentTeam $currentTeam, CreateDestination $createDestination): void
    {
        $team = $currentTeam->get();

        Gate::authorize('create', [Destination::class, $team]);

        $destination = $createDestination->handle($team, $this->form->attributesToSave());

        session()->flash('revealed_signing_secret.'.$destination->id, Crypt::encryptString($destination->signing_secret));

        Flux::toast(variant: 'success', text: __('Destination created.'));

        $this->redirectRoute('destinations.show', ['destination' => $destination], navigate: true);
    }
}; ?>

<section class="w-full max-w-2xl space-y-6">
    <flux:heading size="xl" level="1">{{ __('New destination') }}</flux:heading>

    <form wire:submit="save" class="space-y-6">
        <flux:input wire:model="form.name" :label="__('Name')" required data-test="destination-name-input" />

        <flux:input wire:model="form.url" type="url" :label="__('URL')" placeholder="https://example.com/webhooks" required />

        <flux:select wire:model="form.http_method" :label="__('HTTP method')">
            @foreach (HttpMethod::cases() as $method)
                <flux:select.option :value="$method->value">{{ $method->value }}</flux:select.option>
            @endforeach
        </flux:select>

        <div class="grid grid-cols-3 gap-4">
            <flux:input wire:model="form.timeout_seconds" type="number" min="1" max="30" :label="__('Timeout (seconds)')" />
            <flux:input wire:model="form.max_attempts" type="number" min="1" :label="__('Max attempts')" />
            <flux:input wire:model="form.rate_limit_per_second" type="number" min="1" :label="__('Rate limit / second')" />
        </div>

        <flux:fieldset>
            <flux:legend>{{ __('Custom headers') }}</flux:legend>

            <div class="space-y-3">
                @foreach ($form->headers as $index => $header)
                    <div class="flex items-start gap-2" wire:key="header-{{ $index }}">
                        <flux:input wire:model="form.headers.{{ $index }}.name" :placeholder="__('Name')" />
                        <flux:input
                            wire:model="form.headers.{{ $index }}.value"
                            type="password"
                            autocomplete="off"
                            :placeholder="$header['original'] !== null ? __('Unchanged') : __('Value')"
                        />
                        <flux:button variant="ghost" icon="trash" wire:click="removeHeader({{ $index }})" :aria-label="__('Remove header')" />
                    </div>
                @endforeach

                <flux:button size="sm" icon="plus" wire:click="addHeader">{{ __('Add header') }}</flux:button>
            </div>
        </flux:fieldset>

        <flux:button variant="primary" type="submit" data-test="destination-save-button">{{ __('Create destination') }}</flux:button>
    </form>
</section>

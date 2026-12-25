<?php

use App\Enums\HttpMethod;
use App\Livewire\Forms\DestinationForm;
use App\Models\Destination;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component {
    public Destination $destination;

    public DestinationForm $form;

    public function mount(Destination $destination): void
    {
        Gate::authorize('view', $destination);

        $this->destination = $destination;
        $this->form->setDestination($destination);
    }

    public function addHeader(): void
    {
        $this->form->addHeader();
    }

    public function removeHeader(int $index): void
    {
        $this->form->removeHeader($index);
    }

    public function save(): void
    {
        Gate::authorize('update', $this->destination);

        $this->destination->update($this->form->attributesToSave());
        $this->form->setDestination($this->destination);

        Flux::toast(variant: 'success', text: __('Destination saved.'));
    }

    public function delete(): void
    {
        Gate::authorize('delete', $this->destination);

        if ($this->destination->deliveries()->exists()) {
            Flux::toast(variant: 'danger', text: __('This destination has deliveries and cannot be deleted.'));

            return;
        }

        $this->destination->delete();

        Flux::toast(variant: 'success', text: __('Destination deleted.'));

        $this->redirectRoute('destinations.index', navigate: true);
    }

    public function render()
    {
        return $this->view()->title($this->destination->name);
    }
}; ?>

<section class="w-full max-w-2xl space-y-6">
    <flux:heading size="xl" level="1">{{ $destination->name }}</flux:heading>

    @can('update', $destination)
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

            <flux:button variant="primary" type="submit" data-test="destination-save-button">{{ __('Save') }}</flux:button>
        </form>
    @else
        <div class="space-y-2">
            <flux:text>{{ $destination->http_method->value }} {{ $destination->url }}</flux:text>
            <flux:text>{{ __('Custom headers') }}: {{ implode(', ', array_keys($destination->custom_headers ?? [])) ?: __('none') }}</flux:text>
        </div>
    @endcan

    @can('delete', $destination)
        <flux:separator />

        <flux:modal.trigger name="delete-destination">
            <flux:button variant="danger" icon="trash" data-test="delete-destination-button">{{ __('Delete destination') }}</flux:button>
        </flux:modal.trigger>

        <flux:modal name="delete-destination" class="max-w-md">
            <div class="space-y-6">
                <flux:heading size="lg">{{ __('Delete :name?', ['name' => $destination->name]) }}</flux:heading>
                <flux:text>{{ __('Its connections are removed too.') }}</flux:text>
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-destination-button">{{ __('Delete') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endcan
</section>

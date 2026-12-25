<?php

use App\Actions\Destinations\RotateSigningSecret;
use App\Enums\HttpMethod;
use App\Livewire\Forms\DestinationForm;
use App\Models\Destination;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component {
    public Destination $destination;

    public DestinationForm $form;

    /**
     * A signing secret to show once, right after it was created. Cleared on the next request.
     */
    public ?string $revealedSecret = null;

    public function mount(Destination $destination): void
    {
        Gate::authorize('view', $destination);

        $this->destination = $destination;
        $this->form->setDestination($destination);

        $encryptedSecret = session()->pull('revealed_signing_secret.'.$destination->id);
        $this->revealedSecret = is_string($encryptedSecret) ? Crypt::decryptString($encryptedSecret) : null;
    }

    public function hydrate(): void
    {
        $this->revealedSecret = null;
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

    public function rotateSecret(RotateSigningSecret $rotateSigningSecret): void
    {
        Gate::authorize('update', $this->destination);

        $this->revealedSecret = $rotateSigningSecret->handle($this->destination, Auth::user());

        $this->dispatch('close-modal', name: 'rotate-secret');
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

    @if ($revealedSecret)
        <flux:callout variant="warning" icon="key" data-test="revealed-signing-secret">
            <flux:callout.heading>{{ __('Copy the signing secret now') }}</flux:callout.heading>
            <flux:callout.text>{{ __('It is shown only once. The receiver uses it to check the webhook-signature header.') }}</flux:callout.text>
            <div class="mt-3 space-y-3">
                <flux:input :value="$revealedSecret" readonly copyable />
                <flux:button size="sm" wire:click="$refresh">{{ __('I have saved it') }}</flux:button>
            </div>
        </flux:callout>
    @endif

    @can('update', $destination)
        <div>
            <flux:modal.trigger name="rotate-secret">
                <flux:button size="sm" icon="arrow-path" data-test="rotate-secret-button">{{ __('Rotate signing secret') }}</flux:button>
            </flux:modal.trigger>

            <flux:modal name="rotate-secret" class="max-w-md">
                <div class="space-y-6">
                    <flux:heading size="lg">{{ __('Rotate the signing secret?') }}</flux:heading>
                    <flux:text>{{ __('Deliveries are signed with both the new and the current secret until the next rotation, so the receiver can switch over.') }}</flux:text>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" wire:click="rotateSecret" data-test="confirm-rotate-secret-button">{{ __('Rotate') }}</flux:button>
                    </div>
                </div>
            </flux:modal>
        </div>
    @endcan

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

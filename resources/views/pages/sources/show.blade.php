<?php

use App\Actions\Sources\RotateIngestToken;
use App\Actions\Sources\SendTestEvent;
use App\Enums\SourceVerifier;
use App\Livewire\Forms\SourceForm;
use App\Models\Source;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

new class extends Component {
    public Source $source;

    public SourceForm $form;

    public function mount(Source $source): void
    {
        Gate::authorize('view', $source);

        $this->source = $source;
        $this->form->setSource($source);
    }

    public function save(): void
    {
        Gate::authorize('update', $this->source);

        $this->source->update($this->form->attributesToSave());
        $this->form->setSource($this->source);
        $this->form->verifier_secret = '';

        Flux::toast(variant: 'success', text: __('Source saved.'));
    }

    public function rotateToken(RotateIngestToken $rotateIngestToken): void
    {
        Gate::authorize('update', $this->source);

        $rotateIngestToken->handle($this->source, Auth::user());

        $this->dispatch('close-modal', name: 'rotate-token');

        Flux::toast(variant: 'success', text: __('Ingest URL changed. Update it at your provider.'));
    }

    public function sendTestEvent(SendTestEvent $sendTestEvent): void
    {
        Gate::authorize('update', $this->source);

        $result = $sendTestEvent->handle($this->source);

        if ($result->eventId === null) {
            Flux::toast(variant: 'danger', text: match ($result->status) {
                401 => __('The test event failed the signature check. Set the verifier secret and try again.'),
                404 => __('This source is inactive. Activate it to send a test event.'),
                default => __('The test event was rejected.'),
            });

            return;
        }

        Flux::toast(variant: 'success', text: __('Test event received.'));

        $this->redirectRoute('events.show', ['event' => $result->eventId], navigate: true);
    }

    public function delete(): void
    {
        Gate::authorize('delete', $this->source);

        if ($this->source->events()->exists()) {
            Flux::toast(variant: 'danger', text: __('This source has received events. Deactivate it instead.'));

            return;
        }

        $this->source->delete();

        Flux::toast(variant: 'success', text: __('Source deleted.'));

        $this->redirectRoute('sources.index', navigate: true);
    }

    public function render()
    {
        return $this->view()->title($this->source->name);
    }
}; ?>

<section class="w-full max-w-xl space-y-6">
    <flux:heading size="xl" level="1">{{ $source->name }}</flux:heading>

    <div class="space-y-2">
        <flux:input :value="$source->ingestUrl()" :label="__('Ingest URL')" readonly copyable data-test="ingest-url" />
        <flux:text class="text-sm">{{ __('Anyone with this URL can send events to this source. Keep it secret.') }}</flux:text>

        @can('update', $source)
            <flux:modal.trigger name="rotate-token">
                <flux:button size="sm" icon="arrow-path" data-test="rotate-token-button">{{ __('Rotate token') }}</flux:button>
            </flux:modal.trigger>

            <flux:modal name="rotate-token" class="max-w-md">
                <div class="space-y-6">
                    <flux:heading size="lg">{{ __('Rotate the ingest token?') }}</flux:heading>
                    <flux:text>{{ __('The current URL stops working immediately. Webhooks sent to it are rejected until you update the provider.') }}</flux:text>
                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>
                        <flux:button variant="primary" wire:click="rotateToken" data-test="confirm-rotate-token-button">{{ __('Rotate') }}</flux:button>
                    </div>
                </div>
            </flux:modal>
        @endcan
    </div>

    @can('update', $source)
        <div class="space-y-2">
            <flux:button size="sm" icon="paper-airplane" wire:click="sendTestEvent" data-test="send-test-event-button">{{ __('Send test event') }}</flux:button>
            <flux:text class="text-sm">{{ __('Posts a sample JSON payload, signed like the provider would sign it, and routes it to this source\'s connections.') }}</flux:text>
        </div>
    @endcan

    <flux:separator />

    @can('update', $source)
        <form wire:submit="save" class="space-y-6">
            <flux:input wire:model="form.name" :label="__('Name')" required data-test="source-name-input" />

            <flux:select wire:model.live="form.verifier" :label="__('Signature check')">
                @foreach (SourceVerifier::cases() as $verifier)
                    <flux:select.option :value="$verifier->value">{{ $verifier->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            @if ($form->verifier !== SourceVerifier::None->value)
                <flux:input
                    wire:model="form.verifier_secret"
                    type="password"
                    :label="__('Verifier secret')"
                    :description="$form->source?->verifier_secret !== null ? __('Leave blank to keep the current secret.') : null"
                    autocomplete="off"
                />
            @endif

            <flux:input wire:model="form.idempotency_header" :label="__('Idempotency header (optional)')" placeholder="Idempotency-Key" />

            <flux:switch wire:model="form.is_active" :label="__('Active')" />

            <flux:button variant="primary" type="submit" data-test="source-save-button">{{ __('Save') }}</flux:button>
        </form>
    @else
        <div class="space-y-2">
            <flux:text>{{ __('Signature check') }}: {{ $source->verifier->label() }}</flux:text>
            <flux:text>{{ __('Status') }}: {{ $source->is_active ? __('Active') : __('Inactive') }}</flux:text>
        </div>
    @endcan

    @can('delete', $source)
        <flux:separator />

        <flux:modal.trigger name="delete-source">
            <flux:button variant="danger" icon="trash" data-test="delete-source-button">{{ __('Delete source') }}</flux:button>
        </flux:modal.trigger>

        <flux:modal name="delete-source" class="max-w-md">
            <div class="space-y-6">
                <flux:heading size="lg">{{ __('Delete :name?', ['name' => $source->name]) }}</flux:heading>
                <flux:text>{{ __('Its ingest URL stops working and its connections are removed.') }}</flux:text>
                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-source-button">{{ __('Delete') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endcan
</section>

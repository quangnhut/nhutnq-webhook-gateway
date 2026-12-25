<?php

use App\Enums\SourceVerifier;
use App\Livewire\Forms\SourceForm;
use App\Models\Source;
use Flux\Flux;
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

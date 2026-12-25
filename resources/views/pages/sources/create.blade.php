<?php

use App\Actions\Sources\CreateSource;
use App\Enums\SourceVerifier;
use App\Livewire\Forms\SourceForm;
use App\Models\Source;
use App\Support\CurrentTeam;
use Flux\Flux;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('New source')] class extends Component {
    public SourceForm $form;

    public function mount(CurrentTeam $currentTeam): void
    {
        Gate::authorize('create', [Source::class, $currentTeam->get()]);
    }

    public function save(CurrentTeam $currentTeam, CreateSource $createSource): void
    {
        $team = $currentTeam->get();

        Gate::authorize('create', [Source::class, $team]);

        $source = $createSource->handle($team, $this->form->attributesToSave());

        Flux::toast(variant: 'success', text: __('Source created.'));

        $this->redirectRoute('sources.show', ['source' => $source], navigate: true);
    }
}; ?>

<section class="w-full max-w-xl space-y-6">
    <flux:heading size="xl" level="1">{{ __('New source') }}</flux:heading>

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

        <flux:button variant="primary" type="submit" data-test="source-save-button">{{ __('Create source') }}</flux:button>
    </form>
</section>

<?php

namespace App\Livewire\Forms;

use App\Enums\SourceVerifier;
use App\Models\Source;
use App\Rules\SourceRules;
use Illuminate\Validation\Rule;
use Livewire\Form;

class SourceForm extends Form
{
    public ?Source $source = null;

    public string $name = '';

    public string $verifier = 'none';

    /**
     * Never filled from the database: a blank value keeps the stored secret.
     */
    public string $verifier_secret = '';

    public string $idempotency_header = '';

    public bool $is_active = true;

    /**
     * Fill the form from an existing source.
     */
    public function setSource(Source $source): void
    {
        $this->source = $source;
        $this->name = $source->name;
        $this->verifier = $source->verifier->value;
        $this->idempotency_header = (string) $source->idempotency_header;
        $this->is_active = $source->is_active;
    }

    /**
     * Validate the form and return the attributes to save.
     *
     * @return array<string, mixed>
     */
    public function attributesToSave(): array
    {
        /** @var array{name: string, verifier: string, verifier_secret: ?string, idempotency_header: ?string, is_active: bool} $validated */
        $validated = $this->validate();

        if ($validated['verifier'] === SourceVerifier::None->value) {
            $validated['verifier_secret'] = null;
        } elseif (blank($validated['verifier_secret'])) {
            unset($validated['verifier_secret']);
        }

        $validated['idempotency_header'] = blank($validated['idempotency_header']) ? null : $validated['idempotency_header'];

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        $rules = SourceRules::fields();
        $rules['verifier_secret'][] = Rule::requiredIf(fn () => $this->verifier !== SourceVerifier::None->value && ! $this->hasStoredSecretFor($this->verifier));

        return $rules;
    }

    /**
     * Determine whether the source already has a secret for the given verifier.
     */
    private function hasStoredSecretFor(string $verifier): bool
    {
        return $this->source !== null
            && $this->source->verifier->value === $verifier
            && $this->source->verifier_secret !== null;
    }
}

<?php

namespace App\Rules;

use App\Enums\SourceVerifier;
use Illuminate\Validation\Rule;

/**
 * Validation rules for a source's fields, shared by the source forms and the API.
 */
final class SourceRules
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function fields(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'verifier' => ['required', Rule::enum(SourceVerifier::class)],
            'verifier_secret' => ['nullable', 'string', 'max:1024'],
            'idempotency_header' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/'],
            'is_active' => ['boolean'],
        ];
    }
}

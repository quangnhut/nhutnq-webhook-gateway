<?php

namespace App\Rules;

use App\Support\BlockedAddressException;
use App\Support\SafeUrl;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Accepts only http(s) URLs whose host resolves to public addresses.
 *
 * This is checked again on every request (OnlyPublicHosts), because DNS can change after saving.
 */
class PublicUrl implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = is_string($value) ? parse_url($value) : false;

        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ! isset($parts['host'])) {
            $fail(__('The :attribute must be an http or https URL.'));

            return;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            $fail(__('Put credentials in a custom header, not in the URL.'));

            return;
        }

        $safeUrl = app(SafeUrl::class);

        try {
            $addresses = $safeUrl->addresses($safeUrl->normalize($parts['host']));
        } catch (BlockedAddressException) {
            $fail(__('The :attribute must point to a public internet address.'));

            return;
        }

        if ($addresses === []) {
            $fail(__('The :attribute host could not be found.'));
        }
    }
}

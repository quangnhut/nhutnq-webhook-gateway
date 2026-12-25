<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Accepts custom headers as an object of name => value, with the same limits as the destination form.
 */
class CustomHeaders implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $fail(__('The :attribute must be an object of header names and values.'));

            return;
        }

        if (count($value) > DestinationRules::MAX_HEADERS) {
            $fail(__('The :attribute may have at most :max headers.', ['max' => DestinationRules::MAX_HEADERS]));

            return;
        }

        $names = array_map(fn ($name) => strtolower((string) $name), array_keys($value));

        if (count(array_unique($names)) !== count($names)) {
            $fail(__('The :attribute has the same header name twice.'));

            return;
        }

        foreach ($value as $name => $headerValue) {
            $validator = Validator::make(
                ['name' => (string) $name, 'value' => $headerValue],
                ['name' => DestinationRules::headerName(), 'value' => ['required', ...DestinationRules::headerValue()]],
                ['name.not_regex' => __('The gateway sets this header itself.')],
            );

            if ($validator->fails()) {
                $fail(__('Header ":name": :error', ['name' => $name, 'error' => $validator->errors()->first()]));

                return;
            }
        }
    }
}

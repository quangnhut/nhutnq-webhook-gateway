<?php

namespace App\Rules;

use App\Enums\HttpMethod;
use Illuminate\Validation\Rule;

/**
 * Validation rules for a destination's fields, shared by the destination forms and the API.
 */
final class DestinationRules
{
    /**
     * Headers the gateway sets itself, which custom headers may not replace.
     */
    public const RESERVED_HEADERS = 'host|content-type|content-length|transfer-encoding|connection|webhook-id|webhook-timestamp|webhook-signature';

    /**
     * Most custom headers a destination may have.
     */
    public const MAX_HEADERS = 20;

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function fields(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new PublicUrl],
            'http_method' => ['required', Rule::enum(HttpMethod::class)],
            'timeout_seconds' => ['required', 'integer', 'between:1,30'],
            'max_attempts' => ['required', 'integer', 'between:1,'.(count(config('gateway.retry_schedule')) + 1)],
            'rate_limit_per_second' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * Rules for one custom header's name.
     *
     * @return array<int, string>
     */
    public static function headerName(): array
    {
        return ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/', 'not_regex:/^('.self::RESERVED_HEADERS.')$/i'];
    }

    /**
     * Rules for one custom header's value, apart from whether it is required.
     *
     * @return array<int, string>
     */
    public static function headerValue(): array
    {
        return ['string', 'max:4096', 'not_regex:/[\r\n]/'];
    }
}

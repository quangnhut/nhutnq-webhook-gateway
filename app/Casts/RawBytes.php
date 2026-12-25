<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads and writes a PostgreSQL bytea column as an exact PHP byte string.
 *
 * Values are written as hex through BytesExpression, so no byte is escaped or re-encoded.
 * PDO returns bytea values as strings or streams, which are returned unchanged.
 *
 * @implements CastsAttributes<string|null, string|null>
 */
class RawBytes implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value instanceof BytesExpression) {
            return $value->bytes;
        }

        if (is_resource($value)) {
            return (string) stream_get_contents($value, -1, 0);
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?BytesExpression
    {
        return is_string($value) ? new BytesExpression($value) : null;
    }
}

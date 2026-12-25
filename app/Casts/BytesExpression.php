<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * Raw bytes waiting to be written to a bytea column, as decode('<hex>', 'hex').
 *
 * The SQL holds only hex digits, so it cannot carry injected SQL.
 */
final readonly class BytesExpression implements Expression
{
    public function __construct(public string $bytes) {}

    /**
     * Get the SQL for the bytes.
     */
    public function getValue(Grammar $grammar): string
    {
        return "decode('".bin2hex($this->bytes)."', 'hex')";
    }
}

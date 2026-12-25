<?php

namespace App\Support;

use JsonException;
use stdClass;

/**
 * Decides whether an event matches a connection's filter.
 *
 * A filter is a group, {"all": [...]} or {"any": [...]}, whose items are rules or
 * other groups. A rule is {"path": "body.type", "op": "eq", "value": "invoice.paid"}.
 * Paths start with "body." (the decoded JSON body) or "headers." (header names are
 * case-insensitive). When the body is not JSON, or there is no body, every body rule is false.
 */
class EventFilter
{
    /**
     * Stands for a path that is not in the event, or a body that is not JSON.
     */
    private readonly object $missing;

    public function __construct()
    {
        $this->missing = new stdClass;
    }

    /**
     * @param  array<string, mixed>|null  $filter
     * @param  array<string, mixed>  $headers
     */
    public function matches(?array $filter, ?string $body, array $headers): bool
    {
        if ($filter === null) {
            return true;
        }

        return $this->matchesNode($filter, $body === null ? $this->missing : $this->decodeBody($body), $headers);
    }

    /**
     * @param  array<mixed>  $node
     * @param  array<string, mixed>  $headers
     */
    private function matchesNode(array $node, mixed $body, array $headers): bool
    {
        if (isset($node['all']) && is_array($node['all'])) {
            foreach ($node['all'] as $child) {
                if (! is_array($child) || ! $this->matchesNode($child, $body, $headers)) {
                    return false;
                }
            }

            return true;
        }

        if (isset($node['any']) && is_array($node['any'])) {
            foreach ($node['any'] as $child) {
                if (is_array($child) && $this->matchesNode($child, $body, $headers)) {
                    return true;
                }
            }

            return false;
        }

        return $this->matchesRule($node, $body, $headers);
    }

    /**
     * @param  array<mixed>  $rule
     * @param  array<string, mixed>  $headers
     */
    private function matchesRule(array $rule, mixed $body, array $headers): bool
    {
        $path = $rule['path'] ?? null;
        $op = $rule['op'] ?? null;
        $expected = $rule['value'] ?? null;

        if (! is_string($path) || ! is_string($op)) {
            return false;
        }

        [$root, $rest] = array_pad(explode('.', $path, 2), 2, '');

        if ($root === 'body') {
            if ($body === $this->missing) {
                return false;
            }

            return $this->compare($op, $this->bodyValue($body, $rest), $expected);
        }

        if ($root === 'headers') {
            $values = $headers[strtolower($rest)] ?? [];
            $values = is_array($values) ? $values : [$values];

            if ($op === 'neq') {
                return ! in_array($expected, $values, true);
            }

            foreach ($values === [] ? [$this->missing] : $values as $value) {
                if ($this->compare($op, $value, $expected)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function compare(string $op, mixed $actual, mixed $expected): bool
    {
        if ($op === 'exists') {
            return $actual !== $this->missing;
        }

        if ($actual === $this->missing) {
            return $op === 'neq';
        }

        return match ($op) {
            'eq' => $actual === $expected,
            'neq' => $actual !== $expected,
            'in' => is_array($expected) && in_array($actual, $expected, true),
            'starts_with' => is_string($actual) && is_string($expected) && str_starts_with($actual, $expected),
            default => false,
        };
    }

    private function bodyValue(mixed $body, string $path): mixed
    {
        if ($path === '') {
            return $body;
        }

        foreach (explode('.', $path) as $segment) {
            if (! is_array($body) || ! array_key_exists($segment, $body)) {
                return $this->missing;
            }

            $body = $body[$segment];
        }

        return $body;
    }

    private function decodeBody(string $body): mixed
    {
        try {
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->missing;
        }
    }
}

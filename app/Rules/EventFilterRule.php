<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Accepts a connection filter that EventFilter understands: a group {"all": [...]} or {"any": [...]} of rules
 * {"path": "body.type", "op": "eq", "value": "invoice.paid"} and nested groups.
 */
class EventFilterRule implements ValidationRule
{
    private const OPERATORS = ['eq', 'neq', 'in', 'exists', 'starts_with'];

    private const MAX_DEPTH = 5;

    private const MAX_NODES = 100;

    private int $nodes = 0;

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $this->nodes = 0;
        $error = $this->groupError($value, 1);

        if ($error !== null) {
            $fail(__('The :attribute is not a valid filter: :error', ['error' => $error]));
        }
    }

    private function groupError(mixed $node, int $depth): ?string
    {
        if (! is_array($node) || array_keys($node) !== ['all'] && array_keys($node) !== ['any']) {
            return __('a group must be an object with only "all" or "any".');
        }

        $children = reset($node);

        if (! is_array($children) || $children === [] || ! array_is_list($children)) {
            return __('"all" and "any" must be a list with at least one item.');
        }

        foreach ($children as $child) {
            if (++$this->nodes > self::MAX_NODES) {
                return __('it has more than :max rules and groups.', ['max' => self::MAX_NODES]);
            }

            $error = is_array($child) && (array_key_exists('all', $child) || array_key_exists('any', $child))
                ? ($depth >= self::MAX_DEPTH ? (string) __('groups nest more than :max deep.', ['max' => self::MAX_DEPTH]) : $this->groupError($child, $depth + 1))
                : $this->ruleError($child);

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    private function ruleError(mixed $rule): ?string
    {
        if (! is_array($rule) || array_diff(array_keys($rule), ['path', 'op', 'value']) !== []) {
            return __('a rule must be an object with "path", "op" and "value".');
        }

        $path = $rule['path'] ?? null;

        if (! is_string($path) || preg_match('/^(body(\.[^.]+)*|headers\.[^.]+)$/', $path) !== 1) {
            return __('a path must be "body", start with "body." or be "headers.<name>".');
        }

        $op = $rule['op'] ?? null;

        if (! in_array($op, self::OPERATORS, true)) {
            return __('"op" must be one of :ops.', ['ops' => implode(', ', self::OPERATORS)]);
        }

        if ($op !== 'exists' && ! array_key_exists('value', $rule)) {
            return __('"value" is required for ":op".', ['op' => $op]);
        }

        if ($op === 'in' && (! is_array($rule['value']) || ! array_is_list($rule['value']))) {
            return __('"value" must be a list for "in".');
        }

        if ($op === 'starts_with' && ! is_string($rule['value'])) {
            return __('"value" must be a string for "starts_with".');
        }

        return null;
    }
}

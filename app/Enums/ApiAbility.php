<?php

namespace App\Enums;

/**
 * What an API token may do. The abilities do not include each other, and the token's user still needs the
 * team role for the action.
 */
enum ApiAbility: string
{
    case Read = 'read';
    case Write = 'write';
    case Replay = 'replay';

    /**
     * Get the display description of the ability.
     */
    public function description(): string
    {
        return match ($this) {
            self::Read => 'List and show sources, destinations, connections, events, deliveries and bulk replays',
            self::Write => 'Create, change and delete sources, destinations and connections, and cancel deliveries',
            self::Replay => 'Replay deliveries, one at a time or in bulk',
        };
    }
}

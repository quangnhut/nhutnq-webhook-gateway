<?php

namespace App\Enums;

enum DestinationStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case CircuitOpen = 'circuit_open';

    /**
     * Get the badge colour for the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Active => 'green',
            self::Paused => 'zinc',
            self::CircuitOpen => 'red',
        };
    }
}

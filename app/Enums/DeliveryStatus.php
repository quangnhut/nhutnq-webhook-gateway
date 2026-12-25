<?php

namespace App\Enums;

enum DeliveryStatus: string
{
    case Pending = 'pending';
    case InFlight = 'in_flight';
    case Succeeded = 'succeeded';
    case RetryScheduled = 'retry_scheduled';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /**
     * Get the badge colour for the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Succeeded => 'green',
            self::Failed => 'red',
            self::RetryScheduled => 'amber',
            self::InFlight => 'sky',
            self::Pending, self::Cancelled => 'zinc',
        };
    }

    /**
     * Get the display label for the status.
     */
    public function label(): string
    {
        return str_replace('_', ' ', $this->value);
    }
}

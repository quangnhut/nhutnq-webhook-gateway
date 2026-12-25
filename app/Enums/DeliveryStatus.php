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
}

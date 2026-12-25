<?php

namespace App\Enums;

enum DestinationStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    case CircuitOpen = 'circuit_open';
}

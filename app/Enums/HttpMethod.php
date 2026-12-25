<?php

namespace App\Enums;

enum HttpMethod: string
{
    case Post = 'POST';
    case Put = 'PUT';
    case Patch = 'PATCH';
}

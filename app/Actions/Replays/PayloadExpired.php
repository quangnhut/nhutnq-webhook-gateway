<?php

namespace App\Actions\Replays;

use RuntimeException;

/**
 * An event that cannot be sent again because its payload has expired. The message is meant for the user.
 */
class PayloadExpired extends RuntimeException {}

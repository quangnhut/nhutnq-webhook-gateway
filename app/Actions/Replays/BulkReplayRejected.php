<?php

namespace App\Actions\Replays;

use RuntimeException;

/**
 * A bulk replay that cannot start. The message is meant for the user.
 */
class BulkReplayRejected extends RuntimeException {}

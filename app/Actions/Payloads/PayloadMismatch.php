<?php

namespace App\Actions\Payloads;

use RuntimeException;

/**
 * The body read back from MongoDB is not the body that was copied there.
 */
class PayloadMismatch extends RuntimeException {}

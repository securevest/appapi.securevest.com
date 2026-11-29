<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Something stopped the transfer BEFORE it was sent to VFD (integration
 * switched off, a database error while recording it, ...). No money moved,
 * so it is safe for the caller to release any reservation.
 */
class VfdNotSentException extends RuntimeException
{
}
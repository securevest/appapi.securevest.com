<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Another money operation for the same customer is already running.
 * The message is safe to show to the customer.
 */
class WalletBusyException extends RuntimeException
{
}
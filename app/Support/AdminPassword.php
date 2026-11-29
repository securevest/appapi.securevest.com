<?php

namespace App\Support;

use Illuminate\Validation\Rules\Password;

/**
 * The one password rule for admin accounts, everywhere a password is set.
 */
class AdminPassword
{
    public static function rule(): Password
    {
        return Password::min(12)->mixedCase()->numbers();
    }
}
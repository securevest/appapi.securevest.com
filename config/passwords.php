<?php

return [
    // Refuse passwords found in known data breaches (haveibeenpwned range API;
    // only the first 5 characters of the password's SHA-1 hash are sent).
    'check_breached' => (bool) env('PASSWORD_CHECK_BREACHED', false),
];

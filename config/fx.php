<?php

/*
 * Dollar wallet and Naira <-> dollar conversion.
 *
 * Off by default. Turn on (FX_ENABLED=true) only after VFD has confirmed
 * that customer dollar balances are allowed under the partnership, and after
 * finance has set today's buy and sell rates on the dashboard.
 */
return [
    'enabled' => (bool) env('FX_ENABLED', false),
];

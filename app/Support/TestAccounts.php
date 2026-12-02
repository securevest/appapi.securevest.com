<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Test accounts hold pretend money. Reports, totals and reconciliation leave
 * them out: use ->whereNotIn('user_id', TestAccounts::ids()).
 *
 * Closed test accounts (soft-deleted) are included, so what they did while
 * testing stays out of the numbers after "End testing".
 */
class TestAccounts
{
    public static function ids(): Builder
    {
        return User::withTrashed()->where('is_tester', true)->select('id');
    }
}

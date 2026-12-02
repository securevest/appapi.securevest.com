<?php

namespace App\Services;

use App\Models\BillPayment;
use App\Models\CardOperation;
use App\Models\PoolCheck;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\Vfd\VfdClient;
use App\Support\TestAccounts;

/**
 * Once a day: is the corporate account enough to cover what SecureVest owes?
 *
 *   owed = savings (saved + interest, active and matured plans)
 *        + dollar balances, at the sell rate (what SecureVest pays to turn them back into Naira)
 *        + refunds in progress (bills and card payments being sent back)
 *
 *   short     the corporate account holds less than that
 *   dropping  it fell by more than wallet_guard.pool_drop_percent since the last check
 *
 * Admins are emailed a summary every day; the subject says when something is wrong.
 */
class PoolCheckService
{
    public function __construct(
        private VfdClient $vfd,
        private FxSettings $fx,
        private AdminAlerts $alerts,
    ) {}

    public function run(bool $email = true): PoolCheck
    {
        $savings = round((float) SavingsPlan::whereNotIn('user_id', TestAccounts::ids())
            ->whereIn('status', ['active', 'matured'])
            ->where('currency', 'NGN')
            ->selectRaw('COALESCE(SUM(saved_amount + interest_earned), 0) as total')
            ->value('total'), 2);

        $usd = round((float) User::where('is_tester', false)->sum('usd_balance'), 2);
        $rate = (float) ($this->fx->all()['usd_sell_rate'] ?? 0);
        $usdNgn = $rate > 0 ? round($usd * $rate, 2) : 0.0;

        $refunds = round(
            (float) BillPayment::whereNotIn('user_id', TestAccounts::ids())->where('status', BillPayment::REFUND_PENDING)->sum('amount')
            + (float) CardOperation::whereNotIn('user_id', TestAccounts::ids())->where('status', CardOperation::REFUND_PENDING)->where('paid_in', 'NGN')->sum('ngn_amount'),
            2,
        );

        $owed = round($savings + $usdNgn + $refunds, 2);

        $corporate = null;
        $account = (string) config('vfd.corporate_account');

        if (config('vfd.enabled') && $account !== '') {
            $enquiry = $this->vfd->accountEnquiry($account);
            $corporate = ($enquiry['success'] ?? false) ? round((float) $enquiry['account_balance'], 2) : null;
        }

        $previous = PoolCheck::whereNotNull('corporate_balance')->latest('id')->first();
        $change = ($corporate !== null && $previous && (float) $previous->corporate_balance > 0)
            ? round((($corporate - (float) $previous->corporate_balance) / (float) $previous->corporate_balance) * 100, 2)
            : null;

        $dropLimit = (float) config('wallet_guard.pool_drop_percent', 20);

        $status = match (true) {
            $corporate === null => PoolCheck::UNAVAILABLE,
            $corporate < $owed => PoolCheck::SHORT,
            $change !== null && $change <= -$dropLimit => PoolCheck::DROPPING,
            default => PoolCheck::OK,
        };

        $notes = [];
        if ($corporate === null) {
            $notes[] = config('vfd.enabled') ? 'VFD did not answer for the corporate account.' : 'VFD is switched off.';
        }
        if ($usd > 0 && $rate <= 0) {
            $notes[] = 'No dollar sell rate is set, so dollar balances are not included in what is owed.';
        }

        $check = PoolCheck::create([
            'status' => $status,
            'corporate_balance' => $corporate,
            'savings_owed' => $savings,
            'usd_owed' => $usd,
            'usd_rate' => $rate > 0 ? $rate : null,
            'usd_owed_ngn' => $usdNgn,
            'refunds_owed' => $refunds,
            'total_owed' => $owed,
            'cover' => $corporate !== null ? round($corporate - $owed, 2) : null,
            'previous_balance' => $previous?->corporate_balance,
            'change_percent' => $change,
            'note' => $notes ? implode(' ', $notes) : null,
        ]);

        if ($email && $this->email($check)) {
            $check->forceFill(['emailed_at' => now()])->save();
        }

        return $check->fresh();
    }

    private function email(PoolCheck $c): bool
    {
        $n = fn ($v) => $v === null ? '–' : '₦' . number_format((float) $v, 2);

        $subject = match ($c->status) {
            PoolCheck::SHORT => 'SHORT: corporate account is ' . $n(abs((float) $c->cover)) . ' below what is owed',
            PoolCheck::DROPPING => 'Corporate account dropped ' . abs((float) $c->change_percent) . '% since the last check',
            PoolCheck::UNAVAILABLE => 'Daily corporate account check: balance unavailable',
            default => 'Daily corporate account check: covered',
        };

        return $this->alerts->send(
            $subject,
            'The corporate account at VFD compared with everything SecureVest owes customers.',
            [
                'Corporate account (VFD)' => $n($c->corporate_balance),
                'Savings owed (with interest)' => $n($c->savings_owed),
                'Dollar balances' => '$' . number_format((float) $c->usd_owed, 2) . ($c->usd_rate ? ' at ₦' . number_format((float) $c->usd_rate, 2) . ' = ' . $n($c->usd_owed_ngn) : ''),
                'Refunds in progress' => $n($c->refunds_owed),
                'Total owed' => $n($c->total_owed),
                ($c->cover !== null && (float) $c->cover < 0 ? 'Shortfall' : 'Above what is owed') => $c->cover !== null ? $n(abs((float) $c->cover)) : '–',
                'Change since last check' => $c->change_percent !== null ? ((float) $c->change_percent > 0 ? '+' : '') . $c->change_percent . '%' : '–',
            ],
            [],
            match ($c->status) {
                PoolCheck::SHORT => 'Top up the corporate account and find where the money went before customers withdraw.',
                PoolCheck::DROPPING => 'Check the corporate account statement for unexpected debits.',
                PoolCheck::UNAVAILABLE => $c->note,
                default => null,
            },
        );
    }
}

<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\Device;
use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demo accounts for walkthroughs, on a LOCAL or test setup only (VFD off).
 *
 *   php artisan demo:accounts                  create them (or give them new passwords and PINs)
 *   php artisan demo:accounts --trust-devices  after signing in on the demo phone: let it move money
 *
 *   new.demo@securevest.test    Tier 0, just signed up
 *   tier1.demo@securevest.test  Tier 1, about ₦129k, a short history
 *   tier3.demo@securevest.test  Tier 3, history, two savings plans, $100
 *   admin.demo@securevest.test  super admin for the dashboard
 *
 * Passwords and PINs are random and printed here only. History is added once:
 * running the command again keeps it and only changes passwords and PINs.
 * Every wallet matches its ledger, so the balance check never trips.
 */
class DemoAccounts extends Command
{
    protected $signature = 'demo:accounts {--trust-devices : Trust every device the demo customers have signed in on}';

    protected $description = 'Create demo customers and a demo admin for a walkthrough (never in production)';

    private const DOMAIN = 'securevest.test';

    public function handle(TransactionHashService $hashes): int
    {
        if (app()->environment('production') || config('vfd.enabled')) {
            $this->error('Demo accounts are for a local or test setup with VFD switched off. Nothing was done.');

            return self::FAILURE;
        }

        if ($this->option('trust-devices')) {
            return $this->trustDevices();
        }

        $printed = [];

        DB::transaction(function () use ($hashes, &$printed) {
            $printed[] = $this->customer('new', 'Tolu', 'Bello', '08000000001', 0, $hashes);
            $printed[] = $this->customer('tier1', 'Kemi', 'Adeyemi', '08000000002', 1, $hashes);
            $printed[] = $this->customer('tier3', 'Chidi', 'Okafor', '08000000003', 3, $hashes);
            $printed[] = $this->admin();
        });

        $this->newLine();
        $this->table(['Account', 'Email', 'Password', 'PIN', 'Balance'], $printed);
        $this->newLine();
        $this->line('Sign-in codes are emailed. With MAIL_MAILER=log, find them in storage/logs/laravel.log.');
        $this->line('After signing in on the demo phone, run:  php artisan demo:accounts --trust-devices');
        $this->line('The admin sets up an authenticator app on first sign-in: do it before the call.');

        return self::SUCCESS;
    }

    // ─────────────────────────────────────────────────────────────────────

    private function customer(string $key, string $first, string $last, string $phone, int $tier, TransactionHashService $hashes): array
    {
        $email = "{$key}.demo@" . self::DOMAIN;
        $password = Str::password(12, symbols: false);
        $pin = $tier > 0 ? (string) random_int(1000, 9999) : null;

        $user = User::where('email', $email)->first() ?? new User();

        $user->forceFill([
            'first_name' => $first,
            'last_name' => $last,
            'username' => "{$key}demo",
            'email' => $email,
            'phone_number' => $phone,
            'password' => $password,
            'email_verified_at' => $user->email_verified_at ?? now(),
            'status' => 'active',
            'tier' => $tier,
            'date_of_birth' => '1992-05-14',
            'gender' => $tier === 3 ? 'male' : 'female',
        ]);

        if ($pin !== null) {
            $user->forceFill(['pin' => $pin, 'pin_set_at' => now()]);
        }

        if ($tier >= 1) {
            $user->forceFill([
                'bvn_verified_at' => $user->bvn_verified_at ?? now()->subDays(45),
                'vfd_account_number' => $user->vfd_account_number ?? '99000000' . str_pad((string) $tier, 2, '0', STR_PAD_LEFT),
                'vfd_account_name' => "{$first} {$last}",
                'vfd_account_created_at' => $user->vfd_account_created_at ?? now()->subDays(45),
            ]);
        }

        if ($tier >= 3) {
            $user->forceFill([
                'nin_verified_at' => $user->nin_verified_at ?? now()->subDays(44),
                'address_line' => '12 Oyemekun Road',
                'city' => 'Akure',
                'state' => 'Ondo',
                'address_verified_at' => $user->address_verified_at ?? now()->subDays(43),
            ]);
        }

        if (!$user->exists) {
            $user->forceFill(['ngn_balance' => 0, 'usd_balance' => 0, 'referral_code' => strtoupper("{$key}DEMO")]);
        }

        $user->save();

        if (!Transaction::where('user_id', $user->id)->exists()) {
            match ($tier) {
                1 => $this->tier1History($user, $hashes),
                3 => $this->tier3History($user, $hashes),
                default => null,
            };
        }

        $user->refresh();

        return [
            ucfirst($key === 'new' ? 'New customer' : "Tier {$tier}"),
            $email,
            $password,
            $pin ?? '(set in the app)',
            '₦' . number_format((float) $user->ngn_balance, 2) . ((float) $user->usd_balance > 0 ? ' · $' . number_format((float) $user->usd_balance, 2) : ''),
        ];
    }

    private function admin(): array
    {
        $email = 'admin.demo@' . self::DOMAIN;
        $password = Str::password(14, symbols: false);

        $admin = Admin::where('email', $email)->first() ?? new Admin();
        $admin->forceFill(['name' => 'Demo Admin', 'email' => $email, 'password' => $password, 'role' => 'super_admin'])->save();

        return ['Admin (super admin)', $email, $password, '–', '–'];
    }

    private function trustDevices(): int
    {
        $ids = User::where('email', 'like', '%.demo@' . self::DOMAIN)->pluck('id');
        $count = Device::whereIn('user_id', $ids)->where('is_trusted', false)->update(['is_trusted' => true]);

        $this->info("{$count} demo device(s) trusted.");

        return self::SUCCESS;
    }

    // ─── History: every row moves the balance, so the ledger always adds up ──

    private function tier1History(User $user, TransactionHashService $hashes): void
    {
        $this->entries($user, $hashes, [
            [5, 'credit', 'funding', 'NGN', 150000, 0, 'Deposit from Kemi Adeyemi · Access Bank'],
            [3, 'debit', 'transfer', 'NGN', 20000, 25, 'Transfer to Bola Ade · GTBank'],
            [1, 'debit', 'airtime', 'NGN', 1000, 0, 'MTN airtime · 08031234567'],
        ]);
    }

    private function tier3History(User $user, TransactionHashService $hashes): void
    {
        $this->entries($user, $hashes, [
            [40, 'credit', 'funding', 'NGN', 600000, 0, 'Deposit from Chidi Okafor · Zenith Bank'],
            [38, 'debit', 'savings', 'NGN', 200000, 0, 'Fixed savings: House rent'],
            [30, 'credit', 'funding', 'NGN', 450000, 0, 'Deposit from Okafor Ventures · UBA'],
            [20, 'debit', 'transfer', 'NGN', 120000, 75, 'Transfer to Ngozi Eze · First Bank'],
            [15, 'debit', 'savings', 'NGN', 50000, 0, 'Flexi savings: Emergency fund'],
            [10, 'debit', 'airtime', 'NGN', 2000, 0, 'Airtel airtime · 08021234567'],
            [8, 'debit', 'conversion', 'NGN', 165000, 0, 'Converted ₦165,000.00 to $100.00 at ₦1,650.00/$1'],
            [8, 'credit', 'conversion', 'USD', 100, 0, 'Received $100.00 for ₦165,000.00'],
            [6, 'debit', 'data', 'NGN', 3500, 0, 'MTN data 10GB · 08031234567'],
            [3, 'credit', 'funding', 'NGN', 180000, 0, 'Deposit from Chidi Okafor · Zenith Bank'],
            [1, 'debit', 'cable', 'NGN', 9000, 0, 'DStv Compact · 7012345678'],
        ]);

        $start = now()->subDays(38);
        SavingsPlan::forceCreate([
            'user_id' => $user->id,
            'type' => 'fixed',
            'title' => 'House rent',
            'currency' => 'NGN',
            'saved_amount' => 200000,
            'principal_amount' => 200000,
            'interest_rate' => 16,
            'interest_disabled' => false,
            'interest_earned' => round(200000 * 0.16 * 38 / 365, 2),
            'tenure_days' => 90,
            'start_date' => $start->toDateString(),
            'maturity_date' => $start->copy()->addDays(90)->toDateString(),
            'auto_renew' => false,
            'is_locked' => true,
            'status' => 'active',
            'created_at' => $start,
            'updated_at' => now(),
        ]);

        SavingsPlan::forceCreate([
            'user_id' => $user->id,
            'type' => 'flexi',
            'title' => 'Emergency fund',
            'currency' => 'NGN',
            'saved_amount' => 50000,
            'interest_rate' => 15,
            'interest_disabled' => false,
            'interest_earned' => round(50000 * 0.15 * 15 / 365, 2),
            'auto_debit' => false,
            'status' => 'active',
            'created_at' => now()->subDays(15),
            'updated_at' => now(),
        ]);
    }

    /** @param array<int, array{0:int,1:string,2:string,3:string,4:float,5:float,6:string}> $rows  days ago, type, category, currency, amount, fee, narration */
    private function entries(User $user, TransactionHashService $hashes, array $rows): void
    {
        $ngn = (float) $user->ngn_balance;
        $usd = (float) $user->usd_balance;

        foreach ($rows as $i => [$daysAgo, $type, $category, $currency, $amount, $fee, $narration]) {
            $total = round($amount + $fee, 2);
            $sign = $type === 'credit' ? 1 : -1;
            $ngnBefore = $ngn;
            $usdBefore = $usd;

            if ($currency === 'NGN') {
                $ngn = round($ngn + $sign * ($type === 'credit' ? $amount : $total), 2);
            } else {
                $usd = round($usd + $sign * ($type === 'credit' ? $amount : $total), 2);
            }

            $when = now()->subDays($daysAgo)->setTime(9 + $i % 8, 15 + $i * 3 % 40);

            $txn = new Transaction();
            $txn->forceFill([
                'reference' => 'DEMO-' . Str::upper(Str::random(14)),
                'user_id' => $user->id,
                'transaction_category_id' => $this->categoryId($category),
                'type' => $type,
                'channel' => 'app',
                'currency' => $currency,
                'amount' => $amount,
                'fee' => $fee,
                'total_amount' => $type === 'credit' ? $amount : $total,
                'ngn_balance_before' => $ngnBefore,
                'ngn_balance_after' => $ngn,
                'usd_balance_before' => $usdBefore,
                'usd_balance_after' => $usd,
                'status' => 'successful',
                'initiated_at' => $when,
                'completed_at' => $when,
                'provider' => 'demo',
                'narration' => $narration,
                'created_at' => $when,
                'updated_at' => $when,
            ])->save();

            $hashes->chainAndSave($txn);
        }

        $user->forceFill(['ngn_balance' => $ngn, 'usd_balance' => $usd])->save();
    }

    private array $categories = [];

    private function categoryId(string $slug): ?int
    {
        return $this->categories[$slug] ??= TransactionCategory::where('slug', $slug)->value('id')
            ?? TransactionCategory::where('slug', $slug === 'conversion' ? 'funding' : 'transfer')->value('id');
    }
}

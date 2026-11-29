<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\VirtualAccount;
use App\Services\ActivityLogger;
use App\Services\CustomerRiskScoringService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Removes KYC that came from the old simulator (no real NIN/BVN/address
 * check ever happened), so those customers verify again with VFD.
 *
 *   php artisan kyc:reset-simulated            dry run: lists who would be reset
 *   php artisan kyc:reset-simulated --force    applies it
 *
 * Only touches customers with no real VFD account.
 */
class ResetSimulatedKyc extends Command
{
    protected $signature = 'kyc:reset-simulated {--force : Apply the changes (default is a dry run)}';
    protected $description = 'Reset KYC that was produced by the old simulator';

    public function handle(CustomerRiskScoringService $risk): int
    {
        $users = User::query()
            ->whereNull('vfd_account_number')
            ->where(function ($q) {
                $q->whereNotNull('nin_verified_at')
                    ->orWhereNotNull('bvn_verified_at')
                    ->orWhereNotNull('address_verified_at')
                    ->orWhere('tier', '>', 0);
            })
            ->orderBy('id')
            ->get();

        if ($users->isEmpty()) {
            $this->info('No simulated KYC found.');
            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Username', 'Tier', 'NIN', 'BVN', 'Address', 'Fake accounts', 'NGN balance'],
            $users->map(fn (User $u) => [
                $u->id,
                $u->username,
                $u->tier,
                $u->nin_verified_at ? 'yes' : '',
                $u->bvn_verified_at ? 'yes' : '',
                $u->address_verified_at ? 'yes' : '',
                VirtualAccount::where('user_id', $u->id)->where('provider', 'like', 'simulated_%')->count(),
                number_format((float) $u->ngn_balance, 2),
            ])->all(),
        );

        if (!$this->option('force')) {
            $this->warn('Dry run: nothing changed. Run again with --force to reset these ' . $users->count() . ' customer(s).');
            return self::SUCCESS;
        }

        foreach ($users as $user) {
            DB::transaction(function () use ($user) {
                $user->forceFill([
                    'nin' => null,
                    'nin_hash' => null,
                    'nin_verified_at' => null,
                    'bvn' => null,
                    'bvn_hash' => null,
                    'bvn_verified_at' => null,
                    'address_verified_at' => null,
                    'tier' => 0,
                ])->save();

                VirtualAccount::where('user_id', $user->id)->where('provider', 'like', 'simulated_%')->delete();
            });

            ActivityLogger::log(
                userId: $user->id,
                action: 'kyc_reset',
                description: 'Simulated KYC removed; customer must verify again with VFD',
            );

            try {
                $risk->assess($user->fresh());
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->info('Reset ' . $users->count() . ' customer(s).');

        if ($users->contains(fn (User $u) => (float) $u->ngn_balance > 0)) {
            $this->warn('Some of these customers have a wallet balance. No real money backs it, because VFD was never connected. Decide what to do with those balances before launch.');
        }

        return self::SUCCESS;
    }
}
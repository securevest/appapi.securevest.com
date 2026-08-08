<?php

namespace App\Services;

use App\Models\User;
use App\Models\VirtualAccount;

class BankSimulatorService
{
    /**
     * The partner banks this app issues virtual accounts through.
     * In a real integration, each of these might be a genuinely separate
     * API call (or, if using an aggregator like Paystack/Anchor/Mono,
     * a single API call per bank_code with the aggregator as `provider`).
     */
    private const PARTNER_BANKS = [
        ['name' => 'Wema Bank', 'code' => '035'],
        ['name' => 'Providus Bank', 'code' => '101'],
        ['name' => 'VBank', 'code' => '090110'],
        ['name' => 'Moniepoint MFB', 'code' => '50515'],
    ];

    /**
     * Provisions one virtual account per partner bank for this user.
     * Simulates a real API call per bank — including realistic latency
     * and a small chance of simulated failure — so the calling code
     * (and the Flutter UI consuming it later) behaves like it would
     * against a real, sometimes-flaky banking API.
     */
    public function provisionAccountsFor(User $user): array
    {
        $accountName = $this->buildAccountName($user);
        $results = [];

        foreach (self::PARTNER_BANKS as $bank) {
            $results[] = $this->callSimulatedBankApi($user, $bank, $accountName);
        }

        return $results;
    }

    private function callSimulatedBankApi(User $user, array $bank, string $accountName): VirtualAccount
    {
        // Simulate network latency of a real API call
        usleep(random_int(150_000, 400_000)); // 150–400ms

        // Simulate an occasional provider-side failure (~3% of the time),
        // so downstream code has to handle real-world failure paths.
        $didFail = random_int(1, 100) <= 3;

        if ($didFail) {
            return VirtualAccount::updateOrCreate(
                ['user_id' => $user->id, 'bank_code' => $bank['code']],
                [
                    'bank_name' => $bank['name'],
                    'account_number' => '0000000000',
                    'account_name' => $accountName,
                    'provider' => 'simulated_' . str($bank['name'])->slug('_'),
                    'provider_reference' => null,
                    'provider_response' => [
                        'simulated' => true,
                        'status' => 'failed',
                        'error' => 'Bank API temporarily unavailable',
                    ],
                    'status' => 'failed',
                    'failure_reason' => 'Bank API temporarily unavailable',
                ]
            );
        }

        $accountNumber = $this->generateAccountNumber($bank['code'], $user->id);
        $reference = 'SIM-' . strtoupper(str()->random(10));

        return VirtualAccount::updateOrCreate(
            ['user_id' => $user->id, 'bank_code' => $bank['code']],
            [
                'bank_name' => $bank['name'],
                'account_number' => $accountNumber,
                'account_name' => $accountName,
                'provider' => 'simulated_' . str($bank['name'])->slug('_'),
                'provider_reference' => $reference,
                'provider_response' => [
                    'simulated' => true,
                    'status' => 'success',
                    'account_number' => $accountNumber,
                    'account_name' => $accountName,
                    'bank_code' => $bank['code'],
                    'reference' => $reference,
                ],
                'status' => 'active',
                'failure_reason' => null,
            ]
        );
    }

    /**
     * Deterministic-but-realistic 10-digit account number, derived from
     * the bank code + user id so it's stable across retries/reruns
     * rather than randomly changing every time this method is called.
     */
    private function generateAccountNumber(string $bankCode, int $userId): string
    {
        $seed = crc32($bankCode . '-' . $userId . '-' . config('app.key'));
        $number = (string) ($seed % 10_000_000_000);
        return str_pad($number, 10, '0', STR_PAD_LEFT);
    }

    private function buildAccountName(User $user): string
    {
        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        $name = $name !== '' ? $name : $user->username;
        return config('app.name') . ' - ' . $name;
    }
}
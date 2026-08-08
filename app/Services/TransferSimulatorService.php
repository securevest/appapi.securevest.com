<?php

namespace App\Services;

class TransferSimulatorService
{
    /**
     * Simulates a NIBSS/bank NUBAN name-enquiry call — given an account
     * number + bank code, returns the account holder's name.
     * Real integration: replace with an actual name-enquiry API call
     * (most BaaS/payment providers expose this, e.g. Paystack's
     * resolve-account endpoint, or a direct NIBSS integration).
     */
    public function resolveAccountName(string $accountNumber, string $bankCode): array
    {
        usleep(random_int(300_000, 700_000));

        // Simulate an occasional "account not found" (~4%).
        if (random_int(1, 100) <= 4) {
            return ['success' => false, 'error' => 'Could not resolve this account. Please check the details and try again.'];
        }

        $firstNames = ['Chidinma', 'Oluwaseun', 'Ibrahim', 'Adaeze', 'Emeka', 'Folake', 'Tunde', 'Ngozi', 'Amina', 'Kelechi'];
        $lastNames = ['Okafor', 'Adeyemi', 'Balogun', 'Eze', 'Yusuf', 'Nwosu', 'Bello', 'Ogunleye', 'Abubakar', 'Chukwu'];

        $seed = crc32($accountNumber . $bankCode);
        mt_srand($seed);

        $name = $firstNames[$seed % count($firstNames)] . ' ' . $lastNames[($seed >> 4) % count($lastNames)];

        return ['success' => true, 'account_name' => strtoupper($name)];
    }

    /**
     * Simulates actually sending money over a bank rail (NIP/interbank
     * transfer). Real integration: this is the call to your BaaS
     * partner's transfer endpoint.
     */
    public function sendTransfer(array $payload): array
    {
        usleep(random_int(500_000, 1_500_000));

        // Simulate an occasional rail failure (~3%) — e.g. destination
        // bank temporarily unreachable, timeout, etc.
        if (random_int(1, 100) <= 3) {
            return [
                'success' => false,
                'error' => 'Transfer failed. Your funds have not been debited.',
                'provider_reference' => null,
            ];
        }

        return [
            'success' => true,
            'provider_reference' => 'SIM-TXN-' . strtoupper(str()->random(12)),
        ];
    }
}
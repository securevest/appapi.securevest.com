<?php

namespace App\Support;

/**
 * VFD transfer response codes and what they mean for our ledger.
 *
 *   SUCCESSFUL: money moved. Settle.
 *   FAILED:     VFD says nothing moved (or it will be reversed). Safe to release.
 *   PENDING:    VFD itself does not know yet. Hold and re-query.
 *   UNKNOWN:    no code, or a code not in this table. Hold and re-query.
 *               NEVER refund on UNKNOWN: the money may already have moved.
 */
class VfdTransferStatus
{
    public const SUCCESSFUL = 'SUCCESSFUL';
    public const FAILED     = 'FAILED';
    public const PENDING    = 'PENDING';
    public const UNKNOWN    = 'UNKNOWN';

    // code => [description, category, reversal_instruction, tsq_required]
    public const CODES = [
        '00'  => ['Approved or Completed Successfully',               self::SUCCESSFUL, 'No Reversal', false],
        '01'  => ['Status Unknown, Please wait for Settlement Report', self::PENDING,    'No Reversal', true],
        '02'  => ['Status Unknown, Please wait for Settlement Report', self::PENDING,    'No Reversal', true],
        '03'  => ['Invalid Sender',                                   self::FAILED,     'Reversal',    false],
        '05'  => ['Do not Honor',                                     self::FAILED,     'Reversal',    false],
        '06'  => ['Dormant Account',                                  self::FAILED,     'Reversal',    false],
        '07'  => ['Invalid Account',                                  self::FAILED,     'Reversal',    false],
        '08'  => ['Account Name Mismatch',                            self::FAILED,     'Reversal',    false],
        '09'  => ['Request Processing in Progress',                   self::PENDING,    'No Reversal', true],
        '12'  => ['Invalid Transaction',                              self::FAILED,     'Reversal',    false],
        '13'  => ['Invalid Amount',                                   self::FAILED,     'Reversal',    false],
        '14'  => ['Invalid Batch Number',                             self::FAILED,     'Reversal',    false],
        '15'  => ['Invalid Session or Record ID',                     self::FAILED,     'Reversal',    false],
        '16'  => ['Unknown Bank Code',                                self::FAILED,     'Reversal',    false],
        '17'  => ['Invalid Channel',                                  self::FAILED,     'Reversal',    false],
        '18'  => ['Wrong Method Call',                                self::FAILED,     'Reversal',    false],
        '21'  => ['Failed with reversal',                             self::FAILED,     'Reversal',    false],
        '25'  => ['Unable to Locate Record',                          self::PENDING,    'No Reversal', true],
        '26'  => ['Successful',                                       self::SUCCESSFUL, 'No Reversal', false],
        '30'  => ['Format Error',                                     self::FAILED,     'Reversal',    false],
        '34'  => ['Suspected Fraud',                                  self::FAILED,     'No Reversal', false],
        '35'  => ['Contact Sending Bank',                             self::FAILED,     'No Reversal', false],
        '51'  => ['No Sufficient Funds',                              self::FAILED,     'No Debit',    false],
        '57'  => ['Transaction not Permitted to Sender',              self::FAILED,     'Reversal',    false],
        '58'  => ['Transaction not Permitted on Channel',             self::FAILED,     'Reversal',    false],
        '61'  => ['Transaction Limit Exceeded',                       self::FAILED,     'Reversal',    false],
        '63'  => ['Security Violation',                               self::FAILED,     'No Reversal', false],
        '65'  => ['Exceeds Withdrawal Frequency',                     self::FAILED,     'Reversal',    false],
        '68'  => ['Response Received Too Late',                       self::FAILED,     'Reversal',    false],
        '69'  => ['Unsuccessful Account/Amount Block',                self::FAILED,     'Reversal',    false],
        '70'  => ['Unsuccessful Account/Amount Block',                self::FAILED,     'Reversal',    false],
        '71'  => ['Empty Mandate Reference Number',                   self::FAILED,     'Reversal',    false],
        '81'  => ['Transaction Failed',                               self::FAILED,     'Reversal',    false],
        '91'  => ['Beneficiary Bank Not Available',                   self::FAILED,     'Reversal',    true],
        '92'  => ['Routing Error',                                    self::FAILED,     'Reversal',    false],
        '94'  => ['Duplicate Transaction',                            self::PENDING,    'No Reversal', true],
        '96'  => ['System Malfunction',                               self::PENDING,    'No Reversal', true],
        '97'  => ['Timeout Waiting for response from Destination',    self::FAILED,     'Reversal',    false],
        '98'  => ['Transaction Exists',                               self::PENDING,    'No Debit',    true],
        '99'  => ['Transaction Failed',                               self::FAILED,     'No Debit',    false],
        '500' => ['Internal server error',                            self::PENDING,    'No Reversal', true],
    ];

    public static function describe(?string $code): array
    {
        if ($code === null || $code === '' || !isset(self::CODES[$code])) {
            return [
                'code'                 => $code,
                'description'          => 'Unknown status code' . ($code ? ": {$code}" : ' (none)'),
                'category'             => self::UNKNOWN, // never FAILED: the money may have moved
                'reversal_instruction' => 'No Reversal',
                'tsq_required'         => true,
                'unmapped'             => true,
            ];
        }

        [$description, $category, $reversal, $tsqRequired] = self::CODES[$code];

        return [
            'code'                 => $code,
            'description'          => $description,
            'category'             => $category,
            'reversal_instruction' => $reversal,
            'tsq_required'         => $tsqRequired,
            'unmapped'             => false,
        ];
    }

    public static function isSuccessful(?string $code): bool
    {
        return self::describe($code)['category'] === self::SUCCESSFUL;
    }

    public static function isDefinitelyFailed(?string $code): bool
    {
        return self::describe($code)['category'] === self::FAILED;
    }
}
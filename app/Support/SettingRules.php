<?php

namespace App\Support;

/**
 * Which settings can be changed from the dashboard, and the safe range for each.
 * Anything not listed here cannot be changed by an admin.
 *
 * unit: percent | naira | usd | naira_per_usd | hours
 */
final class SettingRules
{
    public const GROUPS = ['savings', 'transfers', 'fx', 'cards', 'referrals', 'limits', 'bills'];

    /** @return array<string, array<string, array{label: string, description: string, unit: string, min: float, max: float, integer: bool}>> */
    public static function all(): array
    {
        return [
            'savings' => [
                'fixed_tier_1_rate' => self::rule('Fixed rate, 7 to 60 days', 'Yearly interest rate for Fixed plans of 7 to 60 days.', 'percent', 0, 40),
                'fixed_tier_2_rate' => self::rule('Fixed rate, 61 to 180 days', 'Yearly interest rate for Fixed plans of 61 to 180 days.', 'percent', 0, 40),
                'fixed_tier_3_rate' => self::rule('Fixed rate, 181 to 364 days', 'Yearly interest rate for Fixed plans of 181 to 364 days.', 'percent', 0, 40),
                'fixed_tier_4_rate' => self::rule('Fixed rate, 365 to 1,000 days', 'Yearly interest rate for Fixed plans of 365 to 1,000 days.', 'percent', 0, 40),
                'flexi_interest_rate' => self::rule('Flexi rate', 'Yearly interest rate for Flexi savings.', 'percent', 0, 40),
                'fixed_early_withdrawal_penalty_rate' => self::rule('Early withdrawal penalty', 'Taken from the principal when a Fixed plan is broken before maturity.', 'percent', 0, 10),
                'withholding_tax_rate' => self::rule('Withholding tax', 'Deducted from interest earned.', 'percent', 0, 30),
                'fixed_min_amount' => self::rule('Minimum Fixed plan', 'Smallest principal for a Fixed plan.', 'naira', 100, 10000000, true),
                'target_min_amount' => self::rule('Minimum Target amount', 'Smallest target for a Target plan.', 'naira', 100, 10000000, true),
                'flexi_min_amount' => self::rule('Minimum Flexi start', 'Smallest starting amount for a Flexi plan.', 'naira', 0, 1000000, true),
            ],
            'transfers' => [
                'securevest_fee' => self::rule('SecureVest transfer fee', "SecureVest's own charge on each bank transfer, added to VFD's charge.", 'naira', 0, 1000),
                'vfd_charge' => self::rule('VFD transfer charge', 'What VFD charges SecureVest for each bank transfer. Change only when VFD changes its pricing.', 'naira', 0, 500),
                'stamp_duty' => self::rule('Stamp duty', 'Electronic money transfer levy on bank transfers at or above the threshold.', 'naira', 0, 500),
                'stamp_duty_threshold' => self::rule('Stamp duty applies from', 'Bank transfers of this amount or more pay stamp duty.', 'naira', 0, 10000000),
            ],
            'fx' => [
                'usd_buy_rate' => self::rule('Dollar buy rate', 'Naira a customer pays for $1 when converting Naira to dollars, or paying for a card in Naira.', 'naira_per_usd', 100, 10000),
                'usd_sell_rate' => self::rule('Dollar sell rate', 'Naira a customer receives for $1 when converting dollars to Naira. Cannot be higher than the buy rate.', 'naira_per_usd', 100, 10000),
                'usd_cost_rate' => self::rule('Dollar cost rate', 'What SecureVest pays for $1. Used only to work out profit on conversions; customers never see it.', 'naira_per_usd', 100, 10000),
                'max_usd_balance' => self::rule('Maximum dollar balance', 'The most a customer can hold in their dollar wallet.', 'usd', 0, 100000),
                'min_conversion_usd' => self::rule('Minimum conversion', 'The smallest conversion, in dollars.', 'usd', 1, 1000),
                'max_rate_age_hours' => self::rule('Pause conversions when rates are older than', "If either rate hasn't been set or confirmed for this long, conversions stop until finance sets or confirms the day's rates. At most 24 hours.", 'hours', 1, 24, true),
            ],
            'cards' => [
                'card_creation_fee_usd' => self::rule('Card creation fee', 'Charged once when a customer creates a USD virtual card.', 'usd', 0, 50),
                'card_min_funding_usd' => self::rule('Minimum first funding', 'The smallest amount a new card can be created with.', 'usd', 1, 100),
                'card_max_funding_usd' => self::rule('Maximum per funding', 'The most a customer can add to a card at once.', 'usd', 10, 10000),
                'card_funding_fee_percent' => self::rule('Funding fee', 'Charged on each amount added to a card.', 'percent', 0, 10),
                'card_withdrawal_fee_percent' => self::rule('Withdrawal fee', 'Charged on each amount taken out of a card back to the dollar wallet.', 'percent', 0, 10),
            ],
            'referrals' => [
                'referral_reward_amount' => self::rule('Referral reward', 'Paid to the referrer when the person they referred completes identity verification.', 'naira', 0, 10000),
            ],
            'bills' => [
                'data_markup' => self::rule('Data plan markup', "SecureVest's margin added to MostCheapest's price on every data plan. Customers see the new prices within a minute.", 'naira', 0, 1000, true),
            ],
            'limits' => [
                'tier_1_daily_limit' => self::rule('Tier 1 daily limit', 'The most a Tier 1 customer (BVN and selfie) can send or spend in a day, including charges. Keep it within what VFD allows on Tier 1 accounts, or VFD will refuse the transfers.', 'naira', 0, 100000000, true),
                'tier_2_daily_limit' => self::rule('Tier 2 daily limit', 'The most a Tier 2 customer (NIN added) can send or spend in a day, including charges. Keep it within what VFD allows on Tier 2 accounts.', 'naira', 0, 100000000, true),
                'tier_3_daily_limit' => self::rule('Tier 3 daily limit', 'The most a Tier 3 customer (address verified) can send or spend in a day, including charges. Keep it within what VFD allows on Tier 3 accounts.', 'naira', 0, 100000000, true),
                'tier_1_max_balance' => self::rule('Tier 1 maximum balance', 'The most a Tier 1 customer can hold. Money that would go over it is refused.', 'naira', 0, 1000000000, true),
                'tier_2_max_balance' => self::rule('Tier 2 maximum balance', 'The most a Tier 2 customer can hold.', 'naira', 0, 1000000000, true),
                'tier_3_max_balance' => self::rule('Tier 3 maximum balance', 'The most a Tier 3 customer can hold. Set 0 for no limit.', 'naira', 0, 1000000000, true),
            ],
        ];
    }

    public static function find(string $group, string $key): ?array
    {
        return self::all()[$group][$key] ?? null;
    }

    public static function format(float $value, string $unit): string
    {
        $n = number_format($value, 2);

        return match ($unit) {
            'percent' => "{$n}%",
            'usd' => "\${$n}",
            'naira_per_usd' => "₦{$n} per \$1",
            'hours' => number_format($value, 0) . ' hours',
            default => "₦{$n}",
        };
    }

    private static function rule(string $label, string $description, string $unit, float $min, float $max, bool $integer = false): array
    {
        return compact('label', 'description', 'unit', 'min', 'max', 'integer');
    }
}

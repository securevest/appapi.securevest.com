<?php

// @formatter:off
// phpcs:ignoreFile
/**
 * A helper file for your Eloquent Models
 * Copy the phpDocs from this file to the correct Model,
 * And remove them from this file, to prevent double declarations.
 *
 * @author Barry vd. Heuvel <barryvdh@gmail.com>
 */


namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property string $status status after this change
 * @property string|null $reason
 * @property string|null $notes
 * @property int|null $changed_by
 * @property bool $is_system_generated
 * @property \Illuminate\Support\Carbon $effective_at
 * @property \Illuminate\Support\Carbon|null $lifted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $changedBy
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereChangedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereEffectiveAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereIsSystemGenerated($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereLiftedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereUserId($value)
 */
	class AccountStatusLog extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int|null $user_id
 * @property string $action
 * @property string|null $description
 * @property array<array-key, mixed>|null $metadata
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property int|null $device_id
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\Device|null $device
 * @property-read \Illuminate\Database\Eloquent\Model|\Eloquent|null $subject
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereDeviceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereIpAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereMetadata($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereSubjectId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereSubjectType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereUserAgent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ActivityLog whereUserId($value)
 */
	class ActivityLog extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string $role
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string|null $remember_token
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Notifications\DatabaseNotificationCollection<int, \Illuminate\Notifications\DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \Laravel\Sanctum\PersonalAccessToken> $tokens
 * @property-read int|null $tokens_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereLastLoginAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereRole($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Admin whereUpdatedAt($value)
 */
	class Admin extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property string $account_number
 * @property string $account_name
 * @property string $bank_name
 * @property string|null $bank_code
 * @property bool $is_favorite
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereAccountName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereAccountNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereBankCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereBankName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereIsFavorite($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereLastUsedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereUserId($value)
 */
	class Beneficiary extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property string $device_id
 * @property string|null $platform
 * @property string|null $device_model
 * @property string|null $os_version
 * @property string|null $app_version
 * @property string|null $push_token
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property bool $is_trusted
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereAppVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereDeviceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereDeviceModel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereIpAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereIsTrusted($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereLastUsedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereOsVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device wherePlatform($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device wherePushToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereUserAgent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereUserId($value)
 */
	class Device extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property int|null $beneficiary_id
 * @property int|null $favorite_user_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Beneficiary|null $beneficiary
 * @property-read \App\Models\User|null $favoriteUser
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereBeneficiaryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereFavoriteUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereUserId($value)
 */
	class FavoriteBeneficiary extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $logo_url
 * @property int $transaction_category_id
 * @property string|null $provider_code
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\TransactionCategory $category
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Transaction> $transactions
 * @property-read int|null $transactions_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereLogoUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereProviderCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereSlug($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereTransactionCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Merchant whereUpdatedAt($value)
 */
	class Merchant extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property string $type
 * @property string $title
 * @property string|null $description
 * @property string|null $icon
 * @property string $currency
 * @property numeric $saved_amount
 * @property numeric|null $target_amount
 * @property \Illuminate\Support\Carbon|null $target_date
 * @property string|null $frequency
 * @property numeric|null $contribution_amount
 * @property \Illuminate\Support\Carbon|null $next_contribution_date
 * @property bool $auto_debit
 * @property numeric|null $principal_amount
 * @property numeric|null $interest_rate
 * @property int|null $tenure_days
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $maturity_date
 * @property numeric|null $early_withdrawal_penalty_rate
 * @property bool $auto_renew
 * @property bool $is_locked
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read float $progress
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereAutoDebit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereAutoRenew($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCancelledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereContributionAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereEarlyWithdrawalPenaltyRate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereFrequency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereIcon($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereInterestRate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereIsLocked($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereMaturityDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereNextContributionDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan wherePrincipalAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereSavedAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTargetAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTargetDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTenureDays($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan withoutTrashed()
 */
	class SavingsPlan extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property string $reference
 * @property int $user_id
 * @property int|null $transaction_category_id
 * @property int|null $merchant_id
 * @property int|null $beneficiary_id
 * @property int|null $recipient_user_id
 * @property int|null $sender_user_id
 * @property string $type
 * @property string $channel
 * @property string $currency
 * @property numeric $amount
 * @property numeric $fee
 * @property numeric $total_amount
 * @property numeric $ngn_balance_before
 * @property numeric $ngn_balance_after
 * @property numeric $usd_balance_before
 * @property numeric $usd_balance_after
 * @property string $status
 * @property string|null $failure_reason
 * @property \Illuminate\Support\Carbon $initiated_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property string|null $provider
 * @property string|null $provider_reference
 * @property array<array-key, mixed>|null $provider_response
 * @property string|null $previous_hash
 * @property string|null $hash
 * @property string|null $narration
 * @property string|null $ip_address
 * @property int|null $device_id
 * @property array<array-key, mixed>|null $metadata
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Beneficiary|null $beneficiary
 * @property-read \App\Models\TransactionCategory|null $category
 * @property-read \App\Models\Device|null $device
 * @property-read \App\Models\Merchant|null $merchant
 * @property-read \App\Models\User|null $recipientUser
 * @property-read \App\Models\User|null $senderUser
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereBeneficiaryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereChannel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereDeviceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereFailureReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereFee($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereInitiatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereIpAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereMerchantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereMetadata($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereNarration($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereNgnBalanceAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereNgnBalanceBefore($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction wherePreviousHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereProvider($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereProviderReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereProviderResponse($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereRecipientUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereSenderUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereTotalAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereTransactionCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUsdBalanceAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUsdBalanceBefore($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUserId($value)
 */
	class Transaction extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $icon
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Transaction> $transactions
 * @property-read int|null $transactions_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereIcon($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereSlug($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereUpdatedAt($value)
 */
	class TransactionCategory extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string $username
 * @property string $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string|null $phone_number
 * @property \Illuminate\Support\Carbon|null $phone_verified_at
 * @property string $password
 * @property string|null $pin
 * @property \Illuminate\Support\Carbon|null $pin_set_at
 * @property int $tier
 * @property string|null $date_of_birth
 * @property string|null $gender
 * @property string|null $nin
 * @property \Illuminate\Support\Carbon|null $nin_verified_at
 * @property string|null $bvn
 * @property \Illuminate\Support\Carbon|null $bvn_verified_at
 * @property string|null $address_line
 * @property string|null $city
 * @property string|null $state
 * @property string $country
 * @property \Illuminate\Support\Carbon|null $address_verified_at
 * @property string|null $profile_photo_url
 * @property numeric $ngn_balance
 * @property numeric $usd_balance
 * @property string|null $otp_code
 * @property \Illuminate\Support\Carbon|null $otp_expires_at
 * @property string|null $otp_purpose
 * @property int $otp_attempts
 * @property string|null $referral_code
 * @property int|null $referred_by
 * @property string $status
 * @property string|null $device_token
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property string|null $remember_token
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\ActivityLog> $activityLogs
 * @property-read int|null $activity_logs_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Beneficiary> $beneficiaries
 * @property-read int|null $beneficiaries_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Device> $devices
 * @property-read int|null $devices_count
 * @property-read \Illuminate\Notifications\DatabaseNotificationCollection<int, \Illuminate\Notifications\DatabaseNotification> $notifications
 * @property-read int|null $notifications_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $referredUsers
 * @property-read int|null $referred_users_count
 * @property-read User|null $referrer
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\SavingsPlan> $savingsPlans
 * @property-read int|null $savings_plans_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\AccountStatusLog> $statusLogs
 * @property-read int|null $status_logs_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \Laravel\Sanctum\PersonalAccessToken> $tokens
 * @property-read int|null $tokens_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Transaction> $transactions
 * @property-read int|null $transactions_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\VirtualAccount> $virtualAccounts
 * @property-read int|null $virtual_accounts_count
 * @method static \Database\Factories\UserFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereAddressLine($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereAddressVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereBvn($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereBvnVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCity($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCountry($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereDateOfBirth($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereDeviceToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereEmailVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereFirstName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereGender($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereLastLoginAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereLastName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereNgnBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereNin($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereNinVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereOtpAttempts($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereOtpCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereOtpExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereOtpPurpose($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePassword($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePhoneNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePhoneVerifiedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePin($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User wherePinSetAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereProfilePhotoUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereReferralCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereReferredBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereRememberToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereState($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereTier($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUsdBalance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User whereUsername($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|User withoutTrashed()
 */
	class User extends \Eloquent {}
}

namespace App\Models{
/**
 * @property int $id
 * @property int $user_id
 * @property string $bank_name
 * @property string $bank_code
 * @property string $account_number
 * @property string $account_name
 * @property string $provider
 * @property string|null $provider_reference
 * @property array<array-key, mixed>|null $provider_response
 * @property string $status
 * @property string|null $failure_reason
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereAccountName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereAccountNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereBankCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereBankName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereFailureReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereProvider($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereProviderReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereProviderResponse($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereUserId($value)
 */
	class VirtualAccount extends \Eloquent {}
}


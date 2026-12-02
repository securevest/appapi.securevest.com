<?php

use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\Admin\AdminAmlController;
use App\Http\Controllers\Admin\AdminAuditLogController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminBillPaymentsController;
use App\Http\Controllers\Admin\AdminBillProvidersController;
use App\Http\Controllers\Admin\AdminCardsController;
use App\Http\Controllers\Admin\AdminKycReviewsController;
use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\AdminMfaController;
use App\Http\Controllers\Admin\AdminOverviewController;
use App\Http\Controllers\Admin\AdminProfitController;
use App\Http\Controllers\Admin\AdminPasswordController;
use App\Http\Controllers\Admin\AdminReconciliationController;
use App\Http\Controllers\Admin\AdminWalletFreezesController;
use App\Http\Controllers\Admin\AdminSavingsController;
use App\Http\Controllers\Admin\AdminScreeningController;
use App\Http\Controllers\Admin\AdminSecurityEventsController;
use App\Http\Controllers\Admin\AdminSettingsController;
use App\Http\Controllers\Admin\AdminSupportTicketsController;
use App\Http\Controllers\Admin\AdminSupportSettingsController;
use App\Http\Controllers\Admin\AdminPromoBannersController;
use App\Http\Controllers\Admin\AdminSystemController;
use App\Http\Controllers\Admin\AdminTestersController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\PinController;
use App\Http\Controllers\Auth\PinResetController;
use App\Http\Controllers\BillsController;
use App\Http\Controllers\CurrencyConversionController;
use App\Http\Controllers\DeviceVerificationController;
use App\Http\Controllers\DevToolsController;
use App\Http\Controllers\KycController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\SavingsController;
use App\Http\Controllers\SecurityCenterController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PromoController;
use App\Http\Controllers\PushTokenController;
use App\Http\Controllers\AccountClosureController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\VirtualCardController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\Webhooks\VfdWebhookController;
use App\Http\Middleware\EnsureScreeningCleared;
use App\Http\Middleware\EnsureDeviceTrusted;
use App\Http\Middleware\EnsureWalletNotFrozen;
use App\Support\SettingRules;
use Illuminate\Support\Facades\Route;

/*
 * Rate limiters are defined in App\Providers\AppServiceProvider:
 *   login, admin-login, otp-verify, register, otp-send   (unauthenticated)
 *   pin, transactions, lookups, kyc, api-user            (per authenticated user)
 */

// VFD inward-credit notifications (server to server, not the app).
// Checked by X-Signature, and the IP allowlist when one is set.
Route::post('webhooks/vfd/inward-credit', [VfdWebhookController::class, 'inwardCredit'])->middleware('throttle:120,1');

// Every route in this group — authenticated or not — must come from the
// real mobile app.
Route::middleware('app.origin')->group(function () {

    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('login/verify', [AuthController::class, 'verifyLoginOtp'])->middleware('throttle:otp-verify');
        Route::post('login/resend-otp', [AuthController::class, 'resendLoginOtp'])->middleware('throttle:otp-send');

        Route::post('otp/send', [OtpController::class, 'send'])->middleware('throttle:otp-send');
        Route::post('otp/verify', [OtpController::class, 'verify'])->middleware('throttle:otp-verify');

        Route::post('password/verify-otp', [PasswordResetController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
        Route::post('password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:otp-verify');
    });

    Route::middleware(['auth:sanctum', 'account.active', 'throttle:api-user'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware(['balance.integrity'])->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::get('wallet/balance', [WalletController::class, 'balance'])->middleware('throttle:30,1');
        });

        // PIN
        Route::post('pin/create', [PinController::class, 'create'])->middleware('throttle:pin');
        Route::post('pin/verify', [PinController::class, 'verify'])->middleware('throttle:pin');

        // Forgot PIN: password, email code, and a selfie on verified accounts.
        Route::post('pin/forgot/start', [PinResetController::class, 'start'])->middleware('throttle:pin');
        Route::post('pin/forgot/verify', [PinResetController::class, 'verify'])->middleware('throttle:pin');
        Route::post('pin/forgot/selfie', [PinResetController::class, 'selfie'])->middleware('throttle:kyc');
        Route::post('pin/forgot/reset', [PinResetController::class, 'reset'])->middleware('throttle:pin');

        // KYC with VFD (paid third-party calls)
        Route::get('kyc/status', [KycController::class, 'status']);
        Route::get('kyc/tiers', [KycController::class, 'tiers']);
        Route::middleware('throttle:kyc')->group(function () {
            Route::post('kyc/verify-bvn', [KycController::class, 'verifyBvn']);
            Route::post('kyc/verify-selfie', [KycController::class, 'verifySelfie']);
            Route::post('kyc/verify-nin', [KycController::class, 'verifyNin']);
            Route::post('kyc/confirm-nin-otp', [KycController::class, 'confirmNinOtp']);
            Route::post('kyc/verify-address', [KycController::class, 'verifyAddress']);
        });
        Route::get('wallet/accounts', [KycController::class, 'accounts']);

        // Security Center
        Route::get('security', [SecurityCenterController::class, 'show']);
        Route::get('security/activity', [SecurityCenterController::class, 'activity']);
        Route::post('security/sign-out-others', [SecurityCenterController::class, 'signOutOthers'])->middleware('throttle:pin');

        // Home screen banners
        Route::get('promos', [PromoController::class, 'index']);

        // My Profile (read-only)
        Route::get('profile', [ProfileController::class, 'show']);

        // Close Account: only from a trusted device.
        Route::get('account/close', [AccountClosureController::class, 'check']);
        Route::post('account/close', [AccountClosureController::class, 'close'])->middleware(['throttle:pin', EnsureDeviceTrusted::class]);

        // Customer Service Center
        Route::get('support/contacts', [SupportController::class, 'contacts']);
        Route::get('support/tickets', [SupportController::class, 'index']);
        Route::post('support/tickets', [SupportController::class, 'store'])->middleware('throttle:10,60');
        Route::get('support/tickets/{reference}', [SupportController::class, 'show']);
        Route::post('support/tickets/{reference}/reply', [SupportController::class, 'reply'])->middleware('throttle:30,1');
        Route::post('support/tickets/{reference}/close', [SupportController::class, 'close']);

        // In-app notifications
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
        Route::post('notifications/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');

        // Transfers — read-only
        Route::get('transfer/banks', [TransferController::class, 'banks']);
        Route::get('transfer/recent-beneficiaries', [TransferController::class, 'recentBeneficiaries']);
        Route::get('transfer/limits', [TransferController::class, 'limits']);
        Route::get('transfer/recent-user-recipients', [TransferController::class, 'recentUserRecipients']);

        // Dollar wallet — read-only
        Route::get('fx/rates', [CurrencyConversionController::class, 'rates']);

        // Lookups (paid provider calls / account-existence checks)
        Route::middleware('throttle:lookups')->group(function () {
            Route::post('transfer/resolve-account', [TransferController::class, 'resolveAccount']);
            Route::post('transfer/resolve-user', [TransferController::class, 'resolveUser']);
            Route::post('bills/validate-meter', [BillsController::class, 'validateMeter']);
            Route::post('bills/validate-iuc', [BillsController::class, 'validateIuc']);
            Route::post('fx/quote', [CurrencyConversionController::class, 'quote']);
        });

        // Favourites
        Route::get('transfer/favorites', [TransferController::class, 'favorites']);
        Route::post('transfer/favorites/bank', [TransferController::class, 'addBankFavorite'])->middleware('throttle:lookups');
        Route::post('transfer/favorites/user', [TransferController::class, 'addUserFavorite'])->middleware('throttle:lookups');
        Route::delete('transfer/favorites/{favoriteId}', [TransferController::class, 'removeFavorite'])
            ->whereNumber('favoriteId'); // non-numeric IDs -> 404 instead of a 500

        // Transactions — read-only
        Route::get('transactions/recent', [TransactionController::class, 'recent']);
        Route::get('transactions', [TransactionController::class, 'index']);
        Route::get('transactions/categories', [TransactionController::class, 'categories']);

        // Account security
        Route::post('account/password/request-otp', [AccountSecurityController::class, 'requestPasswordChangeOtp'])
            ->middleware('throttle:otp-send');
        Route::post('account/password/change', [AccountSecurityController::class, 'changePassword'])
            ->middleware(['throttle:pin', EnsureDeviceTrusted::class]);
        Route::post('account/pin/request-otp', [AccountSecurityController::class, 'requestPinChangeOtp'])
            ->middleware('throttle:otp-send');
        Route::post('account/pin/change', [AccountSecurityController::class, 'changePin'])
            ->middleware(['throttle:pin', EnsureDeviceTrusted::class]);

        // New-device check: selfie matched against the BVN photo.
        Route::get('device/status', [DeviceVerificationController::class, 'status']);
        Route::post('device/push-token', [PushTokenController::class, 'store'])->middleware('throttle:30,1');
        Route::delete('device/push-token', [PushTokenController::class, 'destroy']);
        Route::post('device/verify-selfie', [DeviceVerificationController::class, 'verifySelfie'])->middleware('throttle:kyc');

        // Bills, savings, cards, referrals — read-only
        Route::get('bills/catalog', [BillsController::class, 'catalog']);
        Route::get('bills/data-plans', [BillsController::class, 'dataPlans']);
        Route::get('bills/beneficiaries', [BillsController::class, 'beneficiaries']);
        Route::get('savings/rates', [SavingsController::class, 'rates']);
        Route::get('savings', [SavingsController::class, 'index']);
        Route::get('cards', [VirtualCardController::class, 'index']);
        Route::get('cards/{card}/transactions', [VirtualCardController::class, 'transactions'])->whereNumber('card')->middleware('throttle:lookups');
        Route::get('referrals', [ReferralController::class, 'show']);

        // USD virtual cards: profile and card controls (no money moves here).
        Route::middleware([EnsureScreeningCleared::class, EnsureDeviceTrusted::class, 'throttle:pin'])->group(function () {
            Route::post('cards/profile', [VirtualCardController::class, 'profile'])->middleware('throttle:kyc');
            Route::post('cards/{card}/reveal', [VirtualCardController::class, 'reveal'])->whereNumber('card');
            Route::post('cards/{card}/freeze', [VirtualCardController::class, 'freeze'])->whereNumber('card');
            Route::post('cards/{card}/unfreeze', [VirtualCardController::class, 'unfreeze'])->whereNumber('card');
            Route::post('cards/{card}/terminate', [VirtualCardController::class, 'terminate'])->whereNumber('card');
        });

        // Money movement: Tier 1 KYC + sanctions screening cleared, wallet not frozen,
        // ledger check, idempotency, per-user limit.
        Route::middleware([EnsureScreeningCleared::class, EnsureWalletNotFrozen::class, EnsureDeviceTrusted::class, 'balance.integrity', 'idempotent', 'throttle:transactions'])->group(function () {
            Route::post('transfer/send', [TransferController::class, 'send']);
            Route::post('transfer/send-to-user', [TransferController::class, 'sendToUser']);
            Route::post('savings', [SavingsController::class, 'store']);
            Route::post('savings/{plan}/withdraw', [SavingsController::class, 'withdraw']);
            Route::post('savings/{plan}/topup', [SavingsController::class, 'topUp']);
            Route::post('bills/pay', [BillsController::class, 'pay']);
            Route::post('fx/convert', [CurrencyConversionController::class, 'convert']);
            Route::post('cards', [VirtualCardController::class, 'create']);
            Route::post('cards/{card}/fund', [VirtualCardController::class, 'fund'])->whereNumber('card');
            Route::post('cards/{card}/withdraw', [VirtualCardController::class, 'withdraw'])->whereNumber('card');
        });
    });
});


// ADMIN
//
// Roles:
//   super_admin  admin accounts and access; everything else
//   finance      (CFO) savings rates, fees, transfer charges, dollar rates, referral amount, bill prices,
//                reconciliation, resolving card operations held for review
//   compliance   (MLCO) sanctions screening, unlock/deactivate, risk overrides,
//                AML alerts, security events, audit log and exports
//   support      customer look-up, suspend, customer complaints
//
// Every admin signs in with password + authenticator app.
// Every role can view customers, suspend for fraud and manage its own password and MFA.
// admin.audit records every change, every view of customer or case data,
// and every export.
Route::prefix('admin')->group(function () {
    // Sign-in: password -> authenticator code (or email code + authenticator setup the first time).
    Route::middleware('throttle:admin-login')->group(function () {
        Route::post('login', [AdminAuthController::class, 'login']);
        Route::post('login/verify', [AdminAuthController::class, 'verifyLogin']);
        Route::post('login/totp-setup', [AdminAuthController::class, 'setupTotp']);

        // Forgot password (not signed in).
        Route::post('password/forgot', [AdminPasswordController::class, 'forgot']);
        Route::post('password/reset', [AdminPasswordController::class, 'reset']);
    });

    Route::middleware(['auth:sanctum', 'is.admin', 'admin.audit', 'throttle:api-user'])->group(function () {
        Route::post('logout', [AdminAuthController::class, 'logout']);
        Route::get('me', [AdminAuthController::class, 'me']);

        // Overview page: sections depend on the admin's role.
        Route::get('overview', [AdminOverviewController::class, 'index']);

        // Own password and MFA (every role).
        Route::post('password/change/request', [AdminPasswordController::class, 'requestChange']);
        Route::post('password/change', [AdminPasswordController::class, 'change']);
        Route::get('mfa/status', [AdminMfaController::class, 'status']);
        Route::post('mfa/backup-codes', [AdminMfaController::class, 'regenerateBackupCodes']);

        // Users: every admin role can view and suspend.
        Route::get('users', [AdminUserController::class, 'index']);
        Route::get('users/{user}', [AdminUserController::class, 'show']);
        Route::get('users/{user}/activity-logs', [AdminUserController::class, 'activityLogs']);
        Route::post('users/{user}/suspend', [AdminUserController::class, 'suspend']);

        // Cards: every admin role can view and freeze for suspected fraud.
        Route::get('cards/summary', [AdminCardsController::class, 'summary']);
        Route::get('cards/operations', [AdminCardsController::class, 'operations']);
        Route::get('cards/operations/{cardOperation}', [AdminCardsController::class, 'operation'])->whereNumber('cardOperation');
        Route::get('cards/list', [AdminCardsController::class, 'cards']);
        Route::post('cards/{virtualCard}/freeze', [AdminCardsController::class, 'freeze'])->whereNumber('virtualCard');

        // Compliance (MLCO) and super admin.
        // Frozen wallets: finance and compliance see them; only compliance lifts a freeze.
        Route::middleware('admin.role:super_admin,finance,compliance')->group(function () {
            Route::get('wallet-freezes', [AdminWalletFreezesController::class, 'index']);
            Route::get('users/{user}/wallet-freeze', [AdminWalletFreezesController::class, 'show'])->whereNumber('user');
        });

        Route::middleware('admin.role:super_admin,compliance')->group(function () {
            Route::post('users/{user}/unfreeze-wallet', [AdminWalletFreezesController::class, 'unfreeze'])->whereNumber('user');
            Route::get('screening/summary', [AdminScreeningController::class, 'summary']);
            Route::get('screening/queue', [AdminScreeningController::class, 'index']);
            Route::get('screening/export', [AdminScreeningController::class, 'export']);
            Route::get('screening/users/{user}', [AdminScreeningController::class, 'show']);
            Route::post('screening/users/{user}', [AdminScreeningController::class, 'decide']);

            Route::post('users/{user}/unlock', [AdminUserController::class, 'unlock']);
            Route::post('users/{user}/deactivate', [AdminUserController::class, 'deactivate']);
            Route::post('users/{user}/risk-override', [AdminAmlController::class, 'riskOverride']);

            Route::get('aml/summary', [AdminAmlController::class, 'summary']);
            Route::get('aml/alerts', [AdminAmlController::class, 'index']);
            Route::get('aml/alerts/export', [AdminAmlController::class, 'export']);
            Route::get('aml/alerts/{amlAlert}', [AdminAmlController::class, 'show'])->whereNumber('amlAlert');
            Route::post('aml/alerts/{amlAlert}/review', [AdminAmlController::class, 'review'])->whereNumber('amlAlert');
            Route::post('aml/alerts/{amlAlert}/dismiss', [AdminAmlController::class, 'dismiss'])->whereNumber('amlAlert');
            Route::post('aml/alerts/{amlAlert}/escalate', [AdminAmlController::class, 'escalate'])->whereNumber('amlAlert');

            Route::get('security-events', [AdminSecurityEventsController::class, 'index']);
            Route::post('security-events/{securityEvent}/reviewed', [AdminSecurityEventsController::class, 'markReviewed']);

            Route::post('cards/{virtualCard}/unfreeze', [AdminCardsController::class, 'unfreeze'])->whereNumber('virtualCard');

            // Tier 3 proof-of-address reviews.
            Route::get('kyc-reviews', [AdminKycReviewsController::class, 'index']);
            Route::get('kyc-reviews/summary', [AdminKycReviewsController::class, 'summary']);
            Route::get('kyc-reviews/{submission}', [AdminKycReviewsController::class, 'show'])->whereNumber('submission');
            Route::get('kyc-reviews/{submission}/document', [AdminKycReviewsController::class, 'document'])->whereNumber('submission');
            Route::post('kyc-reviews/{submission}/approve', [AdminKycReviewsController::class, 'approve'])->whereNumber('submission');
            Route::post('kyc-reviews/{submission}/reject', [AdminKycReviewsController::class, 'reject'])->whereNumber('submission');

            Route::get('audit-logs', [AdminAuditLogController::class, 'index']);
            Route::get('audit-logs/export', [AdminAuditLogController::class, 'export']);
        });

        // Savings overview (read-only): finance, support and super admin.
        Route::middleware('admin.role:super_admin,finance,support')->group(function () {
            Route::get('savings/summary', [AdminSavingsController::class, 'summary']);
            Route::get('savings/plans', [AdminSavingsController::class, 'plans']);
            Route::get('savings/movements', [AdminSavingsController::class, 'movements']);
        });

        // Finance (CFO) and super admin: money settings.
        Route::middleware('admin.role:super_admin,finance')->group(function () {
            Route::post('cards/operations/{cardOperation}/resolve', [AdminCardsController::class, 'resolve'])->whereNumber('cardOperation');

            Route::get('reconciliation/runs', [AdminReconciliationController::class, 'index']);
            Route::post('reconciliation/runs', [AdminReconciliationController::class, 'start']);
            Route::get('reconciliation/runs/{run}', [AdminReconciliationController::class, 'show'])->whereNumber('run');
            Route::post('reconciliation/items/{item}/resolve', [AdminReconciliationController::class, 'resolve'])->whereNumber('item');
            Route::post('reconciliation/pool-checks', [AdminReconciliationController::class, 'poolCheck']);

            Route::get('settings', [AdminSettingsController::class, 'index']);
            Route::get('system/vfd', [AdminSystemController::class, 'vfd']);
            Route::get('system/cards', [AdminSystemController::class, 'cards']);
            Route::put('settings/{group}/{key}', [AdminSettingsController::class, 'update'])
                ->whereIn('group', SettingRules::GROUPS);
            Route::post('settings/fx/confirm-rates', [AdminSettingsController::class, 'confirmRates']);

            Route::get('profit', [AdminProfitController::class, 'index']);
            Route::get('profit/export', [AdminProfitController::class, 'export']);

            Route::get('bill-payments', [AdminBillPaymentsController::class, 'index']);
            Route::get('bill-payments/summary', [AdminBillPaymentsController::class, 'summary']);
            Route::get('bill-payments/{bill}', [AdminBillPaymentsController::class, 'show'])->whereNumber('bill');
            Route::post('bill-payments/{bill}/resolve', [AdminBillPaymentsController::class, 'resolve'])->whereNumber('bill');

            Route::get('bill-providers', [AdminBillProvidersController::class, 'index']);
            Route::get('bill-providers/data-plans', [AdminBillProvidersController::class, 'dataPlans']);
            Route::post('bill-providers', [AdminBillProvidersController::class, 'store']);
            Route::put('bill-providers/{provider}', [AdminBillProvidersController::class, 'update']);
            Route::delete('bill-providers/{provider}', [AdminBillProvidersController::class, 'destroy']);
            Route::post('bill-providers/{provider}/plans', [AdminBillProvidersController::class, 'storePlan']);
            Route::put('bill-plans/{plan}', [AdminBillProvidersController::class, 'updatePlan']);
            Route::delete('bill-plans/{plan}', [AdminBillProvidersController::class, 'destroyPlan']);
        });

        // Support contacts shown in the app: super admin changes them.
        Route::get('support-settings', [AdminSupportSettingsController::class, 'show'])->middleware('admin.role:super_admin,finance,support');
        Route::put('support-settings', [AdminSupportSettingsController::class, 'update'])->middleware('admin.role:super_admin');

        // Home screen banners: super admin.
        Route::middleware('admin.role:super_admin')->group(function () {
            Route::get('promo-banners', [AdminPromoBannersController::class, 'index']);
            Route::post('promo-banners', [AdminPromoBannersController::class, 'store']);
            Route::put('promo-banners/{banner}', [AdminPromoBannersController::class, 'update'])->whereNumber('banner');
            Route::delete('promo-banners/{banner}', [AdminPromoBannersController::class, 'destroy'])->whereNumber('banner');
        });

        // Customer complaints: support answers; compliance can read.
        Route::middleware('admin.role:super_admin,support,compliance')->group(function () {
            Route::get('support-tickets', [AdminSupportTicketsController::class, 'index']);
            Route::get('support-tickets/summary', [AdminSupportTicketsController::class, 'summary']);
            Route::get('support-tickets/{ticket}', [AdminSupportTicketsController::class, 'show'])->whereNumber('ticket');
        });
        Route::middleware('admin.role:super_admin,support')->group(function () {
            Route::post('support-tickets/{ticket}/reply', [AdminSupportTicketsController::class, 'reply'])->whereNumber('ticket');
            Route::post('support-tickets/{ticket}/status', [AdminSupportTicketsController::class, 'status'])->whereNumber('ticket');
            Route::post('support-tickets/{ticket}/assign', [AdminSupportTicketsController::class, 'assign'])->whereNumber('ticket');
        });

        // Super admin only: who has access.
        Route::middleware('is.super_admin')->group(function () {
            // VFD on/off for the whole of SecureVest.
            Route::put('system/vfd', [AdminSystemController::class, 'updateVfd']);

            // Dollar cards on/off.
            Route::put('system/cards', [AdminSystemController::class, 'updateCards']);

            // Testers: emails allowed to try the app while VFD is off.
            Route::get('testers', [AdminTestersController::class, 'index']);
            Route::post('testers', [AdminTestersController::class, 'store']);
            Route::post('testers/users/{user}/add-money', [AdminTestersController::class, 'addMoney'])->whereNumber('user');
            Route::post('testers/end', [AdminTestersController::class, 'end']);
            Route::delete('testers/{tester}', [AdminTestersController::class, 'destroy'])->whereNumber('tester');

            Route::get('admins', [AdminManagementController::class, 'index']);
            Route::post('admins', [AdminManagementController::class, 'store']);
            Route::post('admins/{admin}/deactivate', [AdminManagementController::class, 'deactivate']);
            Route::post('admins/{admin}/force-password-reset', [AdminPasswordController::class, 'forceReset']);
            Route::post('admins/{admin}/reset-mfa', [AdminMfaController::class, 'reset']);
        });
    });
});


// Dev environment only
if (app()->environment(['local', 'development'])) {
    Route::post('dev/credit-user', [DevToolsController::class, 'creditUser']);
    Route::post('admin/bootstrap', [AdminAuthController::class, 'bootstrap']);
}

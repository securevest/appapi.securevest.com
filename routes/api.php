<?php

use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\Admin\AdminAuthController;
use App\Http\Controllers\Admin\AdminBillProvidersController;
use App\Http\Controllers\Admin\AdminCardRequestsController;
use App\Http\Controllers\Admin\AdminCardSettingsController;
use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\AdminReferralSettingsController;
use App\Http\Controllers\Admin\AdminSavingsSettingsController;
use App\Http\Controllers\Admin\AdminSecurityEventsController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\OtpController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\PinController;
use App\Http\Controllers\BillsController;
use App\Http\Controllers\CardsController;
use App\Http\Controllers\DevToolsController;
use App\Http\Controllers\KycController;
use App\Http\Controllers\ReferralController;
use App\Http\Controllers\SavingsController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransferController;
use Illuminate\Support\Facades\Route;


// Every route in this file — authenticated or not — must come from the
// real mobile app.
Route::middleware('app.origin')->group(function () {

    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('login/verify', [AuthController::class, 'verifyLoginOtp'])->middleware('throttle:login');
        Route::post('login/resend-otp', [AuthController::class, 'resendLoginOtp'])->middleware('throttle:otp-send');

        Route::post('otp/send', [OtpController::class, 'send'])->middleware('throttle:otp-send');
        Route::post('otp/verify', [OtpController::class, 'verify'])->middleware('throttle:login');
        
        Route::post('password/reset', [PasswordResetController::class, 'reset'])
                ->middleware('throttle:login');

        Route::post('password/verify-otp', [PasswordResetController::class, 'verifyOtp'])->middleware('throttle:login');
        Route::post('password/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:login');

    });

    Route::middleware(['auth:sanctum', 'account.active'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::middleware(['balance.integrity'])->group(function () {
            Route::get('me', [AuthController::class, 'me']);
        });

        Route::post('pin/create', [PinController::class, 'create']);
        Route::post('pin/verify', [PinController::class, 'verify'])->middleware('throttle:login');

        Route::post('kyc/verify-nin', [KycController::class, 'verifyNin']);
        Route::post('kyc/confirm-nin-otp', [KycController::class, 'confirmNinOtp']);
        Route::post('kyc/verify-bvn', [KycController::class, 'verifyBvn']);
        Route::post('kyc/verify-address', [KycController::class, 'verifyAddress']);
        Route::get('wallet/accounts', [KycController::class, 'accounts']);

        Route::get('transfer/banks', [TransferController::class, 'banks']);
        Route::post('transfer/resolve-account', [TransferController::class, 'resolveAccount']);
        Route::get('transfer/recent-beneficiaries', [TransferController::class, 'recentBeneficiaries']);
        Route::get('transfer/limits', [TransferController::class, 'limits']);
        Route::post('transfer/resolve-user', [TransferController::class, 'resolveUser']);

        Route::get('transactions/recent', [TransactionController::class, 'recent']);
        Route::get('transactions', [TransactionController::class, 'index']);
        Route::get('transactions/categories', [TransactionController::class, 'categories']);
        Route::get('transfer/recent-user-recipients', [TransferController::class, 'recentUserRecipients']);

        Route::get('transfer/favorites', [TransferController::class, 'favorites']);
        Route::post('transfer/favorites/bank', [TransferController::class, 'addBankFavorite']);
        Route::post('transfer/favorites/user', [TransferController::class, 'addUserFavorite']);
        Route::delete('transfer/favorites/{favoriteId}', [TransferController::class, 'removeFavorite']);

        Route::post('account/password/request-otp', [AccountSecurityController::class, 'requestPasswordChangeOtp'])
            ->middleware('throttle:otp-send');

        Route::post('account/password/change', [AccountSecurityController::class, 'changePassword'])
            ->middleware('throttle:login');

        Route::post('account/pin/request-otp', [AccountSecurityController::class, 'requestPinChangeOtp'])
            ->middleware('throttle:otp-send');

        Route::post('account/pin/change', [AccountSecurityController::class, 'changePin'])
            ->middleware('throttle:login');

        Route::get('bills/catalog', [BillsController::class, 'catalog']);

        Route::get('savings', [SavingsController::class, 'index']);

        Route::post('bills/validate-meter', [BillsController::class, 'validateMeter']);
        Route::post('bills/validate-iuc', [BillsController::class, 'validateIuc']);

        Route::get('bills/beneficiaries', [BillsController::class, 'beneficiaries']);

        Route::get('cards', [CardsController::class, 'index']);

        Route::get('cards/settings', [CardsController::class, 'settings']);

        Route::get('cards/{cardRequest}/transaction', [CardsController::class, 'transaction']);

        Route::get('referrals', [ReferralController::class, 'show']);

        Route::middleware(['balance.integrity', 'idempotent'])->group(function () {
            Route::post('transfer/send', [TransferController::class, 'send'])->middleware('throttle:login');
            Route::post('transfer/send-to-user', [TransferController::class, 'sendToUser'])->middleware('throttle:login');
            Route::post('savings', [SavingsController::class, 'store']);
            Route::post('savings/{plan}/withdraw', [SavingsController::class, 'withdraw']);
            Route::post('savings/{plan}/topup', [SavingsController::class, 'topUp']);
            Route::post('bills/pay', [BillsController::class, 'pay']);
            Route::post('cards/request', [CardsController::class, 'store']);
            Route::post('cards/{cardRequest}/topup', [CardsController::class, 'topUp']);
        });

    });

});


// ADMIN
Route::prefix('admin')->group(function () {
    Route::post('login', [AdminAuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware(['auth:sanctum', 'is.admin'])->group(function () {
        Route::post('logout', [AdminAuthController::class, 'logout']);
        Route::get('me', [AdminAuthController::class, 'me']);

        Route::get('users', [AdminUserController::class, 'index']);
        Route::get('users/{user}', [AdminUserController::class, 'show']);
        Route::get('users/{user}/activity-logs', [AdminUserController::class, 'activityLogs']);
        Route::post('users/{user}/suspend', [AdminUserController::class, 'suspend']);
        Route::post('users/{user}/unlock', [AdminUserController::class, 'unlock']);
        Route::post('users/{user}/deactivate', [AdminUserController::class, 'deactivate']);

        Route::get('card-requests', [AdminCardRequestsController::class, 'index']);
        Route::get('card-requests/{cardRequest}', [AdminCardRequestsController::class, 'show']);
        Route::post('card-requests/{cardRequest}/fulfill', [AdminCardRequestsController::class, 'fulfill']);
        Route::post('card-requests/{cardRequest}/reject', [AdminCardRequestsController::class, 'reject']);

        Route::get('security-events', [AdminSecurityEventsController::class, 'index']);
        Route::post('security-events/{securityEvent}/reviewed', [AdminSecurityEventsController::class, 'markReviewed']);

        Route::middleware('is.super_admin')->group(function () {
            Route::get('admins', [AdminManagementController::class, 'index']);
            Route::post('admins', [AdminManagementController::class, 'store']);
            Route::post('admins/{admin}/deactivate', [AdminManagementController::class, 'deactivate']);
            
            Route::get('savings-settings', [AdminSavingsSettingsController::class, 'index']);
            Route::put('savings-settings/{key}', [AdminSavingsSettingsController::class, 'update']);

            Route::get('bill-providers', [AdminBillProvidersController::class, 'index']);
            Route::post('bill-providers', [AdminBillProvidersController::class, 'store']);
            Route::put('bill-providers/{provider}', [AdminBillProvidersController::class, 'update']);
            Route::delete('bill-providers/{provider}', [AdminBillProvidersController::class, 'destroy']);
            Route::post('bill-providers/{provider}/plans', [AdminBillProvidersController::class, 'storePlan']);
            Route::put('bill-plans/{plan}', [AdminBillProvidersController::class, 'updatePlan']);
            Route::delete('bill-plans/{plan}', [AdminBillProvidersController::class, 'destroyPlan']);
            Route::get('card-settings', [AdminCardSettingsController::class, 'index']);
            Route::put('card-settings/{key}', [AdminCardSettingsController::class, 'update']);

            Route::get('referral-settings', [AdminReferralSettingsController::class, 'index']);
            Route::put('referral-settings/{key}', [AdminReferralSettingsController::class, 'update']);
        });

    });
});


// Dev environment only
if (app()->environment(['local', 'development'])) {
    Route::post('dev/credit-user', [DevToolsController::class, 'creditUser']);
    Route::post('admin/bootstrap', [AdminAuthController::class, 'bootstrap']);
}
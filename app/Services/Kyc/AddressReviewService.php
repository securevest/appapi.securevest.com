<?php

namespace App\Services\Kyc;

use App\Models\Admin;
use App\Models\KycAddressSubmission;
use App\Models\KycVerification;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Models\UserNotification;
use App\Services\CustomerRiskScoringService;
use App\Services\Vfd\VfdClient;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Tier 3: the customer sends their address and a proof document; a
 * compliance officer approves or rejects it in the dashboard.
 *
 *   submit()   customer (Tier 2) -> pending review, file on the private disk
 *   approve()  compliance -> VFD client/update (NIN + address) -> Tier 3
 *   reject()   compliance -> reason shown to the customer, who can send again
 *
 * VFD is upgraded before SecureVest's tier is raised, so SecureVest never
 * allows more than VFD does. If VFD fails, the submission stays pending.
 */
class AddressReviewService
{
    public function __construct(
        private VfdClient $vfd,
        private CustomerRiskScoringService $risk,
    ) {}

    // ─────────────────────────────────────────────────────────────────────
    // Customer
    // ─────────────────────────────────────────────────────────────────────
    public function submit(User $user, array $data, UploadedFile $document, Request $request): KycAddressSubmission
    {
        if (!$user->nin_verified_at) {
            throw ValidationException::withMessages(['address_line' => ['Please verify your NIN first.']]);
        }

        if ($user->address_verified_at) {
            throw ValidationException::withMessages(['address_line' => ['Your address is already verified.']]);
        }

        $lock = Cache::lock('kyc:' . $user->id, 60);

        if (!$lock->get()) {
            abort(429, 'Your verification is already being processed. Please wait.');
        }

        try {
            if ($this->pendingFor($user)) {
                throw ValidationException::withMessages([
                    'document' => ['Your address is already being reviewed. We will let you know once it is done.'],
                ]);
            }

            $disk = (string) config('kyc.documents_disk');
            $extension = match ($document->getMimeType()) {
                'application/pdf' => 'pdf',
                'image/png' => 'png',
                default => 'jpg',
            };

            // Random file name: nothing about the customer in the path but their id.
            $path = $document->storeAs(
                "kyc-address/{$user->id}",
                Str::uuid()->toString() . '.' . $extension,
                ['disk' => $disk, 'visibility' => 'private'],
            );

            if (!$path) {
                Log::error('KYC address: document could not be stored', ['user_id' => $user->id, 'disk' => $disk]);

                throw ValidationException::withMessages(['document' => ['We could not save your document. Please try again.']]);
            }

            $submission = KycAddressSubmission::create([
                'user_id' => $user->id,
                'address_line' => $data['address_line'],
                'city' => $data['city'],
                'state' => $data['state'],
                'document_type' => $data['document_type'],
                'document_date' => $data['document_date'],
                'document_disk' => $disk,
                'document_path' => $path,
                'document_mime' => (string) $document->getMimeType(),
                'document_size' => (int) $document->getSize(),
                'status' => KycAddressSubmission::PENDING,
                'ip_address' => $request->ip(),
            ]);
        } finally {
            $lock->release();
        }

        $this->record($user, 'address_submitted', 'passed', null, 'Sent for compliance review', [
            'submission_id' => $submission->id,
            'document_type' => $submission->document_type,
        ], $request->ip());

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_address_submitted',
            description: 'Address and proof of address sent for review',
            request: $request,
            metadata: ['submission_id' => $submission->id],
        );

        return $submission;
    }

    public function pendingFor(User $user): ?KycAddressSubmission
    {
        return KycAddressSubmission::where('user_id', $user->id)
            ->where('status', KycAddressSubmission::PENDING)
            ->latest('id')
            ->first();
    }

    public function latestFor(User $user): ?KycAddressSubmission
    {
        return KycAddressSubmission::where('user_id', $user->id)->latest('id')->first();
    }

    // ─────────────────────────────────────────────────────────────────────
    // Compliance
    // ─────────────────────────────────────────────────────────────────────
    public function approve(KycAddressSubmission $submission, Admin $admin, ?string $notes, Request $request): KycAddressSubmission
    {
        $lock = Cache::lock('kyc-review:' . $submission->id, 120);

        if (!$lock->get()) {
            abort(429, 'This review is already being processed.');
        }

        try {
            $submission->refresh();
            $user = $submission->user;

            if (!$submission->isPending()) {
                throw ValidationException::withMessages(['submission' => ['This submission has already been reviewed.']]);
            }

            if (!$user->nin_verified_at || !$user->nin || !$user->vfd_account_number) {
                throw ValidationException::withMessages(['submission' => ['This customer has not completed Tier 2, so they cannot be moved to Tier 3.']]);
            }

            if (!config('vfd.enabled') || !$this->vfd->configured()) {
                throw new HttpException(503, 'VFD is switched off, so the account cannot be upgraded. Approve this once VFD is live.');
            }

            // ── Raise the VFD account to Tier 3 first ─────────────────────
            $upgrade = $this->vfd->updateClient($user->vfd_account_number, [
                'nin' => $user->nin,
                'address' => $submission->fullAddress(),
            ]);

            if (!$upgrade['success']) {
                $submission->forceFill(['vfd_upgrade_error' => mb_substr((string) ($upgrade['message'] ?? 'Upgrade failed'), 0, 255)])->save();

                $this->record($user, 'account_upgrade', empty($upgrade['code']) ? 'error' : 'failed', $upgrade['code'] ?? null, $upgrade['message'] ?? null, [
                    'tier' => 3,
                    'submission_id' => $submission->id,
                ], $request->ip());

                Log::error('KYC address: approved by compliance but VFD upgrade failed', [
                    'user_id' => $user->id,
                    'submission_id' => $submission->id,
                    'code' => $upgrade['code'] ?? null,
                    'message' => $upgrade['message'] ?? null,
                ]);

                throw new HttpException(502, 'VFD did not upgrade the account: ' . ($upgrade['message'] ?? 'no reason given') . '. The submission is still pending; try again.');
            }

            DB::transaction(function () use ($submission, $user, $admin, $notes) {
                $submission->forceFill([
                    'status' => KycAddressSubmission::APPROVED,
                    'reviewed_by' => $admin->id,
                    'reviewed_at' => now(),
                    'review_notes' => $notes,
                    'vfd_upgrade_error' => null,
                    'vfd_upgraded_at' => now(),
                ])->save();

                $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $locked->forceFill([
                    'address_line' => $submission->address_line,
                    'city' => $submission->city,
                    'state' => $submission->state,
                    'address_verified_at' => now(),
                    'tier' => max((int) $locked->tier, 3),
                ])->save();
            });
        } finally {
            $lock->release();
        }

        $this->record($user, 'account_upgrade', 'passed', '00', null, ['tier' => 3, 'submission_id' => $submission->id], $request->ip());
        $this->record($user, 'address_review', 'passed', null, 'Approved by compliance', [
            'submission_id' => $submission->id,
            'admin_id' => $admin->id,
        ], $request->ip());

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_tier3_completed',
            description: 'Tier 3 completed: address approved by compliance; VFD account upgraded',
            request: $request,
            metadata: ['submission_id' => $submission->id, 'admin_id' => $admin->id],
        );

        try {
            $this->risk->assess($user->fresh());
        } catch (\Throwable $e) {
            report($e);
        }

        CustomerNotifier::send($user->id, UserNotification::KYC, "You're on Tier 3",
            'Your address is verified. You now have our highest limits.');

        return $submission->fresh(['user', 'reviewer']);
    }

    public function reject(KycAddressSubmission $submission, Admin $admin, string $reason, ?string $notes, Request $request): KycAddressSubmission
    {
        $updated = KycAddressSubmission::whereKey($submission->id)
            ->where('status', KycAddressSubmission::PENDING)
            ->update([
                'status' => KycAddressSubmission::REJECTED,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
                'review_notes' => $notes,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            throw ValidationException::withMessages(['submission' => ['This submission has already been reviewed.']]);
        }

        $user = $submission->user;

        $this->record($user, 'address_review', 'failed', null, 'Rejected: ' . $reason, [
            'submission_id' => $submission->id,
            'admin_id' => $admin->id,
        ], $request->ip());

        CustomerNotifier::send($user->id, UserNotification::KYC, 'Proof of address not accepted',
            $reason . ' You can send a new document from Account limits.');

        ActivityLogger::log(
            userId: $user->id,
            action: 'kyc_address_rejected',
            description: 'Proof of address rejected by compliance',
            request: $request,
            metadata: ['submission_id' => $submission->id, 'admin_id' => $admin->id],
        );

        return $submission->fresh(['user', 'reviewer']);
    }

    /** The document, streamed through the API so only signed-in compliance can see it. */
    public function stream(KycAddressSubmission $submission): StreamedResponse
    {
        $disk = Storage::disk($submission->document_disk);

        if (!$disk->exists($submission->document_path)) {
            abort(404, 'The document file could not be found.');
        }

        $extension = pathinfo($submission->document_path, PATHINFO_EXTENSION) ?: 'bin';

        return $disk->response($submission->document_path, "proof-of-address-{$submission->id}.{$extension}", [
            'Content-Type' => $submission->document_mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function record(User $user, string $step, string $outcome, ?string $code, ?string $message, array $meta, ?string $ip): void
    {
        try {
            KycVerification::create([
                'user_id' => $user->id,
                'step' => $step,
                'outcome' => $outcome,
                'provider' => in_array($step, ['account_upgrade'], true) ? 'vfd' : 'securevest',
                'provider_code' => $code,
                'score' => null,
                'message' => $message ? mb_substr($message, 0, 255) : null,
                'meta' => $meta ?: null,
                'ip_address' => $ip,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

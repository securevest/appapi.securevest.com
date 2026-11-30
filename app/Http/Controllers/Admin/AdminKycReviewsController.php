<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KycAddressSubmission;
use App\Models\KycVerification;
use App\Services\Kyc\AddressReviewService;
use Illuminate\Http\Request;

/**
 * Tier 3 review queue: proof of address sent by customers.
 * Compliance (MLCO) and super admin only; every read is audited.
 *
 *   GET  admin/kyc-reviews?status=pending|approved|rejected&search=
 *   GET  admin/kyc-reviews/summary
 *   GET  admin/kyc-reviews/{submission}
 *   GET  admin/kyc-reviews/{submission}/document         the file, streamed
 *   POST admin/kyc-reviews/{submission}/approve {notes?}
 *   POST admin/kyc-reviews/{submission}/reject  {reason, notes?}
 */
class AdminKycReviewsController extends Controller
{
    private const USER_FIELDS = 'user:id,username,first_name,last_name,email,phone_number,tier';

    public function __construct(private AddressReviewService $reviews) {}

    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $status = $data['status'] ?? KycAddressSubmission::PENDING;
        $search = trim((string) ($data['search'] ?? ''));

        $submissions = KycAddressSubmission::with([self::USER_FIELDS, 'reviewer:id,name,email'])
            ->where('status', $status)
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
                $q->whereHas('user', fn ($u) => $u
                    ->where('username', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('phone_number', 'like', $like));
            })
            // Oldest first while waiting; newest first once decided.
            ->orderBy('id', $status === KycAddressSubmission::PENDING ? 'asc' : 'desc')
            ->paginate(25);

        return response()->json(['submissions' => $submissions]);
    }

    public function summary()
    {
        $oldest = KycAddressSubmission::where('status', KycAddressSubmission::PENDING)->min('created_at');

        return response()->json([
            'pending' => KycAddressSubmission::where('status', KycAddressSubmission::PENDING)->count(),
            'oldest_pending_at' => $oldest ? \Illuminate\Support\Carbon::parse($oldest)->toIso8601String() : null,
            'approved_today' => KycAddressSubmission::where('status', KycAddressSubmission::APPROVED)->where('reviewed_at', '>=', now()->startOfDay())->count(),
            'rejected_today' => KycAddressSubmission::where('status', KycAddressSubmission::REJECTED)->where('reviewed_at', '>=', now()->startOfDay())->count(),
            'vfd_ready' => (bool) config('vfd.enabled') && app(\App\Services\Vfd\VfdClient::class)->configured(),
        ]);
    }

    public function show(KycAddressSubmission $submission)
    {
        $submission->load('reviewer:id,name,email');
        $user = $submission->user;

        return response()->json([
            'submission' => $submission,
            'customer' => [
                'id' => $user->id,
                'username' => $user->username,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
                'phone_number' => $user->phone_number,
                'date_of_birth' => $user->date_of_birth,
                'tier' => (int) $user->tier,
                'bvn_verified_at' => $user->bvn_verified_at,
                'nin_verified_at' => $user->nin_verified_at,
                'address_verified_at' => $user->address_verified_at,
                'vfd_account_name' => $user->vfd_account_name,
                'created_at' => $user->created_at,
            ],
            'previous' => KycAddressSubmission::with('reviewer:id,name,email')
                ->where('user_id', $user->id)
                ->where('id', '!=', $submission->id)
                ->orderByDesc('id')
                ->limit(10)
                ->get(),
            'checks' => KycVerification::where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(30)
                ->get(['id', 'step', 'outcome', 'provider', 'provider_code', 'score', 'message', 'created_at']),
        ]);
    }

    public function document(KycAddressSubmission $submission)
    {
        return $this->reviews->stream($submission);
    }

    public function approve(Request $request, KycAddressSubmission $submission)
    {
        $data = $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);

        $submission = $this->reviews->approve($submission, $request->user(), $data['notes'] ?? null, $request);

        return response()->json([
            'message' => 'Approved. The customer is now on Tier 3.',
            'submission' => $submission,
        ]);
    }

    public function reject(Request $request, KycAddressSubmission $submission)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $submission = $this->reviews->reject($submission, $request->user(), $data['reason'], $data['notes'] ?? null, $request);

        return response()->json([
            'message' => 'Rejected. The customer will see your reason and can send a new document.',
            'submission' => $submission,
        ]);
    }
}

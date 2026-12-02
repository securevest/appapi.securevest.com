<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AdminSecurityMail;
use App\Models\SanctionsScreening;
use App\Models\User;
use App\Services\AdminAuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sanctions screening by the MLCO, before a customer can move money.
 *
 *   GET  admin/screening/summary             counts for the dashboard
 *   GET  admin/screening/queue               ?status=pending|cleared|rejected&search=&per_page=
 *   GET  admin/screening/users/{user}        customer details + screening history
 *   POST admin/screening/users/{user}        record a decision
 *   GET  admin/screening/export              ?from=Y-m-d&to=Y-m-d  CSV of all decisions
 */
class AdminScreeningController extends Controller
{
    private const CUSTOMER_FIELDS = [
        'id', 'username', 'email', 'first_name', 'last_name', 'gender', 'date_of_birth',
        'tier', 'bvn_verified_at', 'screening_status', 'screened_at', 'created_at',
    ];

    public function summary()
    {
        return response()->json([
            'lists' => config('screening.lists'),
            'pending' => $this->screenable()->where('screening_status', 'pending')->count(),
            'oldest_waiting_since' => $this->screenable()->where('screening_status', 'pending')->min('bvn_verified_at'),
            'decided_today' => SanctionsScreening::where('created_at', '>=', today())->count(),
            'cleared' => User::where('screening_status', 'cleared')->count(),
            'rejected' => User::where('screening_status', 'rejected')->count(),
            'matches_last_30_days' => SanctionsScreening::where('outcome', '!=', 'clear')
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
        ]);
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'cleared', 'rejected'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $status = $data['status'] ?? 'pending';

        $query = $this->screenable()
            ->where('screening_status', $status)
            ->select(self::CUSTOMER_FIELDS);

        if (!empty($data['search'])) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $data['search']) . '%';

            $query->where(function (Builder $q) use ($term) {
                $q->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('username', 'like', $term)
                    ->orWhere('email', 'like', $term);
            });
        }

        // Pending: longest-waiting first. Decided: most recent first.
        $status === 'pending'
            ? $query->orderBy('bvn_verified_at')->orderBy('id')
            : $query->orderByDesc('screened_at')->orderByDesc('id');

        return response()->json($query->paginate($data['per_page'] ?? 25));
    }

    public function show(Request $request, User $user)
    {
        AdminAuditLogger::log(
            request: $request,
            action: 'screening_case_viewed',
            admin: $request->user(),
            target: $user,
        );

        return response()->json([
            'customer' => $user->only(self::CUSTOMER_FIELDS),
            'lists' => config('screening.lists'),
            'history' => SanctionsScreening::where('user_id', $user->id)->orderByDesc('id')->get(),
        ]);
    }

    public function decide(Request $request, User $user)
    {
        $lists = array_keys(config('screening.lists'));

        $data = $request->validate([
            'outcome' => ['required', Rule::in(SanctionsScreening::OUTCOMES)],
            'decision' => ['required', Rule::in(SanctionsScreening::DECISIONS)],
            'lists_checked' => ['required', 'array'],
            'lists_checked.*' => ['string', Rule::in($lists)],
            'notes' => ['nullable', 'string', 'max:5000'],
            'evidence_reference' => ['nullable', 'string', 'max:255'],
        ]);

        if (!$user->bvn_verified_at) {
            throw ValidationException::withMessages([
                'customer' => ['This customer has not completed identity verification, so there are no verified details to screen.'],
            ]);
        }

        $missing = array_diff($lists, $data['lists_checked']);

        if ($missing) {
            $names = array_map(fn ($key) => config("screening.lists.$key"), $missing);

            throw ValidationException::withMessages([
                'lists_checked' => ['Confirm every list was checked. Not ticked: ' . implode(', ', $names) . '.'],
            ]);
        }

        if ($data['outcome'] === 'confirmed_match' && $data['decision'] === 'approved') {
            throw ValidationException::withMessages([
                'decision' => ['A confirmed sanctions match cannot be approved.'],
            ]);
        }

        $notes = trim((string) ($data['notes'] ?? ''));
        $needsNotes = $data['outcome'] !== 'clear'
            || $data['decision'] === 'rejected'
            || $user->screening_status === 'rejected';

        if ($needsNotes && $notes === '') {
            throw ValidationException::withMessages([
                'notes' => ['Add a note explaining this decision.'],
            ]);
        }

        $admin = $request->user();

        $record = DB::transaction(function () use ($user, $data, $notes, $admin, $request) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            $record = SanctionsScreening::create([
                'user_id' => $locked->id,
                'admin_id' => $admin->id,
                'admin_name' => $admin->name,
                'admin_email' => $admin->email,
                'outcome' => $data['outcome'],
                'decision' => $data['decision'],
                'previous_status' => $locked->screening_status ?? 'pending',
                'lists_checked' => array_values(array_unique($data['lists_checked'])),
                'customer_snapshot' => [
                    'first_name' => $locked->first_name,
                    'last_name' => $locked->last_name,
                    'date_of_birth' => (string) $locked->date_of_birth,
                    'gender' => $locked->gender,
                ],
                'notes' => $notes !== '' ? $notes : null,
                'evidence_reference' => $data['evidence_reference'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $locked->forceFill([
                'screening_status' => $data['decision'] === 'approved' ? 'cleared' : 'rejected',
                'screened_at' => now(),
                'screened_by_admin_id' => $admin->id,
            ])->save();

            return $record;
        });

        if ($data['outcome'] !== 'clear') {
            $this->alert($record, $user);
        }

        return response()->json([
            'message' => $data['decision'] === 'approved'
                ? 'Customer cleared. They can now save and move money.'
                : 'Customer rejected. They cannot save or move money.',
            'screening' => $record,
            'customer' => $user->fresh()->only(self::CUSTOMER_FIELDS),
        ]);
    }

    public function export(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $query = SanctionsScreening::query()->with('user:id,username')->orderBy('id');

        if (!empty($data['from'])) {
            $query->where('created_at', '>=', $data['from'] . ' 00:00:00');
        }
        if (!empty($data['to'])) {
            $query->where('created_at', '<=', $data['to'] . ' 23:59:59');
        }

        $listNames = config('screening.lists');
        $filename = 'securevest-sanctions-screening-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query, $listNames) {
            $out = fopen('php://output', 'w');

            fputcsv($out, [
                'Screening ID', 'Date (UTC)', 'Customer ID', 'Username', 'First name', 'Last name', 'Date of birth',
                'Outcome', 'Decision', 'Previous status', 'Lists checked', 'Notes', 'Evidence reference',
                'Screened by', 'Screened by email',
            ]);

            $query->chunk(500, function ($rows) use ($out, $listNames) {
                foreach ($rows as $r) {
                    $snapshot = $r->customer_snapshot ?? [];

                    fputcsv($out, array_map([$this, 'csvSafe'], [
                        $r->id,
                        $r->created_at?->toDateTimeString(),
                        $r->user_id,
                        $r->user?->username,
                        $snapshot['first_name'] ?? '',
                        $snapshot['last_name'] ?? '',
                        $snapshot['date_of_birth'] ?? '',
                        $r->outcome,
                        $r->decision,
                        $r->previous_status,
                        implode('; ', array_map(fn ($k) => $listNames[$k] ?? $k, $r->lists_checked ?? [])),
                        $r->notes,
                        $r->evidence_reference,
                        $r->admin_name,
                        $r->admin_email,
                    ]));
                }
            });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /** Only customers at Tier 3 or above are screened. Tier 1 and 2 are automatic. */
    private function screenable(): Builder
    {
        return User::query()->whereNotNull('bvn_verified_at')->where('tier', '>=', 3);
    }

    /** Stops spreadsheet formula injection in exported values. */
    public function csvSafe(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    private function alert(SanctionsScreening $record, User $user): void
    {
        $to = config('screening.alert_email');

        if (!$to) {
            return;
        }

        $lines = [
            ($record->outcome === 'confirmed_match' ? 'A CONFIRMED sanctions match' : 'A possible sanctions match')
                . " was recorded for customer #{$user->id} by {$record->admin_name}.",
            'Decision: ' . $record->decision . '. Screening record #' . $record->id . '.',
            'Open the screening queue in the admin dashboard for details.',
        ];

        if ($record->outcome === 'confirmed_match') {
            $lines[] = 'Follow the AML/CFT policy for confirmed matches, including freezing funds and reporting to the regulator and to VFD without delay. Do not tell the customer.';
        }

        try {
            Mail::to($to)->send(new AdminSecurityMail('SecureVest sanctions screening alert', $lines));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

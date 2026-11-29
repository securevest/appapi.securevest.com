<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunReconciliation;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Services\ReconciliationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Finance and super admin.
 *
 *   GET  admin/reconciliation/runs
 *   POST admin/reconciliation/runs                   start one now (runs on the queue)
 *   GET  admin/reconciliation/runs/{run}?outcome=&status=
 *   POST admin/reconciliation/items/{item}/resolve   {notes}
 */
class AdminReconciliationController extends Controller
{
    public function __construct(private ReconciliationService $reconciliation) {}

    public function index()
    {
        return response()->json([
            'runs' => ReconciliationRun::with('startedBy:id,name,email')->orderByDesc('id')->paginate(20),
            'vfd_enabled' => (bool) config('vfd.enabled'),
        ]);
    }

    public function start(Request $request)
    {
        $run = $this->reconciliation->start('admin', $request->user());

        RunReconciliation::dispatch($run->id);

        return response()->json(['message' => 'Reconciliation started. It takes a few minutes; refresh to see the result.', 'run' => $run], 202);
    }

    public function show(Request $request, ReconciliationRun $run)
    {
        $data = $request->validate([
            'outcome' => ['nullable', Rule::in([ReconciliationItem::DIFFERENCE, ReconciliationItem::IN_PROGRESS, ReconciliationItem::UNREACHABLE])],
            'status' => ['nullable', Rule::in(['open', 'resolved'])],
        ]);

        $items = $run->items()
            ->with(['user:id,username,first_name,last_name,email', 'resolvedBy:id,name,email'])
            ->when($data['outcome'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->when($data['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->orderByRaw("FIELD(outcome, 'difference', 'unreachable', 'in_progress')")
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json(['run' => $run->load('startedBy:id,name,email'), 'items' => $items]);
    }

    public function resolve(Request $request, ReconciliationItem $item)
    {
        $data = $request->validate(['notes' => ['required', 'string', 'min:10', 'max:1000']]);

        return response()->json([
            'message' => 'Marked as resolved.',
            'item' => $this->reconciliation->resolve($item, $request->user(), $data['notes']),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\NjangiPaymentSubmission;
use App\Services\Njangi\ApproveNjangiPaymentSubmission;
use RuntimeException;

class NjangiPaymentSubmissionController extends Controller
{
    public function index()
    {
        $cycleId = request('cycle_id');
        $activeCycle = null;
        if ($cycleId) {
            $activeCycle = \App\Models\NjangiCycle::find($cycleId);
        } else {
            $activeCycle = \App\Models\NjangiCycle::where('status', 'active')->first()
                ?? \App\Models\NjangiCycle::latest('id')->first();
        }

        $query = NjangiPaymentSubmission::with([
                'member',
                'cycle',
                'session',
                'reviewer',
            ]);

        if ($activeCycle) {
            $query->where('njangi_cycle_id', $activeCycle->id);
        }

        $submissions = $query->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('submitted_at')
            ->paginate(15);

        // Names for any custom per-beneficiary splits shown in the table.
        $allocationMemberIds = $submissions->getCollection()
            ->flatMap(fn ($s) => array_keys($s->beneficiary_allocations ?? []))
            ->unique()
            ->values();
        $allocationNames = \App\Models\Member::whereIn('id', $allocationMemberIds)
            ->get()
            ->mapWithKeys(fn ($m) => [$m->id => trim($m->first_name . ' ' . $m->last_name)]);

        return view('njangi.submissions.index', compact('submissions', 'activeCycle', 'allocationNames'));
    }

    public function approve(
        NjangiPaymentSubmission $submission,
        ApproveNjangiPaymentSubmission $service
    ) {
        if (\App\Support\SegregationGuard::isSelf(auth()->user(), $submission->member_id)) {
            return redirect()
                ->back()
                ->with('error', 'Segregation of Duties Violation: You cannot review or approve your own Njangi payment submission. Another authorized officer must review this submission.');
        }

        try {
            $reviewerUserId = auth()->id();

            $service->execute($submission, $reviewerUserId);

            return redirect()
                ->back()
                ->with('success', 'Payment approved and contributions recorded.');
        } catch (RuntimeException $e) {
            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }
    }

    public function reject(NjangiPaymentSubmission $submission)
    {
        if ($submission->status !== 'pending') {
            return redirect()
                ->back()
                ->with('error', 'Only pending submissions can be rejected.');
        }

        if (\App\Support\SegregationGuard::isSelf(auth()->user(), $submission->member_id)) {
            return redirect()
                ->back()
                ->with('error', 'Segregation of Duties Violation: You cannot review or reject your own Njangi payment submission.');
        }

        $submission->update([
            'status' => 'rejected',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return redirect()
            ->back()
            ->with('success', 'Payment submission rejected.');
    }
}
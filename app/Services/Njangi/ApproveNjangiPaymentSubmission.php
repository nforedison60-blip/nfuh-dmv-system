<?php

namespace App\Services\Njangi;

use App\Models\NjangiContribution;
use App\Models\NjangiPaymentSubmission;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ApproveNjangiPaymentSubmission
{
    public function execute(NjangiPaymentSubmission $submission, int $reviewerUserId, ?string $reviewNote = null): void
    {
        $submission->load([
            'session.beneficiaries',
            'session.beneficiaries.cycleMember.member',
        ]);

        if ($submission->status === 'approved') {
            throw new RuntimeException('This submission has already been approved.');
        }

        if ($submission->status === 'rejected') {
            throw new RuntimeException('Rejected submissions cannot be approved.');
        }

        $beneficiaries = $submission->session->beneficiaries;

        if ($beneficiaries->isEmpty()) {
            throw new RuntimeException('Cannot approve submission because this session has no beneficiaries assigned.');
        }

        // Work out each beneficiary's share before touching the database.
        $shares = ! empty($submission->beneficiary_allocations)
            ? $this->customShares($submission, $beneficiaries)
            : $this->equalShares($submission, $beneficiaries);

        DB::transaction(function () use ($submission, $reviewerUserId, $reviewNote, $shares) {
            $submission->update([
                'status' => 'approved',
                'reviewed_by' => $reviewerUserId,
                'reviewed_at' => now(),
                'review_note' => $reviewNote,
            ]);

            foreach ($shares as $beneficiaryMemberId => $amount) {
                $alreadyExists = NjangiContribution::where('payment_submission_id', $submission->id)
                    ->where('contributor_member_id', $submission->member_id)
                    ->where('beneficiary_member_id', $beneficiaryMemberId)
                    ->exists();

                if ($alreadyExists) {
                    continue;
                }

                NjangiContribution::create([
                    'organization_id' => $submission->organization_id,
                    'njangi_cycle_id' => $submission->njangi_cycle_id,
                    'njangi_session_id' => $submission->njangi_session_id,
                    'contributor_member_id' => $submission->member_id,
                    'beneficiary_member_id' => $beneficiaryMemberId,
                    'payment_submission_id' => $submission->id,
                    'amount' => $amount,
                    'payment_date' => now()->toDateString(),
                    'payment_method' => 'zelle',
                    'reference_number' => null,
                    'notes' => 'Auto-created from approved Njangi payment submission.',
                ]);
            }
        });
    }

    /**
     * Split the payment equally; leftover cents go one each to the first beneficiaries.
     *
     * @return array<int, string> beneficiary member_id => amount
     */
    private function equalShares(NjangiPaymentSubmission $submission, $beneficiaries): array
    {
        $totalCents = BeneficiaryAllocation::toCents($submission->amount);
        $count = $beneficiaries->count();
        $base = intdiv($totalCents, $count);
        $remainder = $totalCents - ($base * $count);

        $shares = [];
        foreach ($beneficiaries as $sessionBeneficiary) {
            $cents = $base;
            if ($remainder > 0) {
                $cents++;
                $remainder--;
            }
            $shares[(int) $sessionBeneficiary->cycleMember->member_id] = number_format($cents / 100, 2, '.', '');
        }

        return $shares;
    }

    /**
     * Use the member's itemised split, after checking it still matches the session.
     *
     * @return array<int, string> beneficiary member_id => amount
     */
    private function customShares(NjangiPaymentSubmission $submission, $beneficiaries): array
    {
        $beneficiaryIds = $beneficiaries
            ->map(fn ($b) => (int) $b->cycleMember->member_id)
            ->all();

        $shares = [];
        $sumCents = 0;

        foreach ($submission->beneficiary_allocations as $memberId => $amount) {
            $memberId = (int) $memberId;

            if (! in_array($memberId, $beneficiaryIds, true)) {
                throw new RuntimeException('This payment was split to someone who is no longer a beneficiary of this session. Ask the member to resubmit.');
            }

            $cents = BeneficiaryAllocation::toCents($amount);
            if ($cents <= 0) {
                continue;
            }

            $sumCents += $cents;
            $shares[$memberId] = number_format($cents / 100, 2, '.', '');
        }

        if ($sumCents !== BeneficiaryAllocation::toCents($submission->amount)) {
            throw new RuntimeException('The beneficiary amounts on this submission do not add up to the payment amount.');
        }

        return $shares;
    }
}

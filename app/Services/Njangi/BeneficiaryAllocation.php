<?php

namespace App\Services\Njangi;

use App\Models\NjangiSession;
use Illuminate\Validation\ValidationException;

/**
 * Validates and normalises a member's custom split of a Njangi payment
 * across the beneficiaries of a session.
 *
 * Allocations are keyed by the beneficiary's member_id, with dollar amounts as values:
 *   [12 => '500.00', 15 => '200.00']
 *
 * All arithmetic is done in whole cents to avoid floating point rounding errors.
 */
class BeneficiaryAllocation
{
    /**
     * Validate the submitted allocations for a payment.
     *
     * Returns the normalised allocations (only amounts above $0, ordered by
     * beneficiary slot), or null when the payment should be split equally:
     * no allocations given, or the session has fewer than two beneficiaries.
     *
     * @param  array<int|string, mixed>|null  $input
     * @return array<int, string>|null
     *
     * @throws ValidationException
     */
    public static function normalize(NjangiSession $session, int $payerMemberId, float|string $total, ?array $input): ?array
    {
        $input = array_filter($input ?? [], fn ($value) => $value !== null && $value !== '');

        if ($input === []) {
            return null;
        }

        $beneficiaryIds = self::beneficiaryMemberIds($session);

        // With a single beneficiary there is nothing to split.
        if (count($beneficiaryIds) < 2) {
            return null;
        }

        $errors = [];
        $cents = [];

        foreach ($input as $memberId => $value) {
            $memberId = (int) $memberId;

            if (! in_array($memberId, $beneficiaryIds, true)) {
                $errors["allocations.{$memberId}"] = 'One of the selected people is not a beneficiary of this session.';
                continue;
            }

            if (! is_numeric($value) || (float) $value < 0) {
                $errors["allocations.{$memberId}"] = 'Each beneficiary amount must be $0 or more.';
                continue;
            }

            if (! preg_match('/^\d+(\.\d{1,2})?$/', trim((string) $value))) {
                $errors["allocations.{$memberId}"] = 'Beneficiary amounts can have at most 2 decimal places.';
                continue;
            }

            $amountCents = self::toCents($value);

            if ($memberId === $payerMemberId && $amountCents > 0) {
                $errors["allocations.{$memberId}"] = 'You are a beneficiary in this session, so your own share must be $0.';
                continue;
            }

            $cents[$memberId] = $amountCents;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $sum = array_sum($cents);
        $totalCents = self::toCents($total);

        if ($sum !== $totalCents) {
            throw ValidationException::withMessages([
                'allocations' => sprintf(
                    'The amounts per beneficiary add up to $%s, but your Play Amount is $%s. They must match.',
                    number_format($sum / 100, 2),
                    number_format($totalCents / 100, 2)
                ),
            ]);
        }

        // Keep only non-zero shares, in the session's beneficiary order.
        $normalized = [];
        foreach ($beneficiaryIds as $memberId) {
            if (($cents[$memberId] ?? 0) > 0) {
                $normalized[$memberId] = number_format($cents[$memberId] / 100, 2, '.', '');
            }
        }

        return $normalized;
    }

    /**
     * Member IDs of the session's beneficiaries, in beneficiary-slot order.
     *
     * @return array<int, int>
     */
    public static function beneficiaryMemberIds(NjangiSession $session): array
    {
        return $session->beneficiaries()
            ->with('cycleMember')
            ->orderBy('beneficiary_slot')
            ->get()
            ->map(fn ($beneficiary) => (int) optional($beneficiary->cycleMember)->member_id)
            ->filter()
            ->values()
            ->all();
    }

    public static function toCents(float|int|string $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}

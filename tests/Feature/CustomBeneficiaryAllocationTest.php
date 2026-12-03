<?php

use App\Models\Member;
use App\Models\NjangiContribution;
use App\Models\NjangiCycle;
use App\Models\NjangiCycleMember;
use App\Models\NjangiPaymentSubmission;
use App\Models\NjangiSession;
use App\Models\NjangiSessionBeneficiary;
use App\Models\Organization;
use App\Models\User;
use App\Services\Njangi\ApproveNjangiPaymentSubmission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Scenario: one paying member and a session with three beneficiaries.
 */
beforeEach(function () {
    Storage::fake('public');

    $this->org = Organization::create(['name' => 'NFUH Test']);

    $this->cycle = NjangiCycle::create([
        'organization_id' => $this->org->id,
        'name' => '2026 Cycle',
        'year' => 2026,
        'status' => 'active',
    ]);

    $this->session = NjangiSession::create([
        'organization_id' => $this->org->id,
        'njangi_cycle_id' => $this->cycle->id,
        'session_number' => 1,
        'session_date' => now(),
        'status' => 'open',
    ]);

    $makeMember = function (string $code, string $first, ?User $user = null) {
        return Member::create([
            'organization_id' => $this->org->id,
            'user_id' => $user?->id,
            'member_code' => $code,
            'first_name' => $first,
            'last_name' => 'Test',
            'phone' => '555'.$code,
        ]);
    };

    $this->payerUser = User::factory()->create();
    $this->payer = $makeMember('P1', 'Payer', $this->payerUser);
    $this->ben1 = $makeMember('B1', 'Ana');
    $this->ben2 = $makeMember('B2', 'Ben');
    $this->ben3 = $makeMember('B3', 'Cleo');
    $this->outsider = $makeMember('O1', 'Outsider');

    $this->addBeneficiary = function (Member $member, int $slot) {
        $cycleMember = NjangiCycleMember::create([
            'organization_id' => $this->org->id,
            'njangi_cycle_id' => $this->cycle->id,
            'member_id' => $member->id,
            'subscription_amount' => 200,
            'is_active' => true,
        ]);

        return NjangiSessionBeneficiary::create([
            'organization_id' => $this->org->id,
            'njangi_session_id' => $this->session->id,
            'njangi_cycle_member_id' => $cycleMember->id,
            'beneficiary_slot' => $slot,
        ]);
    };

    ($this->addBeneficiary)($this->ben1, 1);
    ($this->addBeneficiary)($this->ben2, 2);
    ($this->addBeneficiary)($this->ben3, 3);

    $this->submit = function (array $overrides = []) {
        return $this->actingAs($this->payerUser)->post('/member/submissions', array_merge([
            'njangi_session_id' => $this->session->id,
            'amount' => 800,
            'is_attending' => 1,
            'screenshot' => UploadedFile::fake()->image('zelle.png'),
            'member_note' => null,
        ], $overrides));
    };

    $this->reviewer = User::factory()->create();
});

test('member can split a payment with a custom amount per beneficiary', function () {
    $response = ($this->submit)([
        'split_mode' => 'custom',
        'allocations' => [
            $this->ben1->id => '500',
            $this->ben2->id => '200',
            $this->ben3->id => '100.00',
        ],
    ]);

    $response->assertRedirect(route('member.njangi-payments'));
    $response->assertSessionHasNoErrors();

    $submission = NjangiPaymentSubmission::firstOrFail();
    expect($submission->beneficiary_allocations)->toBe([
        (string) $this->ben1->id => '500.00',
        (string) $this->ben2->id => '200.00',
        (string) $this->ben3->id => '100.00',
    ]);
});

test('zero shares are dropped from a custom split', function () {
    ($this->submit)([
        'split_mode' => 'custom',
        'allocations' => [
            $this->ben1->id => '800',
            $this->ben2->id => '0',
            $this->ben3->id => '',
        ],
    ])->assertSessionHasNoErrors();

    expect(NjangiPaymentSubmission::firstOrFail()->beneficiary_allocations)
        ->toBe([(string) $this->ben1->id => '800.00']);
});

test('custom amounts must add up to the play amount', function () {
    ($this->submit)([
        'split_mode' => 'custom',
        'allocations' => [
            $this->ben1->id => '500',
            $this->ben2->id => '200',
            $this->ben3->id => '50',
        ],
    ])->assertSessionHasErrors('allocations');

    expect(NjangiPaymentSubmission::count())->toBe(0);
});

test('custom split cannot include someone who is not a beneficiary', function () {
    ($this->submit)([
        'split_mode' => 'custom',
        'allocations' => [
            $this->ben1->id => '700',
            $this->outsider->id => '100',
        ],
    ])->assertSessionHasErrors("allocations.{$this->outsider->id}");

    expect(NjangiPaymentSubmission::count())->toBe(0);
});

test('a member who is also a beneficiary cannot allocate money to themselves', function () {
    ($this->addBeneficiary)($this->payer, 4);

    ($this->submit)([
        'split_mode' => 'custom',
        'allocations' => [
            $this->ben1->id => '700',
            $this->payer->id => '100',
        ],
    ])->assertSessionHasErrors("allocations.{$this->payer->id}");

    expect(NjangiPaymentSubmission::count())->toBe(0);
});

test('choosing equal split ignores any allocation values sent', function () {
    ($this->submit)([
        'split_mode' => 'equal',
        'allocations' => [$this->ben1->id => '1'],
    ])->assertSessionHasNoErrors();

    expect(NjangiPaymentSubmission::firstOrFail()->beneficiary_allocations)->toBeNull();
});

test('approval records contributions using the custom amounts', function () {
    $submission = NjangiPaymentSubmission::create([
        'organization_id' => $this->org->id,
        'member_id' => $this->payer->id,
        'njangi_cycle_id' => $this->cycle->id,
        'njangi_session_id' => $this->session->id,
        'amount' => 1100,
        'beneficiary_allocations' => [
            $this->ben1->id => '500.00',
            $this->ben2->id => '300.00',
            $this->ben3->id => '300.00',
        ],
        'is_attending' => true,
        'screenshot_path' => 'screenshots/x.png',
        'status' => 'pending',
    ]);

    app(ApproveNjangiPaymentSubmission::class)->execute($submission, $this->reviewer->id);

    $amounts = NjangiContribution::where('payment_submission_id', $submission->id)
        ->pluck('amount', 'beneficiary_member_id')
        ->map(fn ($a) => (float) $a)
        ->all();

    expect($amounts)->toEqual([
        $this->ben1->id => 500.0,
        $this->ben2->id => 300.0,
        $this->ben3->id => 300.0,
    ]);
    expect($submission->fresh()->status)->toBe('approved');
});

test('approval is blocked if a custom split names someone no longer a beneficiary', function () {
    $submission = NjangiPaymentSubmission::create([
        'organization_id' => $this->org->id,
        'member_id' => $this->payer->id,
        'njangi_cycle_id' => $this->cycle->id,
        'njangi_session_id' => $this->session->id,
        'amount' => 800,
        'beneficiary_allocations' => [
            $this->ben1->id => '400.00',
            $this->outsider->id => '400.00',
        ],
        'is_attending' => true,
        'screenshot_path' => 'screenshots/x.png',
        'status' => 'pending',
    ]);

    expect(fn () => app(ApproveNjangiPaymentSubmission::class)->execute($submission, $this->reviewer->id))
        ->toThrow(RuntimeException::class);

    expect($submission->fresh()->status)->toBe('pending');
    expect(NjangiContribution::count())->toBe(0);
});

test('submissions without a custom split are still shared equally on approval', function () {
    $submission = NjangiPaymentSubmission::create([
        'organization_id' => $this->org->id,
        'member_id' => $this->payer->id,
        'njangi_cycle_id' => $this->cycle->id,
        'njangi_session_id' => $this->session->id,
        'amount' => 100,
        'is_attending' => true,
        'screenshot_path' => 'screenshots/x.png',
        'status' => 'pending',
    ]);

    app(ApproveNjangiPaymentSubmission::class)->execute($submission, $this->reviewer->id);

    $amounts = NjangiContribution::orderBy('id')->pluck('amount')->map(fn ($a) => (float) $a)->all();
    expect($amounts)->toEqual([33.34, 33.33, 33.33]);
});

test('payment page offers the per-beneficiary split for the session', function () {
    NjangiCycleMember::create([
        'organization_id' => $this->org->id,
        'njangi_cycle_id' => $this->cycle->id,
        'member_id' => $this->payer->id,
        'subscription_amount' => 200,
        'is_active' => true,
    ]);

    $this->actingAs($this->payerUser)
        ->get('/member/njangi-payments')
        ->assertOk()
        ->assertSee('Amount per beneficiary')
        ->assertSee('beneficiary_list', false);
});

test('treasurer list shows the custom split breakdown', function () {
    \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin']);
    $this->reviewer->assignRole('admin');

    NjangiPaymentSubmission::create([
        'organization_id' => $this->org->id,
        'member_id' => $this->payer->id,
        'njangi_cycle_id' => $this->cycle->id,
        'njangi_session_id' => $this->session->id,
        'amount' => 700,
        'beneficiary_allocations' => [
            $this->ben1->id => '500.00',
            $this->ben2->id => '200.00',
        ],
        'is_attending' => true,
        'screenshot_path' => 'screenshots/x.png',
        'status' => 'pending',
    ]);

    $this->actingAs($this->reviewer)
        ->get(route('njangi-submissions.index'))
        ->assertOk()
        ->assertSee('Custom split')
        ->assertSee('Ana Test: $500.00')
        ->assertSee('Ben Test: $200.00');
});

<?php

namespace Tests\Feature\Partners;

use App\Models\ContinuityPurchase;
use App\Models\PartnerWalletTransaction;
use App\Services\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Member raises a purchase with bill photos; the partner approves (commission
 * debited from its wallet) or rejects; decided exactly once.
 */
class ContinuityPurchaseTest extends PartnersTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function raise($user, $partner, array $overrides = [])
    {
        return $this->post('/api/v1/continuity-purchases', array_merge([
            'partner_id'    => $partner->id,
            'amount'        => '1499.00',
            'purchase_date' => now()->toDateString(),
            'bill_images'   => [UploadedFile::fake()->image('bill1.jpg'), UploadedFile::fake()->image('bill2.jpg')],
        ], $overrides), $this->bearer($this->tokenFor($user)));
    }

    public function test_member_raises_a_purchase_with_bill_photos_stored_privately(): void
    {
        $partner = $this->makePartner();
        $user = $this->member();

        $res = $this->raise($user, $partner)->assertStatus(200)
            ->assertJsonPath('data.status_label', 'pending')
            ->assertJsonPath('data.amount', '1499.00')
            ->assertJsonPath('data.bill_count', 2);
        $this->assertArrayNotHasKey('commission_amount', $res->json('data')); // members never see commission

        $purchase = ContinuityPurchase::first();
        $this->assertSame('CP' . str_pad((string) $purchase->id, 6, '0', STR_PAD_LEFT), $purchase->purchase_ref);
        Storage::disk('local')->assertExists($purchase->bill_images);
        Storage::disk('public')->assertMissing($purchase->bill_images);

        $this->get('/api/v1/continuity-purchases/' . $purchase->id . '/bills/0', $this->bearer($this->tokenFor($user)))->assertStatus(200);
        $this->get('/api/v1/continuity-purchases/' . $purchase->id . '/bills/5', $this->bearer($this->tokenFor($user)))->assertStatus(404);
    }

    public function test_purchase_validation(): void
    {
        $partner = $this->makePartner();
        $user = $this->member();

        $this->raise($user, $partner, ['purchase_date' => now()->addDay()->toDateString()])->assertStatus(422)->assertJsonValidationErrors('purchase_date');
        $this->raise($user, $partner, ['bill_images' => []])->assertStatus(422)->assertJsonValidationErrors('bill_images');
        $this->raise($user, $partner, ['amount' => '10.555'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->raise($user, $partner, ['amount' => '-10'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->raise($user, $partner, ['amount' => '0'])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->raise($user, $this->makePartner(['is_active' => 0]))->assertStatus(422)->assertJsonValidationErrors('partner_id');
        $this->assertSame(0, ContinuityPurchase::count());
    }

    public function test_the_starpoint_link_partner_cannot_be_raised_from_the_app(): void
    {
        $this->raise($this->member(), $this->starpoint())->assertStatus(422)->assertJsonValidationErrors('partner_id');
        $this->raise($this->member(), $this->makePartner(['mode' => 'auto']))->assertStatus(422)->assertJsonValidationErrors('partner_id');
        $this->assertSame(0, ContinuityPurchase::count());
    }

    public function test_a_double_tap_does_not_create_two_pending_purchases(): void
    {
        $partner = $this->makePartner();
        $user = $this->member();
        $this->raise($user, $partner)->assertStatus(200);
        $this->raise($user, $partner)->assertStatus(422);
        $this->assertSame(1, ContinuityPurchase::count());
    }

    public function test_approve_debits_the_exact_commission_and_freezes_the_percentage(): void
    {
        $partner = $this->makePartner(['commission_pct' => '5.00', 'wallet_balance' => '0.00']);
        $this->rechargeTo($partner, '1000.00');
        $purchase = $this->pendingPurchase($partner, $this->member(), '1499.00');

        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->partnerLogin($partner)))
            ->assertStatus(200)
            ->assertJsonPath('data.status_label', 'approved')
            ->assertJsonPath('data.commission_pct', '5.00')
            ->assertJsonPath('data.commission_amount', '74.95')
            ->assertJsonPath('data.wallet_balance_after', '925.05');

        $this->assertSame('925.05', $this->balanceOf($partner));
        $debit = PartnerWalletTransaction::where('type', 'commission_debit')->sole();
        $this->assertSame('74.95', Money::of($debit->amount));
        $this->assertSame('925.05', Money::of($debit->balance_after));
        $this->assertSame((int) $purchase->id, (int) $debit->continuity_purchase_id);
        $this->assertSame((int) $purchase->user_id, (int) $debit->user_id);
        $this->assertLedgerReconciles($partner);

        // A later percentage change never rewrites the decided purchase.
        $partner->forceFill(['commission_pct' => '10.00'])->save();
        $this->assertSame('5.00', Money::of(ContinuityPurchase::find($purchase->id)->commission_pct));
    }

    public function test_rounding_edge_half_a_paisa_rounds_up(): void
    {
        $partner = $this->makePartner(['commission_pct' => '5.00']);
        $this->rechargeTo($partner, '1.00');
        $purchase = $this->pendingPurchase($partner, $this->member(), '0.10'); // 0.005

        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->partnerLogin($partner)))
            ->assertStatus(200)->assertJsonPath('data.commission_amount', '0.01');
        $this->assertSame('0.99', $this->balanceOf($partner));
    }

    public function test_insufficient_balance_refuses_and_writes_nothing(): void
    {
        $partner = $this->makePartner(['commission_pct' => '5.00']);
        $this->rechargeTo($partner, '74.94');
        $purchase = $this->pendingPurchase($partner, $this->member(), '1499.00'); // needs 74.95

        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->partnerLogin($partner)))
            ->assertStatus(422)
            ->assertJsonPath('code', 'insufficient_balance')
            ->assertJsonPath('message', 'Partner wallet balance 74.94 is below commission 74.95');

        $this->assertSame('74.94', $this->balanceOf($partner));
        $this->assertSame(0, PartnerWalletTransaction::where('type', 'commission_debit')->count());
        $fresh = ContinuityPurchase::find($purchase->id);
        $this->assertSame(ContinuityPurchase::STATUS_PENDING, (int) $fresh->status);
        $this->assertNull($fresh->commission_amount);

        // exactly enough is enough
        $this->rechargeTo($partner, '0.01');
        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->partnerLogin($partner)))
            ->assertStatus(200)->assertJsonPath('data.wallet_balance_after', '0.00');
        $this->assertLedgerReconciles($partner);
    }

    public function test_a_purchase_is_decided_only_once(): void
    {
        $partner = $this->makePartner(['commission_pct' => '5.00']);
        $this->rechargeTo($partner, '1000.00');
        $purchase = $this->pendingPurchase($partner, $this->member(), '1499.00');
        $token = $this->partnerLogin($partner);

        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($token))->assertStatus(200);
        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($token))
            ->assertStatus(409)->assertJsonPath('code', 'already_decided');
        $this->patchJson('/api/v1/partner/continuity-purchases/reject', ['id' => $purchase->id, 'reason' => 'Changed my mind'], $this->bearer($token))
            ->assertStatus(409)->assertJsonPath('code', 'already_decided');

        $this->assertSame('925.05', $this->balanceOf($partner));
        $this->assertSame(1, PartnerWalletTransaction::where('type', 'commission_debit')->count());
        $this->assertSame(ContinuityPurchase::STATUS_APPROVED, (int) ContinuityPurchase::find($purchase->id)->status);
    }

    public function test_reject_needs_a_reason_moves_no_money_and_is_final(): void
    {
        $partner = $this->makePartner();
        $this->rechargeTo($partner, '100.00');
        $purchase = $this->pendingPurchase($partner, $this->member(), '500.00');
        $token = $this->partnerLogin($partner);

        $this->patchJson('/api/v1/partner/continuity-purchases/reject', ['id' => $purchase->id], $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->patchJson('/api/v1/partner/continuity-purchases/reject', ['id' => $purchase->id, 'reason' => 'Bill is not ours'], $this->bearer($token))
            ->assertStatus(200)->assertJsonPath('data.status_label', 'rejected')->assertJsonPath('data.rejection_reason', 'Bill is not ours');
        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($token))
            ->assertStatus(409);

        $this->assertSame('100.00', $this->balanceOf($partner));
        $this->assertSame(0, PartnerWalletTransaction::where('type', 'commission_debit')->count());
    }

    public function test_only_the_owning_partner_can_see_or_decide_a_purchase(): void
    {
        $a = $this->makePartner();
        $b = $this->makePartner();
        $this->rechargeTo($a, '1000.00');
        $this->rechargeTo($b, '1000.00');
        $purchase = $this->pendingPurchase($a, $this->member(), '1499.00');
        $tokenB = $this->partnerLogin($b);

        $this->getJson('/api/v1/partner/continuity-purchases/' . $purchase->id, $this->bearer($tokenB))->assertStatus(404);
        $this->get('/api/v1/partner/continuity-purchases/' . $purchase->id . '/bills/0', $this->bearer($tokenB))->assertStatus(404);
        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($tokenB))->assertStatus(404);
        $this->patchJson('/api/v1/partner/continuity-purchases/reject', ['id' => $purchase->id, 'reason' => 'not mine'], $this->bearer($tokenB))->assertStatus(404);
        $this->getJson('/api/v1/partner/continuity-purchases', $this->bearer($tokenB))->assertJsonPath('pageInfo.total_records', 0);
        $this->getJson('/api/v1/partner/wallet-transactions', $this->bearer($tokenB))
            ->assertJsonPath('pageInfo.total_records', 1) // its own recharge only
            ->assertJsonPath('data.0.partner.id', (int) $b->id);
        // a partner_id filter cannot widen the scope
        $this->getJson('/api/v1/partner/wallet-transactions?search_param=' . urlencode(json_encode(['partner_id' => $a->id])), $this->bearer($tokenB))
            ->assertJsonPath('pageInfo.total_records', 1)->assertJsonPath('data.0.partner.id', (int) $b->id);

        $this->assertSame(ContinuityPurchase::STATUS_PENDING, (int) ContinuityPurchase::find($purchase->id)->status);
        $this->assertSame('1000.00', $this->balanceOf($a));
    }

    public function test_a_member_or_admin_cannot_approve(): void
    {
        $partner = $this->makePartner();
        $this->rechargeTo($partner, '1000.00');
        $user = $this->member();
        $purchase = $this->pendingPurchase($partner, $user, '1499.00');

        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->tokenFor($user)))->assertStatus(401);
        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->tokenFor($this->superAdmin())))->assertStatus(401);
        $this->assertSame(ContinuityPurchase::STATUS_PENDING, (int) ContinuityPurchase::find($purchase->id)->status);
    }

    public function test_members_see_only_their_own_purchases(): void
    {
        $partner = $this->makePartner();
        $mine = $this->member();
        $other = $this->member();
        $this->pendingPurchase($partner, $mine, '10.00');
        $theirs = $this->pendingPurchase($partner, $other, '20.00');

        $this->getJson('/api/v1/continuity-purchases', $this->bearer($this->tokenFor($mine)))
            ->assertJsonPath('pageInfo.total_records', 1)->assertJsonPath('data.0.amount', '10.00');
        $this->getJson('/api/v1/continuity-purchases/' . $theirs->id, $this->bearer($this->tokenFor($mine)))->assertStatus(404);
    }

    public function test_admin_lists_filter_by_partner_type_status_and_date(): void
    {
        $a = $this->makePartner();
        $b = $this->makePartner();
        $this->rechargeTo($a, '1000.00');
        $this->rechargeTo($b, '500.00');
        $purchase = $this->pendingPurchase($a, $this->member(), '1499.00');
        $this->patchJson('/api/v1/partner/continuity-purchases/approve', ['id' => $purchase->id], $this->bearer($this->partnerLogin($a)))->assertStatus(200);
        $this->pendingPurchase($b, $this->member(), '50.00');

        $admin = $this->superAdmin();
        $q = fn (array $p) => '?search_param=' . urlencode(json_encode($p));

        $this->getJson('/api/v1/partner-wallet-transactions', $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 3)
            ->assertJsonPath('totals.recharged', '1500.00')
            ->assertJsonPath('totals.commission', '74.95');
        $this->getJson('/api/v1/partner-wallet-transactions' . $q(['partner_id' => $a->id]), $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 2);
        $this->getJson('/api/v1/partner-wallet-transactions' . $q(['type' => 'commission_debit']), $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 1)->assertJsonPath('data.0.user.customer_id', $purchase->user->customer_id);
        $this->getJson('/api/v1/partner-wallet-transactions' . $q(['status' => 'approved']), $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 1);
        $this->getJson('/api/v1/partner-wallet-transactions' . $q(['fromdate' => now()->addDay()->toDateString()]), $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 0);

        $this->getJson('/api/v1/admin-continuity-purchases' . $q(['status' => 'pending']), $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 1)->assertJsonPath('data.0.amount', '50.00');
        $this->getJson('/api/v1/admin-continuity-purchases' . $q(['status' => 1, 'partner_id' => $a->id]), $this->bearer($this->tokenFor($admin)))
            ->assertJsonPath('pageInfo.total_records', 1)->assertJsonPath('data.0.commission_amount', '74.95');
        $this->getJson('/api/v1/admin-continuity-purchases/' . $purchase->id, $this->bearer($this->tokenFor($admin)))
            ->assertStatus(200)->assertJsonCount(1, 'data.transactions');

        $this->get('/api/v1/partner-wallet-transactions/export/excel', $this->bearer($this->tokenFor($admin)))->assertStatus(200)->assertDownload('partner-transactions.xlsx');
        $this->get('/api/v1/admin-continuity-purchases/export/excel', $this->bearer($this->tokenFor($admin)))->assertStatus(200)->assertDownload('continuity-purchases.xlsx');
    }

    private function rechargeTo($partner, string $amount): void
    {
        $this->postJson('/api/v1/partners/recharge', ['partner_id' => $partner->id, 'amount' => $amount], $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(200);
    }
}

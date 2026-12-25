<?php

namespace Tests\Feature\Partners;

use App\Models\Partner;
use App\Models\PartnerWalletTransaction;
use Illuminate\Support\Facades\Hash;

/** Admin Partners master, recharge, and who may reach them. */
class PartnerAdminTest extends PartnersTestCase
{
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'company_name'   => 'Ambur Super Mart',
            'contact_person' => 'Ravi',
            'mobile'         => '+91 98765 43210',
            'email'          => 'store@example.com',
            'address_line1'  => '12 Bazaar Street',
            'city'           => 'Ambur',
            'state'          => 'Tamil Nadu',
            'pincode'        => '635802',
            'gstin'          => '33abcde1234f1z5',
            'commission_pct' => '5.5',
            'mode'           => 'manual',
            'username'       => 'ambur.mart',
            'password'       => 'StrongPass1',
        ], $overrides);
    }

    public function test_super_admin_creates_a_partner_with_a_hashed_password_and_empty_wallet(): void
    {
        $admin = $this->superAdmin();
        $res = $this->postJson('/api/v1/partners', $this->payload(['wallet_balance' => '50000.00']), $this->bearer($this->tokenFor($admin)));

        $res->assertStatus(200)
            ->assertJsonPath('data.partner_code', 'PTR0001')
            ->assertJsonPath('data.commission_pct', '5.50')
            ->assertJsonPath('data.mobile', '9876543210')
            ->assertJsonPath('data.gstin', '33ABCDE1234F1Z5')
            ->assertJsonPath('data.wallet_balance', '0.00'); // never taken from the request
        $this->assertArrayNotHasKey('password', $res->json('data'));

        $partner = Partner::first();
        $this->assertTrue(Hash::check('StrongPass1', $partner->password));
        $this->assertSame((int) $admin->id, (int) $partner->created_by);
    }

    public function test_partner_validation_rejects_bad_money_and_rules(): void
    {
        $headers = $this->bearer($this->tokenFor($this->superAdmin()));

        foreach (['100.01', '5.125', '-1', 'abc'] as $pct) {
            $this->postJson('/api/v1/partners', $this->payload(['commission_pct' => $pct]), $this->bearer($this->tokenFor($this->superAdmin())))
                ->assertStatus(422)->assertJsonValidationErrors('commission_pct');
        }
        $this->postJson('/api/v1/partners', $this->payload(['link_code' => 'starpoint', 'mode' => 'manual']), $headers)
            ->assertStatus(422)->assertJsonValidationErrors('mode');
        $this->postJson('/api/v1/partners', $this->payload(['pincode' => '1234']), $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(422)->assertJsonValidationErrors('pincode');
        $this->postJson('/api/v1/partners', $this->payload(['mode' => 'other']), $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(422)->assertJsonValidationErrors('mode');
        $this->assertSame(0, Partner::count());
    }

    public function test_username_is_unique_among_live_partners_only(): void
    {
        $this->makePartner(['username' => 'ambur.mart']);
        $this->postJson('/api/v1/partners', $this->payload(), $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(422)->assertJsonValidationErrors('username');

        Partner::where('username', 'ambur.mart')->update(['is_deleted' => 1]);
        $this->postJson('/api/v1/partners', $this->payload(), $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(200);
    }

    public function test_sub_admin_without_the_flag_gets_403_everywhere(): void
    {
        $partner = $this->makePartner();
        $token = $this->tokenFor($this->subAdmin(false));

        $this->getJson('/api/v1/partners', $this->bearer($token))->assertStatus(403)->assertJsonPath('code', 'forbidden');
        $this->postJson('/api/v1/partners', $this->payload(), $this->bearer($token))->assertStatus(403);
        $this->postJson('/api/v1/partners/recharge', ['partner_id' => $partner->id, 'amount' => '100'], $this->bearer($token))->assertStatus(403);
        $this->getJson('/api/v1/partner-wallet-transactions', $this->bearer($token))->assertStatus(403);
        $this->getJson('/api/v1/admin-continuity-purchases', $this->bearer($token))->assertStatus(403);
        $this->assertSame('0.00', $this->balanceOf($partner));
    }

    public function test_sub_admin_with_the_flag_has_full_access(): void
    {
        $partner = $this->makePartner();
        $token = $this->tokenFor($this->subAdmin(true));

        $this->getJson('/api/v1/partners', $this->bearer($token))->assertStatus(200)->assertJsonPath('pageInfo.total_records', 1);
        $this->postJson('/api/v1/partners/recharge', ['partner_id' => $partner->id, 'amount' => '100'], $this->bearer($token))
            ->assertStatus(200)->assertJsonPath('data.wallet_balance', '100.00');
    }

    public function test_member_and_partner_tokens_cannot_reach_admin_routes(): void
    {
        $partner = $this->makePartner();
        $this->getJson('/api/v1/partners', $this->bearer($this->tokenFor($this->member())))->assertStatus(401);
        $this->getJson('/api/v1/partners', $this->bearer($this->partnerLogin($partner)))->assertStatus(401);
        $this->getJson('/api/v1/partners')->assertStatus(401);
    }

    public function test_recharges_accumulate_exactly_with_an_immutable_ledger(): void
    {
        $partner = $this->makePartner();
        $admin = $this->superAdmin();

        foreach (['1000', '1000.00', '0.10', '0.20'] as $amount) {
            $this->postJson('/api/v1/partners/recharge', [
                'partner_id' => $partner->id, 'amount' => $amount, 'reference' => 'UTR123',
            ], $this->bearer($this->tokenFor($admin)))->assertStatus(200);
        }

        $this->assertSame('2000.30', $this->balanceOf($partner));
        $rows = PartnerWalletTransaction::orderBy('id')->get();
        $this->assertCount(4, $rows);
        $this->assertSame(['1000.00', '2000.00', '2000.10', '2000.30'], $rows->map(fn ($r) => \App\Services\Money::of($r->balance_after))->all());
        $this->assertSame('recharge', $rows[0]->type);
        $this->assertSame('credit', $rows[0]->direction);
        $this->assertSame((int) $admin->id, (int) $rows[0]->created_by);
        $this->assertLedgerReconciles($partner);

        $this->expectException(\LogicException::class);
        $rows[0]->amount = '1.00';
        $rows[0]->save();
    }

    public function test_recharge_refuses_zero_negative_and_three_decimals(): void
    {
        $partner = $this->makePartner();
        foreach (['0', '0.00', '-100', '10.005', 'abc', '', '1e5'] as $bad) {
            $this->postJson('/api/v1/partners/recharge', ['partner_id' => $partner->id, 'amount' => $bad], $this->bearer($this->tokenFor($this->superAdmin())))
                ->assertStatus(422);
        }
        $this->postJson('/api/v1/partners/recharge', ['partner_id' => 99999, 'amount' => '10'], $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(404)->assertJsonPath('code', 'not_found');
        $this->assertSame(0, PartnerWalletTransaction::count());
        $this->assertSame('0.00', $this->balanceOf($partner));
    }

    public function test_admin_wallet_adjustments_and_withdrawal_are_locked_ledgered_and_never_go_below_zero(): void
    {
        $partner = $this->makePartner();
        $admin = $this->superAdmin();
        $auth = $this->bearer($this->tokenFor($admin));
        $this->postJson('/api/v1/partners/recharge', ['partner_id' => $partner->id, 'amount' => '1000.00'], $auth)->assertStatus(200);

        // Correction in, correction out.
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'adjustment_credit',
            'amount' => '25.50', 'remarks' => 'Commission wrongly debited on CP000009'], $auth)
            ->assertStatus(200)->assertJsonPath('data.wallet_balance', '1025.50')->assertJsonPath('data.type', 'adjustment');
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'adjustment_debit',
            'amount' => '0.50', 'remarks' => 'Rounding correction'], $auth)
            ->assertStatus(200)->assertJsonPath('data.wallet_balance', '1025.00')->assertJsonPath('data.direction', 'debit');

        // Refusals: more than the balance, missing reason, missing withdrawal reference, bad kind/amounts, unknown partner.
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'withdrawal',
            'amount' => '1025.01', 'reference' => 'UTR1', 'remarks' => 'Exit settlement'], $auth)
            ->assertStatus(422)->assertJsonPath('code', 'insufficient_balance');
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'adjustment_debit', 'amount' => '1'], $auth)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['remarks']]);
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'withdrawal', 'amount' => '1', 'remarks' => 'Exit'], $auth)
            ->assertStatus(422)->assertJsonStructure(['errors' => ['reference']]);
        foreach ([['kind' => 'gift'], ['amount' => '0'], ['amount' => '-5'], ['amount' => '1.005'], ['amount' => '1e3']] as $bad) {
            $this->postJson('/api/v1/partners/wallet-adjustment', $bad + ['partner_id' => $partner->id, 'kind' => 'adjustment_credit',
                'amount' => '1', 'remarks' => 'Test'], $auth)->assertStatus(422);
        }
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => 99999, 'kind' => 'adjustment_credit', 'amount' => '1', 'remarks' => 'Test'], $auth)
            ->assertStatus(404);
        $this->assertSame('1025.00', $this->balanceOf($partner));

        // Withdraw everything -> zero -> partner can now be deleted.
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'withdrawal',
            'amount' => '1025.00', 'reference' => 'NEFT998877', 'remarks' => 'Exit settlement'], $auth)
            ->assertStatus(200)->assertJsonPath('data.wallet_balance', '0.00')->assertJsonPath('data.type', 'withdrawal');
        $this->assertSame(['recharge', 'adjustment', 'adjustment', 'withdrawal'], PartnerWalletTransaction::orderBy('id')->pluck('type')->all());
        $this->assertSame((int) $admin->id, (int) PartnerWalletTransaction::where('type', 'withdrawal')->value('created_by'));
        $this->assertLedgerReconciles($partner);
        $this->getJson('/api/v1/partner-wallet-transactions?type=withdrawal', $auth)->assertStatus(200);
        $this->deleteJson('/api/v1/partners/' . $partner->id, [], $auth)->assertStatus(200);
    }

    public function test_sub_admin_without_partners_permission_cannot_adjust_wallets(): void
    {
        $partner = $this->makePartner(['wallet_balance' => '0.00']);
        $sub = $this->subAdmin(false);
        $this->postJson('/api/v1/partners/wallet-adjustment', ['partner_id' => $partner->id, 'kind' => 'adjustment_credit',
            'amount' => '10', 'remarks' => 'Test'], $this->bearer($this->tokenFor($sub)))->assertStatus(403);
        $this->assertSame(0, PartnerWalletTransaction::count());
    }

    public function test_a_partner_holding_money_cannot_be_deleted(): void
    {
        $partner = $this->makePartner(['wallet_balance' => '10.00']);
        $this->deleteJson('/api/v1/partners/' . $partner->id, [], $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(422)->assertJsonPath('code', 'wallet_not_empty');

        $empty = $this->makePartner(['link_code' => 'shop-x', 'mode' => 'auto']);
        $this->deleteJson('/api/v1/partners/' . $empty->id, [], $this->bearer($this->tokenFor($this->superAdmin())))->assertStatus(200);
        $this->assertSame(1, (int) Partner::find($empty->id)->is_deleted);
        $this->assertNull(Partner::find($empty->id)->link_code); // released for reuse
    }

    public function test_deactivating_a_partner_ends_its_session(): void
    {
        $partner = $this->makePartner();
        $partnerToken = $this->partnerLogin($partner);
        $this->getJson('/api/v1/partner/me', $this->bearer($partnerToken))->assertStatus(200);

        $this->patchJson('/api/v1/partners/status-update', ['id' => $partner->id, 'is_active' => 0], $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(200);
        $this->getJson('/api/v1/partner/me', $this->bearer($partnerToken))->assertStatus(401);
    }

    public function test_update_with_new_password_kills_the_old_session_and_keeps_the_wallet(): void
    {
        $partner = $this->makePartner(['wallet_balance' => '500.00']);
        $partnerToken = $this->partnerLogin($partner);

        $payload = $this->payload(['username' => $partner->username, 'password' => 'NewPassword9', 'wallet_balance' => '0']);
        $this->putJson('/api/v1/partners/' . $partner->id, $payload, $this->bearer($this->tokenFor($this->superAdmin())))
            ->assertStatus(200)->assertJsonPath('data.wallet_balance', '500.00');

        $this->getJson('/api/v1/partner/me', $this->bearer($partnerToken))->assertStatus(401)->assertJsonPath('code', 'session_expired');
        $this->partnerLogin(Partner::find($partner->id), 'NewPassword9');
    }
}

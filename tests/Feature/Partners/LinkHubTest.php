<?php

namespace Tests\Feature\Partners;

use App\Models\ContinuityPurchase;
use App\Models\LinkEvent;
use App\Models\Partner;
use App\Models\PartnerWalletTransaction;
use App\Services\Money;
use Illuminate\Support\Str;

/**
 * The signed hub -> SUW endpoints (contract 07 §2, §4): HMAC, idempotency,
 * auto-approved purchases, insufficient balance, reversals and their cap.
 */
class LinkHubTest extends PartnersTestCase
{
    private const SECRET = 'test-hub-secret-0123456789abcdef0123456789';

    private Partner $starpoint;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.link.keys' => ['hub' => self::SECRET], 'services.link.window' => 300]);
        $this->starpoint = $this->starpoint(['commission_pct' => '5.00']);
        $this->member(['mobile' => '9876543210']);
    }

    // ----- signing helpers ---------------------------------------------------

    private function sign(string $method, string $path, string $body, ?int $ts = null, string $secret = self::SECRET): array
    {
        $ts = $ts ?? time();

        return [
            'X-Link-Key'       => 'hub',
            'X-Link-Timestamp' => (string) $ts,
            'X-Link-Signature' => hash_hmac('sha256', $ts . '.' . $method . '.' . $path . '.' . $body, $secret),
        ];
    }

    private function signedPost(string $path, array $payload, array $headerOverrides = [])
    {
        $body = json_encode($payload);
        $headers = array_merge($this->sign('POST', $path, $body), [
            'Idempotency-Key' => $payload['event_id'] ?? '',
            'Content-Type'    => 'application/json',
            'Accept'          => 'application/json',
        ], $headerOverrides);

        return $this->call('POST', $path, [], [], [], $this->serverHeaders($headers), $body);
    }

    private function signedGet(string $path, array $headerOverrides = [])
    {
        $headers = array_merge($this->sign('GET', $path, ''), ['Accept' => 'application/json'], $headerOverrides);

        return $this->call('GET', $path, [], [], [], $this->serverHeaders($headers));
    }

    private function serverHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            $server[in_array($key, ['CONTENT_TYPE'], true) ? $key : 'HTTP_' . $key] = $v;
        }

        return $server;
    }

    private function purchase(array $overrides = []): array
    {
        return array_merge([
            'event_id'       => (string) Str::uuid(),
            'event_type'     => 'partner_purchase.created',
            'source'         => 'starpoint',
            'order_number'   => 'SP2627000123',
            'invoice_number' => 'INV/26-27/000045',
            'mobile'         => '+91 98765 43210',
            'customer_name'  => 'Ravi',
            'bill_amount'    => '1499.00',
            'purchased_at'   => '2026-12-24T18:30:00+05:30',
            'item_count'     => 2,
            'items'          => [['name' => 'Atta 5 kg', 'qty' => '1', 'amount' => '299.00']],
        ], $overrides);
    }

    private function reversal(array $overrides = []): array
    {
        return array_merge([
            'event_id'        => (string) Str::uuid(),
            'event_type'      => 'partner_purchase.reversed',
            'source'          => 'starpoint',
            'order_number'    => 'SP2627000123',
            'return_number'   => 'RT2627000009',
            'mobile'          => '9876543210',
            'reversed_amount' => '299.00',
            'reversed_at'     => '2026-12-26T10:00:00+05:30',
        ], $overrides);
    }

    private function fund(string $amount): void
    {
        app(\App\Services\PartnerWallet::class)->recharge((int) $this->starpoint->id, $amount, 'TEST', null, 1);
    }

    // ----- signature ---------------------------------------------------------

    public function test_signature_failures_are_401_bad_signature(): void
    {
        $path = '/api/v1/link/members/9876543210';

        $this->signedGet($path)->assertStatus(200);
        $this->signedGet($path, ['X-Link-Signature' => str_repeat('0', 64)])->assertStatus(401)->assertJsonPath('code', 'bad_signature');
        $this->signedGet($path, ['X-Link-Signature' => ''])->assertStatus(401)->assertJsonPath('code', 'bad_signature');
        $this->signedGet($path, ['X-Link-Key' => 'starpoint'])->assertStatus(401)->assertJsonPath('code', 'bad_signature');
        // Margins of a few seconds either side of the 300 s window, so a clock
        // tick between signing and checking cannot flip the result.
        $this->signedGet($path, $this->sign('GET', $path, '', time() - 305))->assertStatus(401)->assertJsonPath('code', 'bad_signature');
        $this->signedGet($path, $this->sign('GET', $path, '', time() + 305))->assertStatus(401);
        $this->signedGet($path, $this->sign('GET', $path, '', time() - 290))->assertStatus(200);
        $this->signedGet($path, $this->sign('GET', $path, '', null, 'another-secret-0123456789abcdef0123456789'))->assertStatus(401);
        // signed for a different path (query string is part of what is signed)
        $this->signedGet($path . '?x=1', $this->sign('GET', $path, ''))->assertStatus(401);
        $this->call('GET', $path, [], [], [], ['HTTP_ACCEPT' => 'application/json'])->assertStatus(401);

        // a tampered body fails even with valid headers for the original
        $payload = $this->purchase();
        $headers = $this->sign('POST', '/api/v1/link/partner-purchases', json_encode($payload));
        $tampered = json_encode(array_merge($payload, ['bill_amount' => '1.00']));
        $this->call('POST', '/api/v1/link/partner-purchases', [], [], [], $this->serverHeaders($headers + [
            'Idempotency-Key' => $payload['event_id'], 'Content-Type' => 'application/json', 'Accept' => 'application/json',
        ]), $tampered)->assertStatus(401)->assertJsonPath('code', 'bad_signature');
        $this->assertSame(0, ContinuityPurchase::count());
    }

    public function test_no_secret_configured_refuses_everything(): void
    {
        config(['services.link.keys' => ['hub' => null]]);
        $this->signedGet('/api/v1/link/members/9876543210')->assertStatus(401)->assertJsonPath('code', 'bad_signature');
    }

    // ----- members -----------------------------------------------------------

    public function test_member_lookup_returns_only_is_member(): void
    {
        $this->signedGet('/api/v1/link/members/9876543210')->assertStatus(200)->assertExactJson(['success' => true, 'data' => ['is_member' => true]]);
        $this->signedGet('/api/v1/link/members/919876543210')->assertExactJson(['success' => true, 'data' => ['is_member' => true]]);
        $this->signedGet('/api/v1/link/members/9000000000')->assertExactJson(['success' => true, 'data' => ['is_member' => false]]);

        $this->member(['mobile' => '9111111111', 'is_active' => 0]);
        $this->member(['mobile' => '9222222222', 'is_deleted' => 1]);
        $this->makeUser(0, ['mobile' => '9333333333']); // an admin is not a member
        foreach (['9111111111', '9222222222', '9333333333'] as $m) {
            $this->signedGet('/api/v1/link/members/' . $m)->assertExactJson(['success' => true, 'data' => ['is_member' => false]]);
        }
    }

    // ----- purchases ---------------------------------------------------------

    public function test_purchase_is_recorded_approved_with_the_contract_body(): void
    {
        $this->fund('1000.00');
        $payload = $this->purchase();

        $res = $this->signedPost('/api/v1/link/partner-purchases', $payload)->assertStatus(201);
        $res->assertExactJson(['success' => true, 'data' => [
            'outcome' => 'recorded', 'purchase_ref' => 'CP000001',
            'commission_pct' => '5.00', 'commission_amount' => '74.95', 'wallet_balance_after' => '925.05',
        ]]);

        $purchase = ContinuityPurchase::sole();
        $this->assertSame(ContinuityPurchase::STATUS_APPROVED, (int) $purchase->status);
        $this->assertSame('system', $purchase->decided_by);
        $this->assertSame('starpoint', $purchase->source);
        $this->assertSame('SP2627000123', $purchase->external_ref);
        $this->assertSame('2026-12-24', date('Y-m-d', strtotime((string) $purchase->purchase_date)));
        $this->assertSame('925.05', $this->balanceOf($this->starpoint));
        $this->assertSame(1, PartnerWalletTransaction::where('type', 'commission_debit')->count());
        $this->assertLedgerReconciles($this->starpoint);
    }

    public function test_not_a_member(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase(['mobile' => '9000000000']))
            ->assertStatus(200)->assertExactJson(['success' => true, 'data' => ['outcome' => 'not_member']]);
        $this->assertSame(0, ContinuityPurchase::count());
        $this->assertSame('1000.00', $this->balanceOf($this->starpoint));
    }

    public function test_replay_returns_the_original_body_with_200_and_moves_no_money(): void
    {
        $this->fund('1000.00');
        $payload = $this->purchase();
        $first = $this->signedPost('/api/v1/link/partner-purchases', $payload)->assertStatus(201);

        $replay = $this->signedPost('/api/v1/link/partner-purchases', $payload)->assertStatus(200);
        $this->assertSame($first->getContent(), $replay->getContent());
        $this->assertSame(1, ContinuityPurchase::count());
        $this->assertSame(1, PartnerWalletTransaction::where('type', 'commission_debit')->count());
        $this->assertSame('925.05', $this->balanceOf($this->starpoint));
    }

    public function test_same_key_different_body_is_an_idempotency_conflict(): void
    {
        $this->fund('1000.00');
        $payload = $this->purchase();
        $this->signedPost('/api/v1/link/partner-purchases', $payload)->assertStatus(201);
        $this->signedPost('/api/v1/link/partner-purchases', array_merge($payload, ['bill_amount' => '2000.00']))
            ->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
        $this->assertSame('925.05', $this->balanceOf($this->starpoint));
    }

    public function test_same_order_under_a_new_event_is_409_duplicate_with_the_original_data(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(201);
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'code' => 'duplicate', 'message' => 'Order already recorded', 'data' => [
                'outcome' => 'recorded', 'purchase_ref' => 'CP000001', 'commission_amount' => '74.95',
            ]]);
        $this->assertSame(1, ContinuityPurchase::count());
        $this->assertSame('925.05', $this->balanceOf($this->starpoint));
    }

    public function test_insufficient_balance_is_422_writes_nothing_and_a_retry_after_recharge_succeeds(): void
    {
        $this->fund('50.00');
        $payload = $this->purchase();

        $this->signedPost('/api/v1/link/partner-purchases', $payload)
            ->assertStatus(422)
            ->assertExactJson(['success' => false, 'code' => 'insufficient_balance', 'message' => 'Partner wallet balance 50.00 is below commission 74.95']);
        $this->assertSame(0, ContinuityPurchase::count());
        $this->assertSame(0, LinkEvent::count()); // not stored, so the retry is evaluated afresh
        $this->assertSame('50.00', $this->balanceOf($this->starpoint));
        $this->assertSame(1, PartnerWalletTransaction::count()); // only the recharge

        $this->fund('950.00');
        $this->signedPost('/api/v1/link/partner-purchases', $payload)->assertStatus(201)->assertJsonPath('data.wallet_balance_after', '925.05');
        $this->assertLedgerReconciles($this->starpoint);
    }

    public function test_purchase_validation(): void
    {
        $this->fund('1000.00');
        foreach (['1499.005', '-1499.00', '0.00', 'abc'] as $bad) {
            $this->signedPost('/api/v1/link/partner-purchases', $this->purchase(['bill_amount' => $bad]))
                ->assertStatus(422)->assertJsonPath('code', 'validation');
        }
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase(['source' => 'unknown']))
            ->assertStatus(422)->assertJsonPath('code', 'partner_not_found');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase(['mobile' => 'Ravi9876543210']))
            ->assertStatus(422)->assertJsonPath('code', 'validation');
        $payload = $this->purchase();
        $this->signedPost('/api/v1/link/partner-purchases', $payload, ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(422)->assertJsonPath('code', 'validation'); // header must equal event_id
        $this->signedPost('/api/v1/link/partner-purchases', $payload, ['Idempotency-Key' => ''])
            ->assertStatus(422);

        $this->starpoint->forceFill(['is_active' => 0])->save();
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(422)->assertJsonPath('code', 'partner_not_found');

        $this->assertSame(0, ContinuityPurchase::count());
        $this->assertSame('1000.00', $this->balanceOf($this->starpoint));
    }

    // ----- reversals ---------------------------------------------------------

    public function test_reversal_credits_the_proportional_commission(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(201);

        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal())
            ->assertStatus(200)
            ->assertExactJson(['success' => true, 'data' => [
                'outcome' => 'reversed', 'purchase_ref' => 'CP000001',
                'commission_reversed' => '14.95', 'wallet_balance_after' => '940.00',
            ]]);
        $this->assertSame('940.00', $this->balanceOf($this->starpoint));
        $this->assertSame('14.95', Money::of(ContinuityPurchase::sole()->commission_reversed));
        $this->assertLedgerReconciles($this->starpoint);
    }

    public function test_reversal_is_idempotent_per_event_and_per_return_number(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(201);
        $rev = $this->reversal();

        $first = $this->signedPost('/api/v1/link/partner-purchases/reversals', $rev)->assertStatus(200);
        $this->assertSame($first->getContent(), $this->signedPost('/api/v1/link/partner-purchases/reversals', $rev)->assertStatus(200)->getContent());
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal())
            ->assertStatus(409)
            ->assertJsonPath('code', 'duplicate')
            ->assertJsonPath('data.commission_reversed', '14.95');

        $this->assertSame('940.00', $this->balanceOf($this->starpoint));
        $this->assertSame(1, PartnerWalletTransaction::where('type', 'commission_reversal')->count());
    }

    public function test_reversals_can_never_exceed_the_commission(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(201); // commission 74.95

        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal(['return_number' => 'RT1', 'reversed_amount' => '1000.00']))
            ->assertStatus(200)->assertJsonPath('data.commission_reversed', '50.00');
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal(['return_number' => 'RT2', 'reversed_amount' => '1000.00']))
            ->assertStatus(200)->assertJsonPath('data.commission_reversed', '24.95'); // capped: 50.00 wanted
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal(['return_number' => 'RT3', 'reversed_amount' => '499.00']))
            ->assertStatus(200)->assertJsonPath('data.commission_reversed', '0.00')->assertJsonPath('data.wallet_balance_after', '1000.00');

        $purchase = ContinuityPurchase::sole();
        $this->assertSame('74.95', Money::of($purchase->commission_reversed));
        $this->assertSame(Money::of($purchase->commission_amount), Money::of($purchase->commission_reversed));
        $this->assertSame('1000.00', $this->balanceOf($this->starpoint));
        $this->assertSame(2, PartnerWalletTransaction::where('type', 'commission_reversal')->count());
        $this->assertLedgerReconciles($this->starpoint);
    }

    public function test_reversal_errors(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal())
            ->assertStatus(422)->assertJsonPath('code', 'not_found');

        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(201);
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal(['reversed_amount' => '1499.01']))
            ->assertStatus(422)->assertJsonPath('code', 'reversed_amount_exceeds_bill');
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal(['reversed_amount' => '-10.00']))
            ->assertStatus(422)->assertJsonPath('code', 'validation');
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal(['reversed_amount' => '10.001']))
            ->assertStatus(422)->assertJsonPath('code', 'validation');
        $this->assertSame('925.05', $this->balanceOf($this->starpoint));
    }

    public function test_partner_sees_link_purchases_and_debits_in_its_portal(): void
    {
        $this->fund('1000.00');
        $this->signedPost('/api/v1/link/partner-purchases', $this->purchase())->assertStatus(201);
        $this->signedPost('/api/v1/link/partner-purchases/reversals', $this->reversal())->assertStatus(200);

        $token = $this->partnerLogin($this->starpoint);
        $this->getJson('/api/v1/partner/wallet-transactions?search_param=' . urlencode(json_encode(['type' => 'commission_debit'])), $this->bearer($token))
            ->assertJsonPath('pageInfo.total_records', 1)
            ->assertJsonPath('data.0.purchase.purchase_ref', 'CP000001')
            ->assertJsonPath('data.0.user.mobile', '98******10')
            ->assertJsonPath('wallet_balance', '940.00');
        $this->getJson('/api/v1/partner/continuity-purchases', $this->bearer($token))
            ->assertJsonPath('data.0.source', 'starpoint')->assertJsonPath('data.0.commission_reversed', '14.95');
    }
}

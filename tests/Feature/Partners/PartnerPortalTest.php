<?php

namespace Tests\Feature\Partners;

use App\Models\Partner;
use App\Models\PartnerProduct;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Partner portal: auth, single session, own products, isolation. */
class PartnerPortalTest extends PartnersTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
    }

    private function product(array $overrides = []): array
    {
        return array_merge([
            'name'       => 'Atta',
            'mrp'        => '320.00',
            'sale_price' => '299',
            'uom'        => 'kg',
            'quantity'   => '5',
            'images'     => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.png')],
        ], $overrides);
    }

    public function test_login_stores_the_jti_and_a_second_login_ends_the_first_session(): void
    {
        $partner = $this->makePartner();
        $first = $this->partnerLogin($partner);
        $this->assertNotNull(Partner::find($partner->id)->remember_token);
        $this->getJson('/api/v1/partner/me', $this->bearer($first))->assertStatus(200)->assertJsonPath('data.partner_code', $partner->partner_code);

        $second = $this->partnerLogin($partner);
        $this->getJson('/api/v1/partner/me', $this->bearer($first))->assertStatus(401)->assertJsonPath('code', 'session_expired');
        $this->getJson('/api/v1/partner/me', $this->bearer($second))->assertStatus(200);

        $this->postJson('/api/v1/partner/logout', [], $this->bearer($second))->assertStatus(200);
        $this->getJson('/api/v1/partner/me', $this->bearer($second))->assertStatus(401);
    }

    public function test_bad_credentials_and_inactive_partners_cannot_log_in(): void
    {
        $partner = $this->makePartner();
        $this->postJson('/api/v1/partner/auth/login', ['username' => $partner->username, 'password' => 'wrong'])
            ->assertStatus(400)->assertJsonPath('code', 'invalid_credentials');
        $this->postJson('/api/v1/partner/auth/login', ['username' => 'nobody', 'password' => 'partnerpass'])
            ->assertStatus(400)->assertJsonPath('code', 'invalid_credentials');

        $inactive = $this->makePartner(['is_active' => 0]);
        $this->postJson('/api/v1/partner/auth/login', ['username' => $inactive->username, 'password' => 'partnerpass'])->assertStatus(400);
    }

    public function test_user_and_admin_tokens_are_refused_by_the_partner_guard(): void
    {
        $this->makePartner(); // partner id 1
        $member = $this->member(); // user id 1: same `sub` as the partner
        $this->getJson('/api/v1/partner/me', $this->bearer($this->tokenFor($member)))->assertStatus(401)->assertJsonPath('code', 'unauthorized');
        $this->getJson('/api/v1/partner/me', $this->bearer($this->tokenFor($this->superAdmin())))->assertStatus(401);
        $this->getJson('/api/v1/partner/me')->assertStatus(401);
    }

    public function test_partner_token_cannot_reach_user_app_routes(): void
    {
        $this->member(); // user id 1
        $partner = $this->makePartner(); // partner id 1
        $this->getJson('/api/v1/continuity-purchases', $this->bearer($this->partnerLogin($partner)))->assertStatus(401);
        $this->getJson('/api/v1/partner-products', $this->bearer($this->partnerLogin($partner)))->assertStatus(401);
    }

    public function test_change_password_needs_the_current_one(): void
    {
        $partner = $this->makePartner();
        $token = $this->partnerLogin($partner);
        $this->patchJson('/api/v1/partner/changepassword', ['current_password' => 'nope', 'new_password' => 'Another123'], $this->bearer($token))
            ->assertStatus(400);
        $this->patchJson('/api/v1/partner/changepassword', ['current_password' => 'partnerpass', 'new_password' => 'short'], $this->bearer($token))
            ->assertStatus(422);
        $this->patchJson('/api/v1/partner/changepassword', ['current_password' => 'partnerpass', 'new_password' => 'Another123'], $this->bearer($token))
            ->assertStatus(200);
        $this->partnerLogin(Partner::find($partner->id), 'Another123');
    }

    public function test_partner_product_crud(): void
    {
        $partner = $this->makePartner();
        $token = $this->partnerLogin($partner);

        $res = $this->post('/api/v1/partner/products', $this->product(), $this->bearer($token))->assertStatus(200)
            ->assertJsonPath('data.sale_price', '299.00')
            ->assertJsonPath('data.pack_label', '5 kg');
        $id = $res->json('data.id');
        $images = $res->json('data.images');
        $this->assertCount(2, $images);
        Storage::disk('public')->assertExists($images);

        // keep one image, add one, change the price
        $this->post('/api/v1/partner/products/' . $id, $this->product([
            'sale_price' => '310.50', 'keep_images' => [$images[0]], 'images' => [UploadedFile::fake()->image('c.webp')],
        ]), $this->bearer($token))->assertStatus(200)->assertJsonPath('data.sale_price', '310.50');
        $updated = PartnerProduct::find($id)->images;
        $this->assertCount(2, $updated);
        $this->assertSame($images[0], $updated[0]);
        Storage::disk('public')->assertMissing($images[1]);

        $this->getJson('/api/v1/partner/products', $this->bearer($token))->assertStatus(200)->assertJsonPath('pageInfo.total_records', 1);
        $this->patchJson('/api/v1/partner/products/status-update', ['id' => $id, 'is_active' => 0], $this->bearer($token))->assertStatus(200);
        $this->deleteJson('/api/v1/partner/products/' . $id, [], $this->bearer($token))->assertStatus(200);
        $this->getJson('/api/v1/partner/products/' . $id, $this->bearer($token))->assertStatus(404);
    }

    public function test_product_validation(): void
    {
        $token = $this->partnerLogin($this->makePartner());
        $this->post('/api/v1/partner/products', $this->product(['sale_price' => '320.01']), $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('sale_price');
        $this->post('/api/v1/partner/products', $this->product(['images' => []]), $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('images');
        $this->post('/api/v1/partner/products', $this->product(['uom' => 'tonnes']), $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('uom');
        $this->post('/api/v1/partner/products', $this->product(['quantity' => '0']), $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('quantity');
        $this->post('/api/v1/partner/products', $this->product(['mrp' => '-5']), $this->bearer($token))
            ->assertStatus(422)->assertJsonValidationErrors('mrp');
        $this->post('/api/v1/partner/products', $this->product(['images' => [UploadedFile::fake()->create('x.php', 10, 'text/x-php')]]), $this->bearer($token))
            ->assertStatus(422);
        $this->assertSame(0, PartnerProduct::count());
    }

    public function test_a_partner_cannot_see_or_touch_another_partners_products(): void
    {
        $a = $this->makePartner();
        $b = $this->makePartner();
        $id = $this->post('/api/v1/partner/products', $this->product(), $this->bearer($this->partnerLogin($a)))->json('data.id');

        $tokenB = $this->partnerLogin($b);
        $this->getJson('/api/v1/partner/products/' . $id, $this->bearer($tokenB))->assertStatus(404);
        $this->post('/api/v1/partner/products/' . $id, $this->product(['name' => 'Hijack']), $this->bearer($tokenB))->assertStatus(404);
        $this->deleteJson('/api/v1/partner/products/' . $id, [], $this->bearer($tokenB))->assertStatus(404);
        $this->patchJson('/api/v1/partner/products/status-update', ['id' => $id, 'is_active' => 0], $this->bearer($tokenB))->assertStatus(400);
        $this->getJson('/api/v1/partner/products', $this->bearer($tokenB))->assertJsonPath('pageInfo.total_records', 0);
        $this->assertSame('Atta', PartnerProduct::find($id)->name);
        $this->assertSame(0, (int) PartnerProduct::find($id)->is_deleted);
    }

    public function test_members_see_only_active_partners_products_and_can_search_by_partner_name(): void
    {
        $shown = $this->makePartner(['company_name' => 'Fresh Mart']);
        $hidden = $this->makePartner(['company_name' => 'Closed Store', 'is_active' => 0]);
        foreach ([$shown, $hidden] as $p) {
            $product = new PartnerProduct();
            $product->forceFill(['partner_id' => $p->id, 'name' => 'Rice ' . $p->id, 'images' => [], 'mrp' => '100.00',
                'sale_price' => '90.00', 'uom' => 'kg', 'quantity' => '1', 'is_active' => 1, 'is_deleted' => 0])->save();
        }

        $token = $this->tokenFor($this->member());
        $this->getJson('/api/v1/partner-products', $this->bearer($token))->assertStatus(200)
            ->assertJsonPath('pageInfo.total_records', 1)
            ->assertJsonPath('data.0.partner.company_name', 'Fresh Mart');
        $this->getJson('/api/v1/partner-products?search=fresh', $this->bearer($token))->assertJsonPath('pageInfo.total_records', 1);
        $this->getJson('/api/v1/partner-products?search=Rice', $this->bearer($token))->assertJsonPath('pageInfo.total_records', 1);
        $this->getJson('/api/v1/partner-products?search=Closed', $this->bearer($token))->assertJsonPath('pageInfo.total_records', 0);
    }
}

<?php

namespace Tests\Feature\Partners;

use App\Models\ContinuityPurchase;
use App\Models\Partner;
use App\Models\PartnerWalletTransaction;
use App\Models\User;
use App\Services\Money;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Shared schema + actors for the Partners module tests.
 *
 * The project's full migration set is MySQL-only, so (like the Payments
 * tests) only the tables this module touches are built: a minimal users
 * table, then the module's REAL migrations. Tables are dropped first, so the
 * same tests also run against a MySQL database:
 *
 *   DB_CONNECTION=mysql DB_DATABASE=star_partners_test php artisan test tests/Feature/Partners
 *
 * Requests go through the real middleware stack with real JWTs, so guard
 * isolation and the single-session jti check are exercised for real.
 */
abstract class PartnersTestCase extends TestCase
{
    protected const MIGRATIONS = [
        '2026_12_25_000001_add_partners_permission_to_users.php',
        '2026_12_25_000002_create_partners_table.php',
        '2026_12_25_000003_create_partner_products_table.php',
        '2026_12_25_000004_create_continuity_purchases_table.php',
        '2026_12_25_000005_create_partner_wallet_transactions_table.php',
        '2026_12_25_000006_create_link_events_table.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::disableForeignKeyConstraints();
        foreach (['link_events', 'partner_wallet_transactions', 'continuity_purchases', 'partner_products', 'partners', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::enableForeignKeyConstraints();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            foreach (['username', 'customer_id', 'first_name', 'last_name', 'email', 'mobile', 'password', 'remember_token'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['role', 'is_active', 'is_deleted', 'can_withdraw_requests'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->timestamps();
        });
        foreach (self::MIGRATIONS as $file) {
            (require database_path('migrations/' . $file))->up();
        }

        // Keep the cron-less promoter sweep (terminate middleware) from
        // touching tables this test does not build.
        Cache::put('promoter_maint_sweep_at', 1, 3600);
    }

    // ----- actors ----------------------------------------------------------

    protected function makeUser(int $role, array $overrides = []): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(array_merge([
            'username'    => 'u' . $n,
            'customer_id' => 'STARUP' . str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'first_name'  => 'First' . $n,
            'last_name'   => 'Last',
            'mobile'      => '98765' . str_pad((string) $n, 5, '0', STR_PAD_LEFT),
            'password'    => Hash::make('secret123'),
            'role'        => $role,
            'is_active'   => 1,
            'is_deleted'  => 0,
        ], $overrides));
    }

    protected function superAdmin(): User
    {
        return $this->makeUser(User::ROLE_SUPER_ADMIN);
    }

    protected function subAdmin(bool $canPartners): User
    {
        return $this->makeUser(User::ROLE_SUB_ADMIN, ['can_partners' => $canPartners ? 1 : 0]);
    }

    protected function member(array $overrides = []): User
    {
        return $this->makeUser(User::ROLE_USER, $overrides);
    }

    protected function makePartner(array $overrides = []): Partner
    {
        static $n = 0;
        $n++;
        $partner = new Partner();
        foreach (array_merge([
            'company_name'   => 'Store ' . $n,
            'mobile'         => '90000' . str_pad((string) $n, 5, '0', STR_PAD_LEFT),
            'address_line1'  => '1 Main Road',
            'city'           => 'Ambur',
            'state'          => 'Tamil Nadu',
            'pincode'        => '635802',
            'commission_pct' => '5.00',
            'mode'           => Partner::MODE_MANUAL,
            'link_code'      => null,
            'username'       => 'store' . $n,
            'password'       => Hash::make('partnerpass'),
            'wallet_balance' => '0.00',
            'is_active'      => 1,
            'is_deleted'     => 0,
        ], $overrides) as $k => $v) {
            $partner->{$k} = $v;
        }
        $partner->save();
        $partner->partner_code = Partner::codeFor($partner->id);
        $partner->save();

        return $partner;
    }

    protected function starpoint(array $overrides = []): Partner
    {
        return $this->makePartner(array_merge([
            'company_name' => 'Starpoint',
            'mode'         => Partner::MODE_AUTO,
            'link_code'    => Partner::LINK_STARPOINT,
            'username'     => 'starpoint',
        ], $overrides));
    }

    /** A pending app purchase (bypassing the upload endpoint). */
    protected function pendingPurchase(Partner $partner, User $user, string $amount): ContinuityPurchase
    {
        $p = new ContinuityPurchase();
        $p->partner_id = $partner->id;
        $p->user_id = $user->id;
        $p->amount = $amount;
        $p->purchase_date = now()->toDateString();
        $p->bill_images = ['continuity-bills/x.jpg'];
        $p->source = ContinuityPurchase::SOURCE_APP;
        $p->status = ContinuityPurchase::STATUS_PENDING;
        $p->commission_reversed = '0.00';
        $p->save();
        $p->purchase_ref = ContinuityPurchase::refFor($p->id);
        $p->save();

        return $p;
    }

    // ----- tokens ----------------------------------------------------------

    /** Log a user in the way JwtAuthController does: token + jti in remember_token. */
    protected function tokenFor(User $user): string
    {
        $token = JWTAuth::fromUser($user);
        $user->forceFill(['remember_token' => JWTAuth::setToken($token)->getPayload()->get('jti')])->save();

        return $token;
    }

    protected function partnerLogin(Partner $partner, string $password = 'partnerpass'): string
    {
        $this->fresh();
        $res = $this->postJson('/api/v1/partner/auth/login', ['username' => $partner->username, 'password' => $password]);
        $res->assertStatus(200);

        return $res->json('data.access_token');
    }

    /** Headers for a bearer token; forgets guard state between requests. */
    protected function bearer(string $token): array
    {
        $this->fresh();

        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    }

    protected function fresh(): void
    {
        $this->app['auth']->forgetGuards();
        JWTAuth::unsetToken();
    }

    // ----- money assertions -------------------------------------------------

    protected function balanceOf(Partner $partner): string
    {
        return Money::of(Partner::find($partner->id)->wallet_balance);
    }

    /**
     * The ledger must replay to the stored balance: credits - debits equals
     * wallet_balance, and the last row's balance_after equals it too.
     */
    protected function assertLedgerReconciles(Partner $partner): void
    {
        $balance = '0.00';
        $rows = PartnerWalletTransaction::where('partner_id', $partner->id)->orderBy('id')->get();
        foreach ($rows as $row) {
            $balance = $row->direction === PartnerWalletTransaction::DIRECTION_CREDIT
                ? Money::add($balance, Money::of($row->amount))
                : Money::sub($balance, Money::of($row->amount));
            $this->assertSame($balance, Money::of($row->balance_after), 'balance_after drifted at txn ' . $row->id);
        }
        $this->assertSame($balance, $this->balanceOf($partner), 'ledger does not replay to wallet_balance');
    }
}

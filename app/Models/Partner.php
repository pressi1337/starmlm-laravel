<?php

namespace App\Models;

use App\Services\Money;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tymon\JWTAuth\Contracts\JWTSubject;

/**
 * A partner store (or Starpoint itself) — see the create_partners_table
 * migration for the money rules.
 *
 * Authenticatable + JWTSubject so the partner portal can issue its own JWT
 * (guard `partnerjwt`). jwt.lock_subject is on, so the token carries
 * prv = sha1(App\Models\Partner) and PartnerJwtMiddleware refuses any token
 * minted for a User, and vice versa a partner token never matches a user's
 * remember_token.
 *
 * wallet_balance is NOT fillable and must only ever change through
 * App\Services\PartnerWallet.
 */
class Partner extends Authenticatable implements JWTSubject
{
    public const MODE_MANUAL = 'manual';
    public const MODE_AUTO = 'auto';
    public const MODES = [self::MODE_MANUAL, self::MODE_AUTO];

    /** The link_code of SUW's own partner, Starpoint. */
    public const LINK_STARPOINT = 'starpoint';

    protected $fillable = [
        'company_name',
        'contact_person',
        'mobile',
        'email',
        'address_line1',
        'address_line2',
        'city',
        'state',
        'pincode',
        'gstin',
        'logo',
        'commission_pct',
        'mode',
        'link_code',
        'username',
        'is_active',
        'is_deleted',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'is_active' => 'integer',
        'is_deleted' => 'integer',
    ];

    /** PTR0001, PTR0002 ... derived from the id, never reused. */
    public static function codeFor(int $id): string
    {
        return 'PTR' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    }

    /** The live, active partner a link `source` maps to (contract §4). */
    public static function forLinkSource(string $source): ?self
    {
        return self::where('link_code', $source)
            ->where('mode', self::MODE_AUTO)
            ->where('is_deleted', 0)
            ->where('is_active', 1)
            ->first();
    }

    public function walletBalance(): string
    {
        return Money::of($this->wallet_balance);
    }

    public function commissionPct(): string
    {
        return Money::of($this->commission_pct);
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [
            'id'       => $this->id,
            'username' => $this->username,
            'type'     => 'partner',
        ];
    }

    public function products()
    {
        return $this->hasMany(PartnerProduct::class, 'partner_id');
    }
}

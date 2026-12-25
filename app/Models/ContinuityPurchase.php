<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A member's purchase from a partner — see the create migration.
 * Status moves pending -> approved | rejected exactly once.
 */
class ContinuityPurchase extends Model
{
    public const STATUS_PENDING = 0;
    public const STATUS_APPROVED = 1;
    public const STATUS_REJECTED = 2;

    public const STATUS_LABELS = [
        self::STATUS_PENDING  => 'pending',
        self::STATUS_APPROVED => 'approved',
        self::STATUS_REJECTED => 'rejected',
    ];

    public const SOURCE_APP = 'app';
    public const SOURCE_STARPOINT = 'starpoint';

    public const DECIDED_BY_PARTNER = 'partner';
    public const DECIDED_BY_SYSTEM = 'system';

    public const MAX_BILL_IMAGES = 5;

    /** Private-disk folder for bill photos (never publicly reachable). */
    public const BILL_DIR = 'continuity-bills';

    protected $casts = [
        'bill_images' => 'array',
        'meta' => 'array',
        'status' => 'integer',
        'is_active' => 'integer',
        'is_deleted' => 'integer',
        'decided_at' => 'datetime',
    ];

    /** CP000001 ... derived from the id. */
    public static function refFor(int $id): string
    {
        return 'CP' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Accepts a status as its int (0/1/2) or its label (pending/approved/
     * rejected); returns null for anything else.
     */
    public static function parseStatus($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value) && isset(self::STATUS_LABELS[(int) $value])) {
            return (int) $value;
        }
        $found = array_search(strtolower((string) $value), self::STATUS_LABELS, true);

        return $found === false ? null : (int) $found;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[(int) $this->status] ?? 'pending';
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

<?php

namespace App\Traits;

use App\Models\ContinuityPurchase;
use App\Models\Partner;
use App\Models\PartnerProduct;
use App\Models\PartnerWalletTransaction;
use App\Services\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Shared list plumbing and row shapes for the Partners module, so the admin,
 * partner-portal and user-app screens page, sort, filter and present the
 * same records the same way (the standard list contract in CLAUDE.md).
 *
 * Amounts are always 2-decimal strings.
 */
trait PartnerListing
{
    use HandlesJson;

    /** [page_size, page_number]; page_size 0 disables paging. */
    protected function paging(Request $request): array
    {
        return [max(0, (int) $request->query('page_size', 10)), max(1, (int) $request->query('page_number', 1))];
    }

    /** [column, direction] validated against $sortable. */
    protected function sorting(Request $request, array $sortable, string $default = 'id'): array
    {
        $column = (string) $request->query('sort_column', $request->query('sortBy', $default));
        if (!in_array($column, $sortable, true)) {
            $column = $default;
        }
        $direction = strtoupper((string) $request->query('sort_direction', $request->query('sortDir', 'DESC'))) === 'ASC' ? 'ASC' : 'DESC';

        return [$column, $direction];
    }

    protected function searchParams(Request $request): array
    {
        $params = $this->safeJsonDecode($request->query('search_param', '{}'));

        return is_array($params) ? $params : [];
    }

    /** fromdate / todate (Y-m-d) on a date or datetime column. */
    protected function applyDateRange(Builder $query, array $params, string $column, bool $isDateColumn = false): void
    {
        $from = $this->validDate($params['fromdate'] ?? null);
        $to = $this->validDate($params['todate'] ?? null);
        $fromValue = $isDateColumn ? $from : ($from ? $from . ' 00:00:00' : null);
        $toValue = $isDateColumn ? $to : ($to ? $to . ' 23:59:59' : null);

        if ($fromValue && $toValue) {
            $query->whereBetween($column, [$fromValue, $toValue]);
        } elseif ($fromValue) {
            $query->where($column, '>=', $fromValue);
        } elseif ($toValue) {
            $query->where($column, '<=', $toValue);
        }
    }

    private function validDate($value): ?string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }

    /** Run the paged query and wrap it in the standard envelope. */
    protected function listResponse(Builder $query, Request $request, string $sortColumn, string $sortDirection, callable $present, array $extra = [])
    {
        [$pageSize, $pageNumber] = $this->paging($request);
        $total = (clone $query)->count();

        $rows = $query->orderBy($sortColumn, $sortDirection)
            ->orderBy('id', $sortDirection)
            ->when($pageSize > 0, fn ($q) => $q->skip(($pageNumber - 1) * $pageSize)->take($pageSize))
            ->get();

        return response()->json(array_merge([
            'success'  => true,
            'message'  => 'Success',
            'data'     => $rows->map($present)->values(),
            'pageInfo' => [
                'page_size'     => $pageSize,
                'page_number'   => $pageNumber,
                'total_pages'   => $pageSize > 0 ? (int) ceil($total / $pageSize) : 1,
                'total_records' => $total,
            ],
        ], $extra), 200);
    }

    // ----- row shapes ------------------------------------------------------

    protected static function maskMobile(?string $mobile): ?string
    {
        if ($mobile === null || strlen($mobile) < 4) {
            return $mobile;
        }

        return substr($mobile, 0, 2) . str_repeat('*', strlen($mobile) - 4) . substr($mobile, -2);
    }

    protected static function formatted($value): string
    {
        return $value ? date('d-m-Y h:i A', strtotime((string) $value)) : '-';
    }

    protected static function publicUrl(?string $path): ?string
    {
        return $path ? url('storage/' . ltrim($path, '/')) : null;
    }

    /** Logo is a chunked-upload stored_filename in uploads/final. */
    protected static function logoUrl(?string $logo): ?string
    {
        return $logo ? self::publicUrl('uploads/final/' . $logo) : null;
    }

    protected static function partnerBrief(?Partner $p): ?array
    {
        return $p ? [
            'id'           => (int) $p->id,
            'partner_code' => $p->partner_code,
            'company_name' => $p->company_name,
            'city'         => $p->city,
            'mode'         => $p->mode,
            'logo_url'     => self::logoUrl($p->logo),
        ] : null;
    }

    /** Full partner row for the admin master (never the password or jti). */
    protected static function presentPartner(Partner $p): array
    {
        return [
            'id'             => (int) $p->id,
            'partner_code'   => $p->partner_code,
            'company_name'   => $p->company_name,
            'contact_person' => $p->contact_person,
            'mobile'         => $p->mobile,
            'email'          => $p->email,
            'address_line1'  => $p->address_line1,
            'address_line2'  => $p->address_line2,
            'city'           => $p->city,
            'state'          => $p->state,
            'pincode'        => $p->pincode,
            'gstin'          => $p->gstin,
            'logo'           => $p->logo,
            'logo_url'       => self::logoUrl($p->logo),
            'commission_pct' => $p->commissionPct(),
            'mode'           => $p->mode,
            'link_code'      => $p->link_code,
            'username'       => $p->username,
            'wallet_balance' => $p->walletBalance(),
            'is_active'      => (int) $p->is_active,
            'created_at_formatted' => self::formatted($p->created_at),
            'updated_at_formatted' => self::formatted($p->updated_at),
        ];
    }

    protected static function presentProduct(PartnerProduct $product, bool $withPartner = false): array
    {
        $images = is_array($product->images) ? $product->images : [];
        $qty = rtrim(rtrim(number_format((float) $product->quantity, 3, '.', ''), '0'), '.');
        $row = [
            'id'          => (int) $product->id,
            'partner_id'  => (int) $product->partner_id,
            'name'        => $product->name,
            'description' => $product->description,
            'images'      => array_values($images),
            'image_urls'  => array_values(array_map(fn ($i) => self::publicUrl($i), $images)),
            'mrp'         => Money::of($product->mrp),
            'sale_price'  => Money::of($product->sale_price),
            'uom'         => $product->uom,
            'quantity'    => $qty,
            'pack_label'  => $qty . ' ' . $product->uom,
            'is_active'   => (int) $product->is_active,
            'created_at_formatted' => self::formatted($product->created_at),
        ];
        if ($withPartner) {
            $row['partner'] = self::partnerBrief($product->partner);
        }

        return $row;
    }

    /**
     * $audience: 'user' (the buyer: no commission figures),
     * 'partner' (buyer name + masked mobile), 'admin' (everything).
     */
    protected static function presentPurchase(ContinuityPurchase $c, string $audience): array
    {
        $row = [
            'id'               => (int) $c->id,
            'purchase_ref'     => $c->purchase_ref,
            'partner'          => self::partnerBrief($c->partner),
            'amount'           => Money::of($c->amount),
            'purchase_date'    => $c->purchase_date ? date('Y-m-d', strtotime((string) $c->purchase_date)) : null,
            'status'           => (int) $c->status,
            'status_label'     => $c->statusLabel(),
            'source'           => $c->source,
            'rejection_reason' => $c->rejection_reason,
            'remarks'          => $c->remarks,
            'bill_count'       => is_array($c->bill_images) ? count($c->bill_images) : 0,
            'decided_at_formatted' => self::formatted($c->decided_at),
            'created_at_formatted' => self::formatted($c->created_at),
        ];

        if ($audience !== 'user') {
            $row['external_ref'] = $c->external_ref;
            $row['invoice_number'] = $c->invoice_number;
            $row['commission_pct'] = $c->commission_pct !== null ? Money::of($c->commission_pct) : null;
            $row['commission_amount'] = $c->commission_amount !== null ? Money::of($c->commission_amount) : null;
            $row['commission_reversed'] = Money::of($c->commission_reversed);
            $row['decided_by'] = $c->decided_by;
            $u = $c->user;
            $row['user'] = $u ? [
                'name'        => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'customer_id' => $u->customer_id,
                'mobile'      => $audience === 'admin' ? $u->mobile : self::maskMobile($u->mobile),
            ] + ($audience === 'admin' ? ['id' => (int) $u->id, 'username' => $u->username] : []) : null;
        }

        return $row;
    }

    protected static function presentTransaction(PartnerWalletTransaction $t, string $audience): array
    {
        $u = $t->user;
        $row = [
            'id'            => (int) $t->id,
            'partner'       => self::partnerBrief($t->partner),
            'type'          => $t->type,
            'direction'     => $t->direction,
            'amount'        => Money::of($t->amount),
            'balance_after' => Money::of($t->balance_after),
            'purchase'      => $t->purchase ? [
                'id'           => (int) $t->purchase->id,
                'purchase_ref' => $t->purchase->purchase_ref,
                'amount'       => Money::of($t->purchase->amount),
                'status_label' => $t->purchase->statusLabel(),
                'source'       => $t->purchase->source,
            ] : null,
            'user'          => $u ? [
                'name'        => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'customer_id' => $u->customer_id,
                'mobile'      => $audience === 'admin' ? $u->mobile : self::maskMobile($u->mobile),
            ] : null,
            'reference'     => $t->reference,
            'external_ref'  => $t->external_ref,
            'remarks'       => $t->remarks,
            'actor_type'    => $t->actor_type,
            'created_at'    => $t->created_at ? $t->created_at->toDateTimeString() : null,
            'created_at_formatted' => self::formatted($t->created_at),
        ];
        if ($audience === 'admin') {
            $row['created_by'] = $t->created_by ? (int) $t->created_by : null;
            $row['created_by_username'] = $t->creator->username ?? null;
        }

        return $row;
    }

    /** Stream one bill image of a purchase from the private disk. */
    protected function streamBill(ContinuityPurchase $purchase, $index)
    {
        $images = is_array($purchase->bill_images) ? array_values($purchase->bill_images) : [];
        $i = (int) $index;
        if (!ctype_digit((string) $index) || !isset($images[$i])) {
            return response()->json(['success' => false, 'message' => 'File not found'], 404);
        }
        $path = $images[$i];
        $disk = Storage::disk('local');
        if (!str_starts_with($path, ContinuityPurchase::BILL_DIR . '/') || !$disk->exists($path)) {
            return response()->json(['success' => false, 'message' => 'File is missing on the server'], 404);
        }

        return response()->file($disk->path($path), ['Content-Disposition' => 'inline; filename="bill-' . ($i + 1) . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"']);
    }

    /** Transaction filters shared by the admin and partner ledgers. */
    protected function applyTransactionFilters(Builder $query, array $params): void
    {
        if (!empty($params['partner_id'])) {
            $query->where('partner_id', (int) $params['partner_id']);
        }
        if (!empty($params['type']) && in_array($params['type'], PartnerWalletTransaction::TYPES, true)) {
            $query->where('type', $params['type']);
        }
        if (array_key_exists('status', $params) && ($status = ContinuityPurchase::parseStatus($params['status'])) !== null) {
            $query->whereHas('purchase', fn ($q) => $q->where('status', $status));
        }
        $this->applyDateRange($query, $params, 'created_at');
    }

    /** Purchase filters shared by the admin, partner and user lists. */
    protected function applyPurchaseFilters(Builder $query, array $params): void
    {
        if (!empty($params['partner_id'])) {
            $query->where('partner_id', (int) $params['partner_id']);
        }
        if (array_key_exists('status', $params) && ($status = ContinuityPurchase::parseStatus($params['status'])) !== null) {
            $query->where('status', $status);
        }
        if (!empty($params['source']) && in_array($params['source'], [ContinuityPurchase::SOURCE_APP, ContinuityPurchase::SOURCE_STARPOINT], true)) {
            $query->where('source', $params['source']);
        }
        $this->applyDateRange($query, $params, 'purchase_date', true);
    }

    protected function searchPurchaseUsers(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }
        $like = '%' . $search . '%';
        $query->where(function ($q) use ($like) {
            $q->where('purchase_ref', 'like', $like)
                ->orWhere('external_ref', 'like', $like)
                ->orWhereHas('user', function ($u) use ($like) {
                    $u->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('customer_id', 'like', $like)
                        ->orWhere('mobile', 'like', $like);
                });
        });
    }
}

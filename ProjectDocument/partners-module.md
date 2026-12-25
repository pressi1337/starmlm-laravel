# Partners module (StarUpWorld backend)

Branch: `ecomconnected`. Database: **StarUpWorld = MySQL** (`star`). Starpoint runs on Postgres and is a separate system; SUW never connects to it. Contract: `Starpoint/Starpoint-Laravel-Backend/ProjectDocument/07-integration-starupworld.md` (sections 1, 4 and 6).

Partners are external stores, plus Starpoint itself. A partner pre-pays a **wallet**. When an SUW member buys from a partner, SUW takes a **commission** (`bill amount x partner commission %`) out of that wallet.

- **Manual partners:** the member uploads the bill and the partner approves it.
- **Starpoint (mode `auto`, link_code `starpoint`):** purchases arrive already approved through the signed link hub.

---

## 1. Money rules (apply everywhere)

| Rule | How it is enforced |
|---|---|
| Amounts are strings with exactly 2 decimals (`"1499.00"`) in every response. | `App\Services\Money::of()` on output |
| Input amounts: positive, at most 2 decimals, at most 8 integer digits. `0`, negatives, `1.005`, `1e3`, `1,000` and `+10` are rejected (422). | `Money::isValidAmount()` |
| Commission % is 0-100 with at most 2 decimals. | `Money::isValidPct()` |
| `commission = round_half_up(amount x pct / 100, 2)`. Computed with bcmath only, never floats. `0.10 @ 5%` (0.005) becomes `0.01`. `53.50 @ 5%` (2.675) becomes `2.68`. | `Money::commission()` |
| `partners.wallet_balance` changes **only** inside `App\Services\PartnerWallet`. Every change runs in one DB transaction that first locks the partner row with `SELECT ... FOR UPDATE` and writes exactly one immutable ledger row whose `balance_after` is the new balance. | `PartnerWallet::write()` |
| Lock order is always partner first, then purchase, so operations cannot deadlock on each other. | `PartnerWallet` |
| A debit can never take the wallet below 0. | `PartnerWallet::write()` |
| Ledger rows are never updated or deleted; the model throws `LogicException` if anything tries. | `PartnerWalletTransaction::booted()` |
| Reconciliation: the sum of credits minus debits equals `wallet_balance`. | SQL in `phase3sqlchanges.txt`; asserted in every money test |

The race behaviour was verified on real MariaDB, with separate PHP processes released at the same instant:

- 8 approves + 4 rejects on one purchase gave exactly 1 approve, 11 `already_decided` and 1 debit.
- 8 link purchases for the same order gave 1 recorded and 7 `duplicate`.
- 10 concurrent recharges of 0.01 each produced a ledger 1000.01 ... 1000.10 with no lost update.
- 12 concurrent reversals were capped at the commission (74.95).
- 6 identical HTTP calls with the same `event_id` gave one 201 and five 200 replays with identical bodies.

---

## 2. Tables

The exact MySQL DDL is in `phase3sqlchanges.txt` (2026-12-25 blocks). Migrations: `database/migrations/2026_12_25_00000{1..6}_*`.

### 2.1 `users` (altered)

| Column | Type | Meaning |
|---|---|---|
| `can_partners` | tinyint(1) default 0 | Sub-admin permission `partners`. Grants full access to the Partners admin surface, which **moves money** (recharges). Super-admin always passes. |

### 2.2 `partners`

| Column | Type | Rules | Meaning |
|---|---|---|---|
| id | bigint PK | | |
| partner_code | varchar(20) unique | generated, never input | `PTR` + 4-digit id, e.g. `PTR0001` |
| company_name | varchar(190) | required | Store / company name |
| contact_person | varchar(150) | optional | |
| mobile | varchar(15) | required; `MobileNumber` (normalised, 10 digits) | Store phone |
| email | varchar(190) | optional, email | |
| address_line1 / address_line2 | varchar(255) | line1 required | |
| city / state | varchar(100) | required | |
| pincode | varchar(10) | required, 6 digits | |
| gstin | varchar(15) | optional, upper-cased, GSTIN format | |
| logo | varchar(255) | optional | `stored_filename` returned by the chunked `POST /upload`; must be an image file that exists in `storage/app/public/uploads/final`. Registered with `UploadedFileCleaner`, so the prune job does not delete it. |
| commission_pct | decimal(5,2) | required, 0-100, at most 2 decimals | Applied at decision time and frozen on the purchase |
| mode | varchar(10) | `manual` \| `auto` | `auto` = purchases come only via the link |
| link_code | varchar(50) unique, nullable | `[a-z0-9_-]{2,50}`, unique among live partners; requires `mode = auto` | `starpoint` for SUW's own partner. Cleared on soft delete. |
| username | varchar(100) | required, `[A-Za-z0-9._-]{4,100}`, `UniqueActive` | Portal login |
| password | varchar(255) | bcrypt; min 8 on create, optional on update | Portal password. A reset by the admin ends the partner's session. |
| remember_token | varchar(100) | | jti of the current portal token (single session) |
| wallet_balance | decimal(14,2) default 0 | **read-only**; ignored if sent | Prepaid balance |
| is_active / is_deleted | tinyint | house convention | Deactivate or delete clears `remember_token` |
| created_by / updated_by | bigint | admin user id | |

### 2.3 `partner_products`

| Column | Type | Rules / meaning |
|---|---|---|
| partner_id | FK partners | Owner (from the token, never from input) |
| name | varchar(190) | Required |
| description | text | Optional, max 5000 |
| images | json | Array of public-disk paths `uploads/partner-products/{uuid}.{ext}`. 1 to 8 images; jpg/png/webp, max 5 MB each. |
| mrp / sale_price | decimal(12,2) | Positive amounts; `sale_price <= mrp` |
| uom | varchar(20) | One of `kg g l ml pcs pack box dozen bottle jar bag sachet pair set m cm` |
| quantity | decimal(12,3) | > 0, at most 3 decimals. `pack_label` = `"5 kg"`. |
| is_active / is_deleted | tinyint | |

### 2.4 `continuity_purchases`

| Column | Type | Meaning |
|---|---|---|
| purchase_ref | varchar(20) unique | `CP` + 6-digit id (`CP000123`) |
| partner_id / user_id | bigint | Store and member |
| amount | decimal(14,2) | Bill amount |
| purchase_date | date | Not in the future (app timezone Asia/Kolkata). For link purchases, the date of `purchased_at`. |
| bill_images | json | **Private** disk paths `continuity-bills/{uuid}.{ext}` (storage/app/private). Served only through the authenticated bill endpoints. 1 to 5 images (app source); `[]` for link purchases. |
| remarks | varchar(500) | Member's note |
| source | varchar(20) | `app` \| `starpoint` |
| external_ref | varchar(50) | Starpoint `order_number`. **Unique with partner_id.** |
| invoice_number | varchar(50) | Starpoint invoice number |
| meta | json | Link: event_id, purchased_at, item_count, items |
| status | tinyint | 0 pending, 1 approved, 2 rejected. Changes once only. |
| commission_pct / commission_amount | decimal | Frozen at approval |
| commission_reversed | decimal(14,2) | Running total of reversals; never more than commission_amount |
| decided_by | varchar(20) | `partner` \| `system` |
| decided_at | datetime | |
| rejection_reason | varchar(500) | Required to reject |

### 2.5 `partner_wallet_transactions` (immutable)

| Column | Meaning |
|---|---|
| partner_id | Wallet |
| type | `recharge` \| `commission_debit` \| `commission_reversal` \| `adjustment` (admin correction, credit or debit) \| `withdrawal` (balance paid back to the partner, debit) |
| direction | `credit` \| `debit` |
| amount | Always > 0 |
| balance_after | Wallet balance right after this row |
| continuity_purchase_id / user_id | Which purchase and which member (for commission rows) |
| reference | Recharge reference (UTR etc.); purchase_ref or order_number for commissions |
| external_ref | Starpoint `return_number` on reversals; unique per partner, so one credit per return |
| remarks | Free text / generated description |
| actor_type | `admin` \| `partner` \| `system` |
| created_by | Admin user id for recharges, adjustments and withdrawals |

### 2.6 `link_events` (hub idempotency)

| Column | Meaning |
|---|---|
| event_id (unique) | `Idempotency-Key` = body `event_id` |
| key_id, event_type, method, path | What was called |
| body_hash | sha256 of the raw body |
| response_status, response_body | Stored final response, replayed with 200 |

---

## 3. Auth / guards

| Caller | Middleware | Token |
|---|---|---|
| Super-admin / sub-admin | `jwt` + `subadmin.permission:partners` | Existing admin login. A sub-admin without `can_partners` gets **403** `forbidden`. |
| Member (app) | `userjwt` | Existing user login |
| Partner portal | `partnerjwt` (`App\Http\Middleware\PartnerJwtMiddleware`) | `POST /api/v1/partner/auth/login`. The token is minted for `App\Models\Partner`: `prv` = sha1(Partner), checked explicitly, so a user token (even with the same `sub`) is refused. `jti` is stored in `partners.remember_token` and compared on every request (single session; a second login gives `session_expired` on the first). |
| Link hub | `link.signature` (`VerifyLinkSignature`) | HMAC, no JWT |

Cross-guard behaviour is tested:

- A partner token on admin or user routes gets 401 (jti never matches a user's `remember_token`).
- A user or admin token on partner routes gets 401.

---

## 4. Endpoints

All paths are under `/api/v1`. List endpoints follow the house contract:

- Query params: `sort_column`, `sort_direction`, `page_size` (0 = all), `page_number`, `search`, `search_param` (JSON).
- Response: `{success, message, data, pageInfo:{page_size, page_number, total_pages, total_records}}`.
- Validation errors: `422 {errors:{field:[msg]}}`.
- Money errors from the wallet: `{success:false, code, message}`.

### 4.1 Admin (guard `jwt`, permission `partners`)

| Method | Path | Body / query | Success | Errors |
|---|---|---|---|---|
| GET | `/partners` | search (code, name, contact, mobile, username, city); search_param: `mode`, `is_active`, `city`, `state`, `fromdate`, `todate` (created_at); sort: id, partner_code, company_name, city, commission_pct, wallet_balance, created_at | list of partner rows (all §2.2 fields except password/remember_token, plus `logo_url`, `created_at_formatted`) | 401, 403 |
| POST | `/partners` | JSON: company_name, contact_person, mobile, email, address_line1, address_line2, city, state, pincode, gstin, logo, commission_pct, mode, link_code, username, password, is_active | `{success, message, data: partner}` | 422 |
| GET | `/partners/{id}` | | `data`: partner + `pending_purchases` | 404 |
| PUT | `/partners/{id}` | Same as POST (full replace). `password` is optional; if given, the partner's session ends. | `data`: partner | 404, 422 |
| DELETE | `/partners/{id}` | | soft delete; releases link_code; ends session | 422 `wallet_not_empty` (balance ≠ 0 → deactivate instead), 422 `pending_purchases` |
| PATCH | `/partners/status-update` | `{id, is_active}` | `{message, status:200}`; deactivating ends the session | 400 not found |
| POST | `/partners/recharge` | `{partner_id, amount, reference?, remarks?}` | `{data:{transaction_id, amount, wallet_balance}}` | 422 validation, 404 `not_found` |
| POST | `/partners/wallet-adjustment` | `{partner_id, kind: adjustment_credit\|adjustment_debit\|withdrawal, amount, reference (required for withdrawal), remarks (reason, required, ≥3)}` | `{message, data:{transaction_id, type, direction, amount, wallet_balance}}` | 422 validation, 422 `insufficient_balance` (debit > balance, nothing written), 404 `not_found` |
| GET | `/partner-wallet-transactions` | search (reference, return no., remarks, partner name/code); search_param: `partner_id`, `type`, `status` (pending/approved/rejected or 0/1/2, of the linked purchase), `fromdate`, `todate` (created_at) | rows (§5) + `totals:{recharged, commission, reversed}` | |
| GET | `/partner-wallet-transactions/export/excel` | same filters | `partner-transactions.xlsx` | |
| GET | `/admin-continuity-purchases` | search (purchase_ref, order no., member name/customer id/mobile); search_param: `partner_id`, `status`, `source` (app/starpoint), `fromdate`, `todate` (purchase_date) | purchase rows (admin view) | |
| GET | `/admin-continuity-purchases/export/excel` | same filters | `continuity-purchases.xlsx` | |
| GET | `/admin-continuity-purchases/{id}` | | purchase + `meta` + `transactions[]` | 404 |
| GET | `/admin-continuity-purchases/{id}/bills/{index}` | index 0-based | image stream (inline) | 404 |

The sub-admin screen (`/sub-admins`) accepts `can_partners` (0/1) and lists it with the other flags.

### 4.2 Partner portal (`partnerjwt`)

| Method | Path | Body / query | Success | Errors |
|---|---|---|---|---|
| POST | `/partner/auth/login` (public, 10/min) | `{username, password}` | `{success, message, data:{access_token}}` | 400 `invalid_credentials` (same for unknown user, bad password or inactive partner), 422 |
| POST | `/partner/logout` | | 200 | 401 |
| GET | `/partner/me` | | own partner row (read-only, no link_code) | 401 `session_expired` / `unauthorized` / `token_expired` / `invalid_token` / `token_missing` |
| PATCH | `/partner/changepassword` | `{current_password, new_password (min 8, different)}` | `{message, status:200}` | 400 wrong current, 422 |
| GET | `/partner/products` | search (name); search_param `is_active`; sort id, name, mrp, sale_price, created_at | product rows | |
| POST | `/partner/products` | **multipart**: name, description, mrp, sale_price, uom, quantity, is_active, `images[]` (1-8 files) | `data`: product | 422 |
| GET | `/partner/products/{id}` | | product | 404 (incl. other partner's) |
| POST | `/partner/products/{id}` | **multipart** update: all fields + `keep_images[]` (paths to keep) + `images[]` (new). Result must have 1-8 images; dropped images are deleted from disk. | product | 404, 422 |
| DELETE | `/partner/products/{id}` | | soft delete | 404 |
| PATCH | `/partner/products/status-update` | `{id, is_active}` | 200 | 400 |
| GET | `/partner/wallet-transactions` | search_param: `type`, `status`, `fromdate`, `todate` (`partner_id` is ignored) | rows (partner view, member mobile masked `98******10`) + `wallet_balance` | |
| GET | `/partner/continuity-purchases` | search (ref, member); search_param: `status`, `source`, `fromdate`, `todate` (purchase_date) | purchase rows (partner view) | |
| GET | `/partner/continuity-purchases/{id}` | | purchase | 404 |
| GET | `/partner/continuity-purchases/{id}/bills/{index}` | | image | 404 |
| PATCH | `/partner/continuity-purchases/approve` | `{id}` | `data`: purchase + `wallet_balance_after` | 409 `already_decided`, 422 `insufficient_balance` ("Partner wallet balance X is below commission Y"; nothing written, stays pending), 404 |
| PATCH | `/partner/continuity-purchases/reject` | `{id, reason (3-500)}` | `data`: purchase | 422 reason required, 409 `already_decided`, 404 |

### 4.3 Member app (`userjwt`)

| Method | Path | Body / query | Success | Errors |
|---|---|---|---|---|
| GET | `/partner-products` | search = product name **or** partner name; search_param `partner_id`; sort id, name, sale_price, mrp, created_at. Only active products of active, non-deleted partners. | product rows + `partner:{id, partner_code, company_name, city, mode, logo_url}` | |
| GET | `/partner-products/{id}` | | product | 404 |
| GET | `/partners-list` | search (name) | `[{...partner brief, address, can_raise_purchase}]` | |
| POST | `/continuity-purchases` (20/min) | **multipart**: partner_id, amount, purchase_date (Y-m-d, ≤ today), `bill_images[]` (1-5, jpg/png/webp ≤ 5 MB), remarks | `data`: purchase (user view, status `pending`) | 422: partner not found/inactive; partner not manual or has a link_code ("recorded automatically"); amount; future date; no bills; identical pending purchase (double-tap) |
| GET | `/continuity-purchases` | search_param: `status`, `partner_id`, `fromdate`, `todate` | own rows | |
| GET | `/continuity-purchases/{id}` | | own purchase | 404 |
| GET | `/continuity-purchases/{id}/bills/{index}` | | image | 404 |

The user view never includes commission figures.

### 4.4 Link hub (`link.signature`, 120/min)

**Headers:**

- `X-Link-Key: hub`
- `X-Link-Timestamp`: unix seconds; must be within ±300 s of now
- `X-Link-Signature`: lowercase hex `HMAC-SHA256(LINK_HUB_SECRET, "{ts}.{METHOD}.{path_with_query}.{raw_body}")`. `path_with_query` is the request URI exactly as sent (e.g. `/api/v1/link/members/9876543210`).
- `Idempotency-Key`: the body's `event_id` (POST only)

**Signature failures:** any failure returns `401 {success:false, code:"bad_signature", message}`. Failures include a bad, missing or malformed signature, an unknown key, a stale or future timestamp, and a secret that is missing or shorter than 32 bytes (fail closed).

| Method | Path | Request | Responses |
|---|---|---|---|
| GET | `/link/members/{mobile}` | | `200 {success:true, data:{is_member:true\|false}}`. Nothing else, ever. A member is role 2, active, not deleted, matched on the last 10 digits of the mobile. 422 `validation` for a non-numeric mobile. |
| POST | `/link/partner-purchases` | contract §3 body + `source:"starpoint"` | `201 {success:true, data:{outcome:"recorded", purchase_ref, commission_pct, commission_amount, wallet_balance_after}}`<br>`200 {success:true, data:{outcome:"not_member"}}`<br>`409 {success:false, code:"duplicate", message, data:{outcome:"recorded", purchase_ref, commission_amount}}` (same order, different event)<br>`422 {success:false, code:"insufficient_balance", message:"Partner wallet balance 50.00 is below commission 74.95"}` (nothing written, not stored, so a retry is re-evaluated)<br>`422 code:"partner_not_found"` (no active auto partner with that link_code)<br>`422 code:"validation"` (+ `errors`) |
| POST | `/link/partner-purchases/reversals` | `{event_id, event_type:"partner_purchase.reversed", source, order_number, return_number, mobile?, reversed_amount, reversed_at?}` | `200 {success:true, data:{outcome:"reversed", purchase_ref, commission_reversed, wallet_balance_after}}`<br>`409 code:"duplicate"` + `data:{outcome:"reversed", purchase_ref, commission_reversed}` (same return_number, different event)<br>`422 code:"not_found"` (no approved purchase for the order)<br>`422 code:"reversed_amount_exceeds_bill"`<br>`422 code:"validation"` |

**Idempotency (both POSTs):**

- Same key + same body: the stored response is replayed with **200** and a byte-identical body.
- Same key + different body: `409 {code:"idempotency_conflict"}`.
- A missing or non-UUID header, or a header that differs from the body `event_id`: `422 code:"validation"`.

Only 2xx and 409 `duplicate` responses are stored. The stored response is written in the same transaction as the money change.

---

## 5. Row shapes

**Transaction:**

```
{ id, partner:{id, partner_code, company_name, city, mode, logo_url}, type, direction, amount, balance_after,
  purchase:{id, purchase_ref, amount, status_label, source}|null,
  user:{name, customer_id, mobile}|null, reference, external_ref, remarks, actor_type,
  created_at, created_at_formatted, [admin: created_by, created_by_username] }
```

In the partner view, `user.mobile` is masked (`98******10`). The admin view shows it in full.

**Purchase:**

```
{ id, purchase_ref, partner:{...}, amount, purchase_date, status, status_label, source, rejection_reason, remarks,
  bill_count, decided_at_formatted, created_at_formatted,
  [partner/admin: external_ref, invoice_number, commission_pct, commission_amount, commission_reversed, decided_by,
   user:{name, customer_id, mobile (masked for partner)} + admin: {id, username}] }
```

**Product:**

```
{ id, partner_id, name, description, images[], image_urls[], mrp, sale_price, uom, quantity, pack_label, is_active,
  created_at_formatted, [app: partner:{...}] }
```

`image_urls` are built from the request host as `/storage/{path}`. `public/storage` must be linked (`php artisan storage:link`).

---

## 6. Flows

### 6.1 Recharge

1. The admin calls `POST /partners/recharge`.
2. Inside one transaction, PartnerWallet locks the partner row, writes a `recharge` credit with `balance_after`, and updates `wallet_balance`.

### 6.1a Adjustment / withdrawal (admin)

1. The admin opens Partners → ⇄ (Wallet adjustment) and chooses **Add (correction)**, **Deduct (correction)** or **Withdrawal** (money paid back to the partner, e.g. on exit — needs the payment reference).
2. Same locking as a recharge: the partner row is locked, a debit larger than the balance is refused with `insufficient_balance` and nothing is written, otherwise one immutable `adjustment` / `withdrawal` row with `balance_after` is written and `wallet_balance` updated.
3. Withdrawing the whole balance to 0.00 is what allows a partner to be deleted.

### 6.2 Manual purchase (app)

1. The member calls `GET /partners-list`, then `POST /continuity-purchases` with the bill photos. The purchase starts as `pending`.
2. The partner sees it in `GET /partner/continuity-purchases` and opens the bills.
3. On **approve**, in one transaction:
   - lock the partner row, then the purchase row;
   - the purchase must still be pending, otherwise 409;
   - commission = round_half_up(amount × current pct / 100, 2) — the partner's % **at approval time** (owner decision 2026-12-25), frozen on the purchase;
   - if wallet < commission, return 422 `insufficient_balance` and write nothing;
   - otherwise run a conditional `UPDATE ... WHERE status = 0` (a second guard against races), store the pct and amount, and write the `commission_debit` (skipped when the commission is 0.00).
4. On **reject** (reason required): the pending purchase becomes `rejected`. No money moves.

### 6.3 Starpoint order (link)

1. Starpoint delivers an order and sends it to the hub; the hub calls `POST /link/partner-purchases` with `source:"starpoint"`.
2. SUW maps the source to the partner with `link_code = starpoint`, mode `auto`, active.
3. A non-member gets `not_member`.
4. A member, in one transaction:
   - lock the partner row;
   - an existing (partner, order) gives 409 `duplicate`;
   - compute the commission; if the wallet is too low, 422 and nothing is written;
   - otherwise create the purchase (approved, decided_by `system`, external_ref = order_number) and the `commission_debit`;
   - return 201.

### 6.4 Return (link)

1. The hub calls `POST /link/partner-purchases/reversals`.
2. Lock the partner row and the purchase. The purchase must be approved, otherwise 422 `not_found`.
3. If this return_number was already credited, return 409 `duplicate`.
4. Compute `wanted = round_half_up(reversed_amount × pct_at_purchase / 100, 2)` and `credit = min(wanted, commission_amount − commission_reversed)`.
5. If `credit > 0`, write a `commission_reversal` credit (external_ref = return_number) and increase `commission_reversed`.
6. Once the purchase is fully reversed, further returns answer 200 with `commission_reversed:"0.00"` and write nothing.

### 6.5 Starpoint own partner

Create it with either:

- `php artisan db:seed --class=StarpointPartnerSeeder` (idempotent; mode auto, link_code starpoint, pct 0.00, wallet 0.00; password from `STARPOINT_PARTNER_PASSWORD` or generated and printed once); or
- the admin screen, with `mode = auto` and `link_code = starpoint`.

Then set its commission % and recharge its wallet. Until then, link purchases record 0.00 commission or are refused with insufficient_balance.

---

## 7. Configuration (`.env`)

```
LINK_HUB_SECRET=            # >= 32 random bytes; same value in the hub's SUW config. Empty = link disabled.
LINK_SIGNATURE_WINDOW=300
STARPOINT_PARTNER_PASSWORD= # optional, seeder only
```

The partner JWT uses the existing `JWT_SECRET` / `JWT_TTL`. Guard `partnerjwt` (provider `partners`) is in `config/auth.php`.

---

## 8. Tests

The tests are in `tests/Unit/PartnerMoneyTest.php` and `tests/Feature/Partners/*`.

- They run on sqlite by default (`php artisan test`).
- They also run against MySQL/MariaDB, where `FOR UPDATE` and DECIMAL are real:
  `DB_CONNECTION=mysql DB_DATABASE=star_partners_test php artisan test tests/Feature/Partners`
- Use a throwaway database, never `star`: setUp drops and rebuilds the module's tables plus a minimal `users` table.

## 9. Owner decisions (2026-12-25)
- Admin wallet **adjustment and withdrawal**: yes (endpoint `POST /partners/wallet-adjustment`, §4.1, §6.1a).
- **Purchase date**: no oldest-date limit; only future dates are refused.
- **Commission %**: the partner's % at the moment of **approval** is used and frozen on the purchase.

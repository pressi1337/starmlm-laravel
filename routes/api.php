<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\JwtAuthController;
use App\Http\Controllers\V1\Api\PromoterPaymentController;
use App\Http\Controllers\V1\Api\AdminPromoterPaymentController;
use App\Http\Controllers\V1\Api\OmniwareWebhookController;
use App\Http\Controllers\V1\Api\DailyVideoController;
use App\Http\Controllers\V1\Api\YoutubeController;
use App\Http\Controllers\V1\Api\ScratchSetupController;
use App\Http\Controllers\V1\Api\TrainingVideoController;
use App\Http\Controllers\V1\Api\TrainingQuizController;
use App\Http\Controllers\V1\Api\PromotionVideoController;
use App\Http\Controllers\V1\Api\PromotionQuizLogController;
use App\Http\Controllers\V1\Api\OfferController;
use App\Http\Controllers\V1\Api\CompanyDocumentController;
use App\Http\Controllers\V1\Api\MenuSettingController;
use App\Http\Controllers\V1\Api\CompanyPersonalDocumentController;
use App\Http\Controllers\V1\Api\LoginLogController;
use App\Http\Controllers\V1\Api\PromotionQuizController;
use App\Http\Controllers\V1\Api\ReferralController;
use App\Http\Controllers\V1\Api\UserPromoterController;
use App\Http\Controllers\V1\Api\BoxRequestController;
use App\Http\Controllers\V1\Api\BillTemplateController;
use App\Http\Controllers\V1\Api\ProductPriceController;
use App\Http\Controllers\V1\Api\UserTrainingController;
use App\Http\Controllers\V1\Api\UserBankDetailController;
use App\Http\Controllers\V1\Api\AdminBankDetailController;
use App\Http\Controllers\V1\Api\AdditionalScratchReferralController;
use App\Http\Controllers\V1\Api\WithdrawController;
use App\Http\Controllers\VideoUploadController;
use App\Http\Controllers\V1\Api\AdminDashboardController;
use App\Http\Controllers\V1\Api\SubAdminController;
use App\Http\Controllers\V1\Api\TaxPaymentController;
use App\Http\Controllers\V1\Api\TaxReportController;
use App\Http\Controllers\V1\Api\SupportHelpController;
use App\Http\Controllers\V1\Api\PolicyPageController;
use App\Http\Controllers\V1\Api\SuggestionController;
use App\Http\Controllers\V1\Api\TermsAndConditionController;
use App\Http\Controllers\V1\Api\PartnerController;
use App\Http\Controllers\V1\Api\PartnerLedgerController;
use App\Http\Controllers\V1\Api\PartnerAuthController;
use App\Http\Controllers\V1\Api\PartnerPortalController;
use App\Http\Controllers\V1\Api\PartnerCatalogController;
use App\Http\Controllers\V1\Api\LinkController;

Route::prefix('v1')->group(function () {
    require __DIR__ . '/auth.php';
});
Route::get('/login', function () {
    return response()->json(['message' => 'Please log in.'], 401);
})->name('login');
// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
// });

// Admin endpoints shared by Super-Admin (role=0) and Sub-Admin (role=1).
// For sub-admin, each surface is further gated by a per-feature permission
// flag — super-admin auto-passes the subadmin.permission middleware.
// A granted permission now means FULL access to that surface — sub-admin pin
// operations used to be additionally limited to promoter levels 0/1, and are
// not any more.
Route::middleware('jwt')->prefix('v1')->group(function () {
    // Daily Videos — requires can_daily_videos for sub-admin.
    // DELETE is split out to super-admin only (see below).
    Route::middleware('subadmin.permission:daily_videos')->group(function () {
        Route::patch('daily-videos/status-update', [DailyVideoController::class, 'StatusUpdate']);
        // On/off toggle for the single "default new-user video" — set straight
        // from the list, independent of create/edit. Declared before the
        // resource so the {daily_video} slot doesn't swallow it.
        Route::patch('daily-videos/default-update', [DailyVideoController::class, 'defaultUpdate']);
        // On/off toggle for membership of the daily rotation pool. Any number
        // of videos can be flagged. Also before the resource for the same
        // route-collision reason.
        Route::patch('daily-videos/rotational-update', [DailyVideoController::class, 'rotationalUpdate']);
        Route::resource('daily-videos', DailyVideoController::class)->except(['destroy']);
    });

    // Promotion Videos + their quizzes — requires can_promotion_videos.
    // DELETE is split out to super-admin only (see below).
    Route::middleware('subadmin.permission:promotion_videos')->group(function () {
        Route::patch('promotion-videos/status-update', [PromotionVideoController::class, 'StatusUpdate']);
        // On/off toggle for "Basic (L0-L2)" eligibility. Any number of videos
        // can be flagged. Declared before the resource to avoid collision.
        Route::patch('promotion-videos/basic-level-update', [PromotionVideoController::class, 'basicLevelUpdate']);
        // Optional: make one video THE first video everyone sees on a date.
        Route::patch('promotion-videos/featured-update', [PromotionVideoController::class, 'featuredUpdate']);
        Route::patch('promotion-video-quizzes/status-update', [PromotionQuizController::class, 'StatusUpdate']);
        Route::resource('promotion-videos', PromotionVideoController::class)->except(['destroy']);
        Route::resource('promotion-video-quizzes', PromotionQuizController::class)->except(['destroy']);
    });

    // Promotion Log — read-only audit of promotion quiz attempts. It carries
    // its own permission so log access can be granted without granting
    // promotion-video editing. Detail route uses a numeric constraint so it
    // never shadows the listing.
    Route::middleware('subadmin.permission:promotion_logs')->group(function () {
        Route::get('admin-promotion-quiz-logs', [PromotionQuizLogController::class, 'index']);
        Route::get('admin-promotion-quiz-logs/{id}', [PromotionQuizLogController::class, 'show'])->where('id', '[0-9]+');
    });

    // Destructive deletes on these resources are super-admin only. Even a
    // sub-admin with the matching permission must not be able to wipe rows
    // via direct API call.
    Route::middleware('role:0')->group(function () {
        Route::delete('daily-videos/{daily_video}', [DailyVideoController::class, 'destroy']);
        Route::delete('promotion-videos/{promotion_video}', [PromotionVideoController::class, 'destroy']);
        Route::delete('promotion-video-quizzes/{promotion_video_quiz}', [PromotionQuizController::class, 'destroy']);
    });

    // Withdraw Request — status changes and the bulk Excel import. Grantable
    // to a sub-admin, who then has full access to the menu. NOTE this moves
    // money: rejecting a withdrawal returns the amount to the user's wallet.
    // The list and the two exports live in the shared auth:jwt,userjwt group
    // and check the same permission inside WithdrawController.
    Route::middleware('subadmin.permission:withdraw_requests')->group(function () {
        Route::post('withdraw-status-update', [WithdrawController::class, 'withdrawStatusUpdate']);
        Route::post('withdraws/import/validate', [WithdrawController::class, 'importValidate']);
        Route::post('withdraws/import/confirm', [WithdrawController::class, 'importConfirm']);
    });

    // Pin lifecycle — requires can_pin_requests. A granted sub-admin has full
    // access at every promoter level, same as a super-admin.
    Route::middleware('subadmin.permission:pin_requests')->group(function () {
        Route::post('generate-pin', [UserPromoterController::class, 'generatePin']);
        Route::post('term-raised', [UserPromoterController::class, 'termRaised']);
        Route::post('pin-rejected', [UserPromoterController::class, 'pinRejected']);
        // Record a plan payment collected outside the gateway (cash/UPI/bank),
        // which unblocks Generate Pin for that request.
        Route::post('promoter-payment/offline', [PromoterPaymentController::class, 'recordOffline']);
        // Refund a paid request before its pin is activated (full amount,
        // same mode it was paid); voids the pin.
        Route::post('promoter-payment/refund', [PromoterPaymentController::class, 'refund']);
        // Ask Omniware how a gateway refund is going.
        Route::post('promoter-payment/refund-status', [PromoterPaymentController::class, 'refundStatus']);
        // Payments history — every product pack payment, all promoters.
        Route::get('promoter-payments', [AdminPromoterPaymentController::class, 'index']);
        Route::get('promoter-payments/export/excel', [AdminPromoterPaymentController::class, 'export']);
    });

    // Plan Product (promoter box fulfilment) — its own permission, so product
    // dispatch can be granted without granting the pin lifecycle. Full access:
    // list, dispatch, deliver, quantity, export and the invoice endpoints.
    // mark-sent is declared before the listing for clarity, and the export
    // before it too since it mirrors the list's filters exactly.
    Route::middleware('subadmin.permission:plan_product')->group(function () {
        Route::patch('admin-box-requests/mark-sent', [BoxRequestController::class, 'markSent']);
        Route::patch('admin-box-requests/mark-delivered', [BoxRequestController::class, 'adminMarkDelivered']);
        Route::patch('admin-box-requests/update-quantity', [BoxRequestController::class, 'adminUpdateQuantity']);
        Route::get('admin-box-requests/export/excel', [BoxRequestController::class, 'exportExcel']);
        Route::get('admin-box-requests/{id}/invoice', [BoxRequestController::class, 'invoice'])->where('id', '[0-9]+');
        Route::get('admin-box-requests/{id}/invoice/download', [BoxRequestController::class, 'invoicePdf'])->where('id', '[0-9]+');
        Route::get('admin-box-requests/{id}/invoice/link', [BoxRequestController::class, 'invoicePdfLink'])->where('id', '[0-9]+');
        Route::get('admin-box-requests', [BoxRequestController::class, 'adminIndex']);
    });

    // Promotion Settings — the scratch cashback amounts per promoter and
    // referral level. Was super-admin only; now grantable to a sub-admin with
    // full access to the menu (read, edit the amount pools, toggle a pair
    // active, delete one). status-update is declared before the resource so
    // it isn't swallowed by the {id} catch-all. NOTE the {id} here is the
    // composite "{promotor_level}_{level}" key, so no numeric where().
    Route::middleware('subadmin.permission:promotion_settings')->group(function () {
        Route::patch('scratch-setup/status-update', [ScratchSetupController::class, 'StatusUpdate']);
        Route::resource('scratch-setup', ScratchSetupController::class);
    });

    // Support & Help Q&A — admin CRUD, now grantable to a sub-admin rather
    // than super-admin only. status-update is declared before the resource so
    // it isn't swallowed by the {id} catch-all, and the numeric where() keeps
    // the show/update/destroy slot clear of the user-side
    // `support-helps/list` route in the userjwt group below.
    Route::middleware('subadmin.permission:support_help')->group(function () {
        Route::patch('support-helps/status-update', [SupportHelpController::class, 'statusUpdate']);
        Route::resource('support-helps', SupportHelpController::class)
            ->where(['support_help' => '[0-9]+']);
    });

    // Company Personal Documents — internal docs (image / PDF / Excel).
    // Sub-admin needs the explicit can_personal_documents flag; their uploads
    // start Pending. status-update is declared before the resource and is
    // rejected inside the controller for anyone who isn't a super-admin.
    Route::middleware('subadmin.permission:personal_documents')->group(function () {
        Route::patch('company-personal-documents/status-update', [CompanyPersonalDocumentController::class, 'statusUpdate']);

        // Downloads. Both stream the file(s) under their ORIGINAL upload
        // names; download-all zips the whole set. Declared before the resource
        // so neither is swallowed by the implicit show route.
        Route::get('company-personal-documents/{id}/download-all', [CompanyPersonalDocumentController::class, 'downloadAll'])
            ->where('id', '[0-9]+');
        Route::get('company-personal-documents/{id}/files/{fileId}/download', [CompanyPersonalDocumentController::class, 'downloadFile'])
            ->where(['id' => '[0-9]+', 'fileId' => '[0-9]+']);
        // Inline preview — the UI uses this instead of a public storage URL.
        Route::get('company-personal-documents/{id}/files/{fileId}/view', [CompanyPersonalDocumentController::class, 'viewFile'])
            ->where(['id' => '[0-9]+', 'fileId' => '[0-9]+']);

        Route::resource('company-personal-documents', CompanyPersonalDocumentController::class)
            ->where(['company_personal_document' => '[0-9]+']);
    });

    // Suggestions — admin read-only listing + mark-as-read action.
    // Super-admin auto-passes the subadmin.permission middleware; sub-admin
    // needs the explicit can_suggestions flag. mark-read declared before the
    // implicit show route to avoid collision.
    Route::middleware('subadmin.permission:suggestions')->group(function () {
        Route::patch('admin-suggestions/mark-read', [SuggestionController::class, 'markRead']);
        Route::get('admin-suggestions', [SuggestionController::class, 'adminIndex']);
    });

    // Partners — the partner master, wallet recharges, and the cross-partner
    // ledger and continuity purchases. Grantable to a sub-admin via
    // can_partners (full access). NOTE this moves money: a recharge credits a
    // partner wallet. status-update, recharge and the exports are declared
    // before the resource; the numeric where() keeps {partner} clear of them
    // and of the user-side routes.
    Route::middleware('subadmin.permission:partners')->group(function () {
        Route::patch('partners/status-update', [PartnerController::class, 'statusUpdate']);
        Route::post('partners/recharge', [PartnerController::class, 'recharge']);
        Route::post('partners/wallet-adjustment', [PartnerController::class, 'adjustWallet']);
        Route::resource('partners', PartnerController::class)
            ->except(['create', 'edit'])
            ->where(['partner' => '[0-9]+']);

        Route::get('partner-wallet-transactions/export/excel', [PartnerLedgerController::class, 'transactionsExport']);
        Route::get('partner-wallet-transactions', [PartnerLedgerController::class, 'transactions']);
        Route::get('admin-continuity-purchases/export/excel', [PartnerLedgerController::class, 'purchasesExport']);
        Route::get('admin-continuity-purchases/{id}/bills/{index}', [PartnerLedgerController::class, 'purchaseBill'])
            ->where(['id' => '[0-9]+', 'index' => '[0-9]+']);
        Route::get('admin-continuity-purchases/{id}', [PartnerLedgerController::class, 'purchaseShow'])->where('id', '[0-9]+');
        Route::get('admin-continuity-purchases', [PartnerLedgerController::class, 'purchases']);
    });

    // Chunked uploads needed for the video features above. Open to any admin
    // so a sub-admin granted only Promotion Videos can still upload assets.
    Route::post('upload', [VideoUploadController::class, 'upload']);
    Route::post('upload/delete', [VideoUploadController::class, 'delete']);

    // Dashboard stats are non-sensitive counts; both roles need them for the
    // landing page and the PinRequests header tiles.
    Route::get('admin-dashboard', [AdminDashboardController::class, 'index']);
});

// Super-Admin only. Sub-Admin (role=1) gets a 403 from RoleMiddleware here.
Route::middleware(['jwt', 'role:0'])->prefix('v1')->group(function () {
    // Training Videos and their quizzes
    Route::patch('training-videos/status-update', [TrainingVideoController::class, 'StatusUpdate']);
    Route::patch('training-video-quizzes/status-update', [TrainingQuizController::class, 'StatusUpdate']);
    Route::resource('training-videos', TrainingVideoController::class);
    Route::resource('training-video-quizzes', TrainingQuizController::class);

    // YouTube channels (admin manage), Withdraws, Dashboard, Bank details.
    // Scratch setup moved to the all-admin group below — it is now grantable
    // to a sub-admin via can_promotion_settings.
    Route::patch('youtube-channels/status-update', [YoutubeController::class, 'StatusUpdate']);
    Route::patch('delete-account', [JwtAuthController::class, 'DeleteAccount']);

    // Additional Scratch Referral (admin)
    Route::post('additional-scratch-referrals/upsert', [AdditionalScratchReferralController::class, 'upsert']);
    Route::get('additional-scratch-referrals', [AdditionalScratchReferralController::class, 'show']);



    // Admin Bank Details
    Route::post('admin-bank-details/upsert', [AdminBankDetailController::class, 'manage']);
    Route::get('admin-bank-details', [AdminBankDetailController::class, 'getActive']);

    // Tax tracking — every issued invoice with its GST breakdown, plus
    // running totals. Read-only; it never assigns an invoice number.
    // Super-admin only for now.
    Route::get('tax-report', [TaxReportController::class, 'index']);
    // The paid side of the same report: tax actually remitted to the
    // government. Hand-entered, so full CRUD.
    Route::resource('tax-payments', TaxPaymentController::class)->except(['create', 'edit']);

    // Sub-Admin management (super-admin manages sub-admins)
    Route::patch('sub-admins/status-update', [SubAdminController::class, 'statusUpdate']);
    Route::resource('sub-admins', SubAdminController::class);

    // Multi-level referral tree drill-down for the admin User Management page.
    Route::get('referral-tree/{userId}', [ReferralController::class, 'referralTree']);

    // Support & Help moved to its own subadmin.permission group above, so a
    // sub-admin can be granted it. It is no longer super-admin only.

    // Company Documents — admin CRUD + show/hide. status-update is declared
    // before the resource so the {id} slot doesn't swallow it, and the numeric
    // constraint keeps it clear of the user-side `company-documents/list` route.
    // Login history — read-only audit. Super-admin only: it exposes IPs and
    // devices for every account, including other admins.
    Route::get('login-logs', [LoginLogController::class, 'index']);

    // Show / hide user-facing menus (admin).
    Route::get('menu-settings', [MenuSettingController::class, 'index']);
    Route::post('menu-settings', [MenuSettingController::class, 'update']);

    Route::patch('company-documents/status-update', [CompanyDocumentController::class, 'statusUpdate']);
    Route::resource('company-documents', CompanyDocumentController::class)
        ->where(['company_document' => '[0-9]+']);

    // Admin clear-bank action — wipes a user's locked bank details so they
    // can re-enter them. Body carries `user_id`; POST verb matches the
    // existing user-bank-detail/upsert style.
    Route::post('user-bank-detail/clear', [UserBankDetailController::class, 'clearForUser']);

    // Product price master — one sales price + MRP per promoter level.
    // Every dispatch bills at the price set here.
    Route::get('product-prices', [ProductPriceController::class, 'index']);
    Route::post('product-prices/upsert', [ProductPriceController::class, 'upsert']);

    // Bill template — seller details + invoice settings for the
    // plan-product invoice. Single document, same upsert shape as T&C.
    Route::get('bill-template', [BillTemplateController::class, 'show']);
    Route::post('bill-template/upsert', [BillTemplateController::class, 'upsert']);

    // Terms & Conditions — admin saves the single document via upsert.
    Route::post('terms-and-conditions/upsert', [TermsAndConditionController::class, 'upsert']);

    // Policy pages (Privacy, Refund & Cancellation, Shipping) — admin editor.
    // Reads are public (see the public group below); only writes sit here.
    Route::get('policies-admin', [PolicyPageController::class, 'adminIndex']);
    Route::post('policies/upsert', [PolicyPageController::class, 'upsert']);

    // ── Offer module (admin) ────────────────────────────────────────────────
    // Master config (active flag, start datetime, leaderboard size), the
    // per-upgrade point values (one row per option: own / referral), and the
    // per-user points tab with its drill-down history. The numeric constraint
    // on {userId} keeps the drill-down from shadowing the listing route.
    Route::get('offers/config', [OfferController::class, 'getConfig']);
    Route::post('offers/config', [OfferController::class, 'saveConfig']);
    Route::get('offer-settings', [OfferController::class, 'settingsIndex']);
    Route::post('offer-settings/upsert', [OfferController::class, 'settingsSave']);
    Route::delete('offer-settings/{id}', [OfferController::class, 'settingsDestroy'])->where('id', '[0-9]+');
    Route::get('admin-offer-points', [OfferController::class, 'adminPoints']);
    Route::get('admin-offer-points/{userId}', [OfferController::class, 'adminUserHistory'])->where('userId', '[0-9]+');

    // Manual, display-only leaderboard rows + the merged preview of what users
    // see (real earners and manual rows flagged apart).
    Route::get('offer-dummy-entries', [OfferController::class, 'dummyIndex']);
    Route::post('offer-dummy-entries/upsert', [OfferController::class, 'dummySave']);
    Route::delete('offer-dummy-entries/{id}', [OfferController::class, 'dummyDestroy'])->where('id', '[0-9]+');
    Route::get('admin-offer-top-list', [OfferController::class, 'adminTopList']);
});

// Public T&C read endpoint — usable by the PWA reader and also reachable
// pre-login (e.g. from a registration acceptance screen). The content is
// public by design; gating it would block the registration flow.
Route::prefix('v1')->group(function () {
    Route::get('terms-and-conditions', [TermsAndConditionController::class, 'show']);

    // Privacy / Refund / Shipping policies. Public by requirement: payment
    // gateways must be able to read them without an account, and the website
    // renders them at /privacy-policy, /refund-policy and /shipping-policy.
    Route::get('policies', [PolicyPageController::class, 'index']);
    Route::get('policies/{slug}', [PolicyPageController::class, 'show'])
        ->where('slug', '[a-z0-9-]+');
});

// Invoice PDF via a short-lived SIGNED link. Deliberately outside the JWT
// groups: the browser (or the Android WebView's download manager) fetches
// this as a plain URL with no Authorization header, which is the only way a
// download reliably works inside the wrapped APK. The signature is the
// credential — it is minted only for someone who already passed the normal
// auth checks, expires in 10 minutes, and encodes who it was issued to, so
// it cannot be edited to reach another user's invoice.
// 'signed:relative' — NOT plain 'signed'. The link is signed relatively
// because APP_URL on this deployment points at the wrong host, and the
// middleware must validate the same way it was signed or every valid link
// is rejected.
Route::middleware('signed:relative')->prefix('v1')->group(function () {
    Route::get('invoice-file/{id}', [BoxRequestController::class, 'invoicePdfFile'])
        ->name('box.invoice.file')
        ->where('id', '[0-9]+');
});

Route::middleware('userjwt')->prefix('v1')->group(function () {
    // role based middleware pending
    Route::get('daily-videos-today', [DailyVideoController::class, 'todayVideo']);
    Route::get('daily-videos-status', [DailyVideoController::class, 'todayVideostatus']);
    Route::post('daily-videos-watched', [DailyVideoController::class, 'todayVideoWatched']);
    
    Route::get('user-training-current', [UserTrainingController::class, 'getCurrentTrainingVideo']);
    Route::post('user-day-training-mark-as-completed', [UserTrainingController::class, 'completeTraining']);
    Route::post('term-accepted', [UserPromoterController::class, 'termrAccepted']);
    Route::post('activate-pin', [UserPromoterController::class, 'activatePin']);
    // Promoter plan payment (Omniware): what it costs, start it, see the result.
    Route::get('promoter-payment/summary', [PromoterPaymentController::class, 'summary']);
    Route::get('promoter-payment/history', [PromoterPaymentController::class, 'history']);
    Route::post('promoter-payment/choose', [PromoterPaymentController::class, 'choose']);
    Route::post('promoter-payment/initiate', [PromoterPaymentController::class, 'initiate'])->middleware('throttle:20,1');
    Route::get('promoter-payment/status/{orderId}', [PromoterPaymentController::class, 'status'])->where('orderId', '[A-Za-z0-9]+');
    Route::get('user-promoters/list', [UserPromoterController::class, 'userPromotersList']);
    Route::get('user-promoter-video-get', [PromotionVideoController::class, 'userPromotionVideo']);
    Route::post('user-promoter-video-watched', [PromotionVideoController::class, 'markVideoWatched']);
    Route::post('user-promoter-quiz-result-get', [PromotionVideoController::class, 'userPromoterQuizResult']);
    Route::post('user-promoter-quiz-result-confirmation', [PromotionVideoController::class, 'userPromoterQuizResultConfirmation']);
    Route::get('earning-histories', [WithdrawController::class, 'earningHistory']);
    Route::get('withdraw-histories', [WithdrawController::class, 'withdrawHistory']);

    // User bank detail upsert and fetch
    Route::post('user-bank-detail/upsert', [UserBankDetailController::class, 'upsert']);
    Route::get('user-bank-detail', [UserBankDetailController::class, 'show']);

    // scratch cards
    Route::get('get-scratch-cards', [UserPromoterController::class, 'getScratchCards']);
    Route::post('scratched-status-update', [UserPromoterController::class, 'scratchedStatusUpdate']);

    // Promoter boxes — the user's own list, a "request more" action (manual
    // levels 3/4, within the cap), and confirming delivery.
    Route::get('box-requests/list', [BoxRequestController::class, 'userBoxRequests']);
    Route::post('box-requests/request', [BoxRequestController::class, 'requestBoxes']);
    Route::post('box-requests/delivered', [BoxRequestController::class, 'markDelivered']);
    Route::post('box-requests/not-received', [BoxRequestController::class, 'markNotReceived']);
    // Drives the PWA nag popup for products the user hasn't confirmed.
    Route::get('box-requests/status-reminders', [BoxRequestController::class, 'statusReminders']);
    // Invoice for a delivered batch. Scoped to the caller's own rows.
    Route::get('box-requests/{id}/invoice', [BoxRequestController::class, 'invoice'])->where('id', '[0-9]+');
    // Same invoice, as an actual PDF attachment — a real one-click download.
    Route::get('box-requests/{id}/invoice/download', [BoxRequestController::class, 'invoicePdf'])->where('id', '[0-9]+');
    // Returns a short-lived signed link instead of the bytes. The PWA uses
    // this because a wrapped WebView cannot save a blob download.
    Route::get('box-requests/{id}/invoice/link', [BoxRequestController::class, 'invoicePdfLink'])->where('id', '[0-9]+');

    // Dashboard API
    Route::get('user-dashboard', [UserPromoterController::class, 'dashboard']);

    // Support & Help — active Q&A list for the PWA accordion. Read-only,
    // ordered by id ASC (admin-insertion order).
    Route::get('support-helps/list', [SupportHelpController::class, 'userList']);

    // Company Docs — active documents for the PWA list (view-only).
    Route::get('company-documents/list', [CompanyDocumentController::class, 'userList']);

    // Which user menus the admin has switched on — read once by the layout.
    Route::get('user-menu-settings', [MenuSettingController::class, 'userMenus']);

    // ── Offer module (user) ─────────────────────────────────────────────────
    // status drives menu visibility + the pre-start countdown; the rest feed
    // the points cards, the paginated history page, and the leaderboard.
    Route::get('offer-status', [OfferController::class, 'userStatus']);
    Route::get('my-offer-points', [OfferController::class, 'myPoints']);
    Route::get('my-offer-history', [OfferController::class, 'myHistory']);
    Route::get('offer-top-list', [OfferController::class, 'topList']);

    // Suggestions — user CRUD on their own suggestions. Hard-cap of 3
    // unread enforced in the controller. Edit/delete blocked once admin
    // marks read.
    Route::resource('suggestions', SuggestionController::class)
        ->only(['index', 'store', 'show', 'update', 'destroy'])
        ->where(['suggestion' => '[0-9]+']);

    // ── Partners (user) ─────────────────────────────────────────────────────
    // Partner products, view only (nothing is bought in SUW), and the
    // member's continuity purchases: raise one with bill photos, see own.
    Route::get('partner-products', [PartnerCatalogController::class, 'products']);
    Route::get('partner-products/{id}', [PartnerCatalogController::class, 'productShow'])->where('id', '[0-9]+');
    Route::get('partners-list', [PartnerCatalogController::class, 'partners']);
    Route::get('continuity-purchases', [PartnerCatalogController::class, 'index']);
    Route::post('continuity-purchases', [PartnerCatalogController::class, 'store'])->middleware('throttle:20,1');
    Route::get('continuity-purchases/{id}/bills/{index}', [PartnerCatalogController::class, 'bill'])
        ->where(['id' => '[0-9]+', 'index' => '[0-9]+']);
    Route::get('continuity-purchases/{id}', [PartnerCatalogController::class, 'show'])->where('id', '[0-9]+');

});

// Partner portal. Login is public (throttled); everything else needs a
// partner token (`partnerjwt`: prv = Partner, jti = partners.remember_token).
// A partner can only change its password, manage its own products, read its
// own ledger and purchases, and approve / reject its own pending purchases.
Route::prefix('v1/partner')->group(function () {
    Route::post('auth/login', [PartnerAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('partnerjwt')->group(function () {
        Route::post('logout', [PartnerAuthController::class, 'logout']);
        Route::get('me', [PartnerAuthController::class, 'me']);
        Route::patch('changepassword', [PartnerAuthController::class, 'changePassword']);

        Route::patch('products/status-update', [PartnerPortalController::class, 'productStatusUpdate']);
        Route::get('products', [PartnerPortalController::class, 'productIndex']);
        Route::post('products', [PartnerPortalController::class, 'productStore']);
        Route::get('products/{id}', [PartnerPortalController::class, 'productShow'])->where('id', '[0-9]+');
        // POST, not PUT: the body is multipart (new images).
        Route::post('products/{id}', [PartnerPortalController::class, 'productUpdate'])->where('id', '[0-9]+');
        Route::delete('products/{id}', [PartnerPortalController::class, 'productDestroy'])->where('id', '[0-9]+');

        Route::get('wallet-transactions', [PartnerPortalController::class, 'transactions']);
        Route::patch('continuity-purchases/approve', [PartnerPortalController::class, 'approve']);
        Route::patch('continuity-purchases/reject', [PartnerPortalController::class, 'reject']);
        Route::get('continuity-purchases', [PartnerPortalController::class, 'purchases']);
        Route::get('continuity-purchases/{id}/bills/{index}', [PartnerPortalController::class, 'purchaseBill'])
            ->where(['id' => '[0-9]+', 'index' => '[0-9]+']);
        Route::get('continuity-purchases/{id}', [PartnerPortalController::class, 'purchaseShow'])->where('id', '[0-9]+');
    });
});

// Starpoint link hub -> SUW (contract 07 §4). No JWT: every call is HMAC
// signed (link.signature, key id `hub`, LINK_HUB_SECRET) and the POSTs are
// idempotent on event_id.
Route::prefix('v1/link')->middleware(['throttle:120,1', 'link.signature'])->group(function () {
    Route::get('members/{mobile}', [LinkController::class, 'member'])->where('mobile', '[0-9+\\- ]{10,20}');
    Route::post('partner-purchases', [LinkController::class, 'purchase']);
    Route::post('partner-purchases/reversals', [LinkController::class, 'reversal']);
});

//Common route for both admin and user panel (Option 1: auth with multiple guards)
Route::prefix('v1')->middleware('auth:jwt,userjwt')->group(function () {
    Route::get('auth-user', [JwtAuthController::class, 'AuthUser']);
    Route::patch('changepassword', [JwtAuthController::class, 'changePassword']);
    Route::patch('update-personal-details', [JwtAuthController::class, 'updatePersonalDetails']);
    Route::get('user-promoters/export/excel', [UserPromoterController::class, 'exportExcel']);
    Route::resource('user-promoters', UserPromoterController::class);
    Route::resource('referrals', ReferralController::class);
    Route::get('all-referrals', [ReferralController::class, 'allReferral']);
    Route::get('all-referrals/export/excel', [ReferralController::class, 'exportExcel']);
    Route::get('withdraws/export/excel', [WithdrawController::class, 'exportExcel']);
    Route::get('withdraws/export/filtered/excel', [WithdrawController::class, 'exportFilteredExcel']);
    Route::resource('withdraws', WithdrawController::class);
    Route::resource('youtube-channels', YoutubeController::class);
    Route::get('admin-bank-details', [AdminBankDetailController::class, 'getActive']);
});

// Omniware posts payment results here. No JWT: the response hash, signed with
// our SALT, is what OmniwareWebhookController checks.
Route::prefix('v1')->middleware('throttle:60,1')->group(function () {
    // Promoter plan payments: browser return, and the server-to-server
    // callback to set as "Payment Callback URL" in the Omniware dashboard.
    Route::post('payments/omniware/return', [OmniwareWebhookController::class, 'gatewayReturn']);
    Route::post('payments/omniware/callback', [OmniwareWebhookController::class, 'gatewayCallback']);
});

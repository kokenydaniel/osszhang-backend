<?php

use App\Http\Controllers\Api\AdminProductUpdateController;
use App\Http\Controllers\Api\AdminAnnouncementController;
use App\Http\Controllers\Api\AdminAuditLogController;
use App\Http\Controllers\Api\AdminWaitlistController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AdminFeatureController;
use App\Http\Controllers\Api\AdminHouseholdController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AdminWebhookController;
use App\Http\Controllers\Api\AIController;
use App\Http\Controllers\Api\AiReceiptController;
use App\Http\Controllers\Api\AIFinanceController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BankConnectionController;
use App\Http\Controllers\Api\BusinessDocumentController;
use App\Http\Controllers\Api\BusinessOrderController;
use App\Http\Controllers\Api\CronController;
use App\Http\Controllers\Api\DashboardAiCfoController;
use App\Http\Controllers\Api\FeedbackReportController;
use App\Http\Controllers\Api\AdminFeedbackReportController;
use App\Http\Controllers\Api\DebtController;
use App\Http\Controllers\Api\HelpAssistantController;
use App\Http\Controllers\Api\HouseholdController;
use App\Http\Controllers\Api\HouseholdInvitationController;
use App\Http\Controllers\Api\InflationController;
use App\Http\Controllers\Api\InsuranceController;
use App\Http\Controllers\Api\InvestmentController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\MeterController;
use App\Http\Controllers\Api\PasskeyController;
use App\Http\Controllers\Api\PocketMoneyController;
use App\Http\Controllers\Api\ProductUpdateController;
use App\Http\Controllers\Api\PushNotificationController;
use App\Http\Controllers\Api\ReceivableController;
use App\Http\Controllers\Api\RentalController;
use App\Http\Controllers\Api\RentalIncomeController;
use App\Http\Controllers\Api\RentalExpenseController;
use App\Http\Controllers\Api\SavingController;
use App\Http\Controllers\Api\SharingController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\UtilityAgentController;
use App\Http\Controllers\Api\UtilityWeatherController;
use App\Http\Controllers\Api\UtilityController;
use App\Http\Controllers\Api\UtilityDocumentController;
use App\Http\Controllers\Api\UtilityServiceController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Passkey (Face ID) login: usernameless/discoverable credentials.
// Public, rate-limited like password login. Password login above always
// remains as fallback; PASSKEYS_ENABLED=false turns these into 404s.
Route::post('/passkeys/login/options', [PasskeyController::class, 'loginOptions'])
    ->middleware('throttle:passkey-login');
Route::post('/passkeys/login', [PasskeyController::class, 'login'])
    ->middleware('throttle:passkey-login');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:register');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:register');
Route::get('/invitations/{token}', [HouseholdInvitationController::class, 'show'])->middleware('throttle:register');
Route::post('/invitations/{token}/accept', [HouseholdInvitationController::class, 'accept'])->middleware('throttle:register');

Route::post('/cron/shopify-sync', [CronController::class, 'shopifySync'])
    ->middleware('cron.secret');

Route::post('/cron/maintenance', [CronController::class, 'maintenance'])
    ->middleware('cron.secret');

Route::post('/cron/push-reminders', [CronController::class, 'pushReminders'])
    ->middleware('cron.secret');

// Daily Bank balance sync + consent-expiry reminders (Enable Banking).
// Deliberately separate from maintenance: calling this never triggers
// Shopify sync or the daily push summary.
Route::post('/cron/bank-sync', [CronController::class, 'bankSync'])
    ->middleware('cron.secret');

Route::middleware(['auth:sanctum', 'platform.admin'])->prefix('admin')->group(function () {
    Route::get('/households', [AdminHouseholdController::class, 'index']);
    Route::get('/households/{household}', [AdminHouseholdController::class, 'show']);
    Route::patch('/households/{household}/tier-grant', [AdminHouseholdController::class, 'updateTierGrant']);
    Route::patch('/households/{household}/ai-settings', [AdminHouseholdController::class, 'updateAiSettings']);
    Route::delete('/households/{household}', [AdminHouseholdController::class, 'destroy']);

    Route::get('/users', [AdminUserController::class, 'index']);
    Route::patch('/users/{user}/activate', [AdminUserController::class, 'activate']);
    Route::patch('/users/{user}/deactivate', [AdminUserController::class, 'deactivate']);
    Route::post('/users/{user}/impersonate', [AdminUserController::class, 'impersonate']);
    Route::patch('/users/{user}/tier-grant', [AdminUserController::class, 'updateTierGrant']);
    Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword']);

    Route::get('/features', [AdminFeatureController::class, 'index']);
    Route::patch('/features/{key}', [AdminFeatureController::class, 'update']);

    Route::get('/audit-logs', [AdminAuditLogController::class, 'index']);

    // Registration waitlist: public sign-ups land here first; only a
    // platform admin approval creates the user + household.
    Route::get('/waitlist', [AdminWaitlistController::class, 'index']);
    Route::post('/waitlist/{id}/approve', [AdminWaitlistController::class, 'approve'])->whereNumber('id');
    Route::post('/waitlist/{id}/reject', [AdminWaitlistController::class, 'reject'])->whereNumber('id');
    Route::get('/webhooks', [AdminWebhookController::class, 'index']);
    Route::post('/webhooks', [AdminWebhookController::class, 'store']);
    Route::delete('/webhooks/{webhook}', [AdminWebhookController::class, 'destroy']);

    Route::get('/announcements', [AdminAnnouncementController::class, 'index']);
    Route::post('/announcements', [AdminAnnouncementController::class, 'store']);
    Route::put('/announcements/{announcement}', [AdminAnnouncementController::class, 'update']);
    Route::delete('/announcements/{announcement}', [AdminAnnouncementController::class, 'destroy']);
    Route::patch('/announcements/{announcement}/toggle', [AdminAnnouncementController::class, 'toggle']);

    Route::get('/product-updates', [AdminProductUpdateController::class, 'index']);
    Route::post('/product-updates', [AdminProductUpdateController::class, 'store']);
    Route::put('/product-updates/{productUpdate}', [AdminProductUpdateController::class, 'update']);
    Route::delete('/product-updates/{productUpdate}', [AdminProductUpdateController::class, 'destroy']);
    Route::patch('/product-updates/{productUpdate}/toggle', [AdminProductUpdateController::class, 'toggle']);

    Route::get('/feedback-reports/attention-count', [AdminFeedbackReportController::class, 'attentionCount']);
    Route::get('/feedback-reports', [AdminFeedbackReportController::class, 'index']);
    Route::get('/feedback-reports/{feedbackReport}', [AdminFeedbackReportController::class, 'show']);
    Route::post('/feedback-reports/{feedbackReport}/messages', [AdminFeedbackReportController::class, 'storeMessage']);
    Route::patch('/feedback-reports/{feedbackReport}', [AdminFeedbackReportController::class, 'update']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/feedback-reports/mine', [FeedbackReportController::class, 'index']);
    Route::get('/feedback-reports/attachments/{attachment}/download', [FeedbackReportController::class, 'downloadAttachment']);
    Route::get('/feedback-reports/{feedbackReport}', [FeedbackReportController::class, 'show']);
    Route::post('/feedback-reports/{feedbackReport}/messages', [FeedbackReportController::class, 'storeMessage']);
    Route::post('/feedback-reports', [FeedbackReportController::class, 'store']);
    Route::post('/help/assistant', [HelpAssistantController::class, 'chat'])->middleware('throttle:help-assistant');
});

Route::middleware(['auth:sanctum', 'household.editor'])->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/me', [AuthController::class, 'update']);
    Route::post('/me/change-password', [AuthController::class, 'changePassword']);

    // Own passkeys (Face ID) management. Under /me so reader-role
    // members can manage their own devices too (household.editor
    // exempts api/me/*); every query is scoped to the caller.
    Route::get('/me/passkeys', [PasskeyController::class, 'index'])
        ->middleware('throttle:passkey-manage');
    Route::post('/me/passkeys/options', [PasskeyController::class, 'registrationOptions'])
        ->middleware('throttle:passkey-manage');
    Route::post('/me/passkeys', [PasskeyController::class, 'store'])
        ->middleware('throttle:passkey-manage');
    Route::delete('/me/passkeys/{passkeyId}', [PasskeyController::class, 'destroy'])
        ->middleware('throttle:passkey-manage')
        ->whereNumber('passkeyId');
    Route::post('/me/product-updates/{productUpdate}/dismiss', [ProductUpdateController::class, 'dismiss']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Per-user/per-device push settings. Same group as /me; the
    // household.editor middleware exempts these (like /me) because they
    // only touch the caller's own preferences/devices, so reader-role
    // members can manage their own notifications too.
    Route::get('/push-notifications/config', [PushNotificationController::class, 'config']);
    Route::put('/push-notifications/preferences', [PushNotificationController::class, 'updatePreferences']);
    Route::post('/push-notifications/subscriptions', [PushNotificationController::class, 'storeSubscription']);
    Route::delete('/push-notifications/subscriptions', [PushNotificationController::class, 'destroySubscription']);
    Route::post('/push-notifications/test', [PushNotificationController::class, 'test']);

    // Household audit log (newest first; partial members are blocked
    // by the household.editor middleware and the controller).
    Route::get('/audit-logs', [AuditLogController::class, 'index']);

    Route::get('/household', [HouseholdController::class, 'show']);
    Route::put('/household', [HouseholdController::class, 'update']);
    Route::delete('/household', [HouseholdController::class, 'destroy']);
    Route::put('/household/categories', [HouseholdController::class, 'updateCategories']);
    Route::put('/household/code', [HouseholdController::class, 'updateInviteCode']);
    Route::post('/household/members', [HouseholdController::class, 'addMember']);
    Route::put('/household/members/{member}', [HouseholdController::class, 'updateMember']);
    Route::delete('/household/members/{member}', [HouseholdController::class, 'deleteMember']);
    Route::get('/household/sharing', [SharingController::class, 'showSharing']);
    Route::put('/household/sharing', [SharingController::class, 'updateSharing']);
    Route::get('/settlements', [SharingController::class, 'settlements']);
    Route::post('/settlements', [SharingController::class, 'storeSettlement']);
    Route::get('/household/invitations', [HouseholdInvitationController::class, 'index']);
    Route::post('/household/invitations', [HouseholdInvitationController::class, 'store']);
    Route::delete('/household/invitations/{id}', [HouseholdInvitationController::class, 'destroy'])->whereNumber('id');

    Route::apiResource('wallets', WalletController::class)->except(['show']);
    Route::put('/wallets/{wallet}/manual-balance', [WalletController::class, 'updateManualBalance']);

    // Bank balance sync (Enable Banking). Status stays readable when the
    // server side is not configured yet (setup steps + redirect URL);
    // the action endpoints answer 503 bank_not_configured then.
    Route::get('/bank/status', [BankConnectionController::class, 'status']);
    Route::get('/bank/aspsps', [BankConnectionController::class, 'aspsps'])
        ->middleware('throttle:bank-sync');
    Route::post('/bank/auth', [BankConnectionController::class, 'auth'])
        ->middleware('throttle:bank-sync');
    Route::post('/bank/callback', [BankConnectionController::class, 'callback'])
        ->middleware('throttle:bank-sync');
    Route::post('/bank/sync', [BankConnectionController::class, 'sync'])
        ->middleware('throttle:bank-sync');
    Route::post('/bank/manual-override', [BankConnectionController::class, 'manualOverride'])
        ->middleware('throttle:bank-sync');
    Route::delete('/bank/connection', [BankConnectionController::class, 'destroy'])
        ->middleware('throttle:bank-sync');

    Route::get('/subscription/billing', [SubscriptionController::class, 'billing']);
    Route::get('/subscription/invoices/{invoice}/download', [SubscriptionController::class, 'downloadInvoice']);
    Route::post('/subscription/checkout', [SubscriptionController::class, 'checkout']);
    Route::get('/subscription/portal', [SubscriptionController::class, 'portal']);

    Route::get('/transactions/goal-rows', [TransactionController::class, 'goalRows']);
    Route::apiResource('transactions', TransactionController::class);
    Route::post('/transactions/clone', [TransactionController::class, 'cloneMonth']);
    Route::post('/transactions/{transaction}/items', [TransactionController::class, 'addItem']);
    Route::put('/transactions/{transaction}/items/{item}', [TransactionController::class, 'updateItem']);
    Route::delete('/transactions/{transaction}/items/{item}', [TransactionController::class, 'deleteItem']);

    Route::middleware('tier.module:utilities')->group(function () {
        // Unified Rezsi és közművek: services, document extraction and
        // the deterministic agent. Declared before the utilities
        // resource so "services"/"documents"/"agent" are not captured
        // as a bill id. Document AI is premium + throttled like the
        // AI receipt; the agent overview itself makes no AI call.
        Route::get('/utilities/services', [UtilityServiceController::class, 'index']);
        Route::post('/utilities/services', [UtilityServiceController::class, 'store']);
        Route::put('/utilities/services/{id}', [UtilityServiceController::class, 'update'])->whereNumber('id');
        Route::delete('/utilities/services/{id}', [UtilityServiceController::class, 'destroy'])->whereNumber('id');
        Route::middleware(['premium.ai', 'throttle:ai'])->group(function () {
            Route::get('/utilities/documents/usage', [UtilityDocumentController::class, 'usage']);
            Route::post('/utilities/documents/extract', [UtilityDocumentController::class, 'extract'])
                ->middleware('throttle:ai-generate');
            Route::post('/utilities/documents/{id}/attach', [UtilityDocumentController::class, 'attach'])
                ->whereNumber('id');
            Route::post('/utilities/documents/{id}/undo-link', [UtilityDocumentController::class, 'undoLink'])
                ->whereNumber('id');
        });
        Route::get('/utilities/weather/locations', [UtilityWeatherController::class, 'locations']);
        Route::put('/utilities/weather/location', [UtilityWeatherController::class, 'updateLocation']);
        Route::get('/utilities/weather/meters/{meter}/monthly', [UtilityWeatherController::class, 'monthly'])->whereNumber('meter');
        Route::get('/utilities/agent/overview', [UtilityAgentController::class, 'overview']);
        Route::post('/utilities/agent/tasks/{id}/approve', [UtilityAgentController::class, 'approve'])->whereNumber('id');
        Route::post('/utilities/agent/tasks/{id}/dismiss', [UtilityAgentController::class, 'dismiss'])->whereNumber('id');
        Route::post('/utilities/agent/tasks/{id}/snooze', [UtilityAgentController::class, 'snooze'])->whereNumber('id');
        Route::post('/utilities/agent/tasks/{id}/undo', [UtilityAgentController::class, 'undo'])->whereNumber('id');
        // Duplicate merge + undo, declared before the utilities
        // resource so "merges" is not captured as a bill id.
        Route::post('/utilities/merges/{mergeId}/undo', [UtilityController::class, 'undoMerge'])->whereNumber('mergeId');
        Route::post('/utilities/{keepId}/merge-duplicate', [UtilityController::class, 'mergeDuplicate'])->whereNumber('keepId');
        Route::post('/utilities/clone', [UtilityController::class, 'cloneMonth']);
        Route::post('/utilities/settlement', [UtilityController::class, 'settleMonth']);
        Route::delete('/utilities/settlement', [UtilityController::class, 'unsettleMonth']);
        Route::apiResource('utilities', UtilityController::class);
    });

    Route::middleware('tier.module:meters')->group(function () {
        Route::apiResource('meters', MeterController::class);
        Route::post('/meters/{meter}/readings', [MeterController::class, 'addReading']);
        Route::put('/meters/{meter}/readings/{reading}', [MeterController::class, 'updateReading']);
        Route::delete('/meters/{meter}/readings/{reading}', [MeterController::class, 'deleteReading']);
        Route::delete('/meters/{meter}/readings', [MeterController::class, 'bulkDeleteReadings']);
    });

    Route::middleware('tier.module:business')->group(function () {
        Route::post('/business-orders/shopify-import', [BusinessOrderController::class, 'shopifyImport'])
            ->middleware('tier.feature:shopify_import');
        Route::post('/business-orders/woocommerce-import', [BusinessOrderController::class, 'woocommerceImport'])
            ->middleware(['tier.feature:shopify_import', 'platform.feature:enable_woocommerce_import']);
        Route::post('/business-orders/unas-import', [BusinessOrderController::class, 'unasImport'])
            ->middleware(['tier.feature:shopify_import', 'platform.feature:enable_unas_import']);
        Route::apiResource('business-orders', BusinessOrderController::class);

        Route::middleware('platform.feature:enable_attachments')->group(function () {
            Route::get('/business-documents', [BusinessDocumentController::class, 'index']);
            Route::post('/business-documents', [BusinessDocumentController::class, 'store']);
            Route::post('/business-documents/sumup-import', [BusinessDocumentController::class, 'sumupImport'])
                ->middleware('tier.feature:sumup_import');
            Route::get('/business-documents/bundle', [BusinessDocumentController::class, 'bundle']);
            Route::get('/business-documents/{businessDocument}/download', [BusinessDocumentController::class, 'download']);
            Route::delete('/business-documents/{businessDocument}', [BusinessDocumentController::class, 'destroy']);
        });
    });

    Route::middleware('tier.module:pocket_money')->group(function () {
        Route::post('pocket-money/apply-interest', [PocketMoneyController::class, 'applyInterest']);
        Route::apiResource('pocket-money', PocketMoneyController::class)->except(['show']);
    });

    Route::middleware('tier.module:insurance')->group(function () {
        Route::apiResource('insurance-policies', InsuranceController::class)->except(['show']);
    });

    Route::middleware('tier.module:rental')->group(function () {
        Route::get('rental-properties/export', [RentalController::class, 'export']);
        Route::apiResource('rental-properties', RentalController::class);
        Route::apiResource('rental-income-entries', RentalIncomeController::class)->only(['store', 'update', 'destroy']);
        Route::apiResource('rental-expenses', RentalExpenseController::class)->only(['store', 'update', 'destroy']);
    });

    Route::middleware('tier.module:receivables')->group(function () {
        Route::get('receivables', [ReceivableController::class, 'index']);
        Route::post('receivables/contacts', [ReceivableController::class, 'storeContact']);
        Route::patch('receivables/contacts/{receivable_contact}', [ReceivableController::class, 'updateContact']);
        Route::delete('receivables/contacts/{receivable_contact}', [ReceivableController::class, 'destroyContact']);
        Route::post('receivables/contacts/{receivable_contact}/entries', [ReceivableController::class, 'storeEntry']);
        Route::patch('receivables/entries/{receivable_entry}', [ReceivableController::class, 'updateEntry']);
        Route::delete('receivables/entries/{receivable_entry}', [ReceivableController::class, 'destroyEntry']);
    });

    Route::middleware(['platform.feature:enable_attachments'])->group(function () {
        Route::get('/transactions/{transaction}/attachments', [AttachmentController::class, 'indexForTransaction']);
        Route::post('/transactions/{transaction}/attachments', [AttachmentController::class, 'storeForTransaction']);
        Route::get('/ledger-entries/{ledgerEntry}/attachments', [AttachmentController::class, 'indexForLedgerEntry']);
        Route::post('/ledger-entries/{ledgerEntry}/attachments', [AttachmentController::class, 'storeForLedgerEntry']);
        Route::get('/transactions/{transaction}/budget-items/attachments', [AttachmentController::class, 'indexForBudgetLedgerItem']);
        Route::post('/transactions/{transaction}/budget-items/attachments', [AttachmentController::class, 'storeForBudgetLedgerItem']);
        Route::get('/insurance-policies/{insurancePolicy}/attachments', [AttachmentController::class, 'indexForInsurancePolicy'])
            ->middleware('tier.module:insurance');
        Route::post('/insurance-policies/{insurancePolicy}/attachments', [AttachmentController::class, 'storeForInsurancePolicy'])
            ->middleware('tier.module:insurance');
        Route::get('/rental-properties/{rental_property}/attachments', [AttachmentController::class, 'indexForRentalProperty'])
            ->middleware('tier.module:rental');
        Route::post('/rental-properties/{rental_property}/attachments', [AttachmentController::class, 'storeForRentalProperty'])
            ->middleware('tier.module:rental');
        Route::get('/debts/{debt}/attachments', [AttachmentController::class, 'indexForDebt'])
            ->middleware('tier.module:debts');
        Route::post('/debts/{debt}/attachments', [AttachmentController::class, 'storeForDebt'])
            ->middleware('tier.module:debts');
        Route::get('/attachments/{attachment}/download', [AttachmentController::class, 'download']);
        Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy']);
    });

    Route::middleware('tier.module:debts')->group(function () {
        // Common debt-payment record: instalments from the budget page
        // and extra payments from the debts page write the same row.
        Route::post('/debts/{id}/payments', [DebtController::class, 'storePayment'])
            ->whereNumber('id');
        Route::patch('/debts/{id}/payments/{paymentId}', [DebtController::class, 'updatePayment'])
            ->whereNumber('id')->whereUuid('paymentId');
        Route::delete('/debts/{id}/payments/{paymentId}', [DebtController::class, 'destroyPayment'])
            ->whereNumber('id')->whereUuid('paymentId');
        Route::post('/debts/{id}/duplicate-warnings/dismiss', [DebtController::class, 'dismissDuplicateWarning'])
            ->whereNumber('id');
        Route::apiResource('debts', DebtController::class);
    });

    Route::middleware('tier.module:savings')->group(function () {
        // Before the resource so "inflation" is not captured as a saving id.
        Route::get('/savings/inflation', [InflationController::class, 'latest']);
        Route::apiResource('savings', SavingController::class);
        Route::post('/savings/{saving}/entries', [SavingController::class, 'addEntry']);
        Route::put('/savings/{saving}/entries/{entry}', [SavingController::class, 'updateEntry']);
        Route::delete('/savings/{saving}/entries/{entry}', [SavingController::class, 'deleteEntry']);
        Route::put('/savings/{saving}/monthly-contribution', [SavingController::class, 'upsertMonthlyContribution']);
        Route::apiResource('investments', InvestmentController::class);
    });

    Route::middleware(['tier.feature:ai', 'platform.feature:enable_ai_utility_anomaly', 'throttle:ai'])
        ->get('/ai/v1/utilities/anomalies', [AIFinanceController::class, 'utilityAnomalies']);

    Route::middleware(['premium.ai', 'throttle:ai'])->group(function () {
        Route::post('/ai/query', [AIController::class, 'query'])->middleware('throttle:ai-generate');

        // AI receipt extraction: photo in, extracted fields + pending
        // receiptId out; attach links the stored image to the item so
        // it stays with it (existing attachment list/download).
        Route::get('/ai/receipts/usage', [AiReceiptController::class, 'usage']);
        Route::post('/ai/receipts/extract', [AiReceiptController::class, 'extract'])->middleware('throttle:ai-generate');
        Route::post('/ai/receipts/{id}/attach', [AiReceiptController::class, 'attach'])->whereNumber('id');

        Route::prefix('ai/v1')->group(function () {
            Route::post('/transactions/auto-categorize', [AIFinanceController::class, 'autoCategorizeTransaction'])->middleware('throttle:ai-generate');
            Route::get('/budget/overspend-root-cause', [AIFinanceController::class, 'overspendRootCause']);
            Route::get('/budget/cashflow-forecast', [AIFinanceController::class, 'cashflowForecast']);
            Route::post('/savings/recommendations', [AIFinanceController::class, 'savingsRecommendations'])->middleware('throttle:ai-generate');
            Route::post('/debts/optimize', [AIFinanceController::class, 'optimizeDebts'])->middleware('throttle:ai-generate');
            Route::get('/dashboard/weekly-briefing', [AIFinanceController::class, 'weeklyBriefing'])
                ->middleware('platform.feature:enable_ai_weekly_briefing');
            Route::get('/budget/payment-priority', [AIFinanceController::class, 'paymentPriority'])
                ->middleware('platform.feature:enable_ai_payment_priority');
            Route::get('/budget/vat-estimate', [AIFinanceController::class, 'vatEstimate'])
                ->middleware('platform.feature:enable_ai_vat_estimate');
            Route::get('/budget/cost-reduction', [AIFinanceController::class, 'costReductionSuggestions'])
                ->middleware('platform.feature:enable_ai_cost_reduction');
        });

        Route::middleware(['platform.feature:enable_ai_cfo', 'throttle:ai-generate'])->post('/dashboard/ai-cfo', DashboardAiCfoController::class);

    });
});

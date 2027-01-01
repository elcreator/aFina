<?php

use Elcreator\aFina\Manager\ModuleController;
use Illuminate\Support\Facades\Route;

/**
 * The manager module's routes, included by `registerRoutingModule()` inside a group that already
 * carries the `modules/{md5 of the module name}` prefix, the `mgr` middleware (manager session and
 * VerifyCsrfToken, which fails closed: every POST needs `_token`) and the module ACL. Reads are GET,
 * every change is a POST, except the OAuth callback (at the end).
 */

Route::get('/', [ModuleController::class, 'index'])->name('afina.manager.index');
Route::get('/documents/file', [ModuleController::class, 'documentFile'])->name('afina.manager.document_file');

Route::post('/deliveries/redeliver', [ModuleController::class, 'redeliver'])->name('afina.manager.redeliver');
Route::post('/deliveries/ignore', [ModuleController::class, 'ignore'])->name('afina.manager.ignore');
Route::post('/deliveries/retry-now', [ModuleController::class, 'retryNow'])->name('afina.manager.retry_now');
Route::post('/deliveries/retry', [ModuleController::class, 'retryCode'])->name('afina.manager.retry_code');
Route::post('/deliveries/wake', [ModuleController::class, 'wake'])->name('afina.manager.wake');
Route::post('/mappings/save', [ModuleController::class, 'mappingSave'])->name('afina.manager.mapping_save');
Route::post('/mappings/delete', [ModuleController::class, 'mappingDelete'])->name('afina.manager.mapping_delete');
Route::post('/consumers/pause', [ModuleController::class, 'consumerPause'])->name('afina.manager.consumer_pause');
Route::post('/consumers/resume', [ModuleController::class, 'consumerResume'])->name('afina.manager.consumer_resume');
Route::post('/payment-methods/add', [ModuleController::class, 'paymentMethodAdd'])->name('afina.manager.payment_method_add');
Route::post('/scommerce/backfill', [ModuleController::class, 'backfillStart'])->name('afina.manager.backfill_start');
Route::post('/scommerce/backfill/retry-failed', [ModuleController::class, 'backfillRetryFailed'])->name('afina.manager.backfill_retry_failed');
Route::post('/scommerce/backfill/cancel', [ModuleController::class, 'backfillCancel'])->name('afina.manager.backfill_cancel');
Route::post('/connections/save', [ModuleController::class, 'connectionSave'])->name('afina.manager.connection_save');
Route::post('/connections/test', [ModuleController::class, 'connectionTest'])->name('afina.manager.connection_test');
Route::post('/payments/refund-requests/approve', [ModuleController::class, 'refundRequestApprove'])->name('afina.manager.refund_request_approve');
Route::post('/payments/cancel', [ModuleController::class, 'paymentCancel'])->name('afina.manager.payment_cancel');
Route::post('/payments/look-up', [ModuleController::class, 'paymentLookUp'])->name('afina.manager.payment_look_up');
Route::post('/payments/check', [ModuleController::class, 'paymentCheck'])->name('afina.manager.payment_check');
Route::post('/payments/external-money/report', [ModuleController::class, 'externalMoneyReport'])->name('afina.manager.external_money_report');
Route::post('/payments/refund-requests/reject', [ModuleController::class, 'refundRequestReject'])->name('afina.manager.refund_request_reject');
Route::post('/documents/deadlines/waive', [ModuleController::class, 'deadlineWaive'])->name('afina.manager.deadline_waive');
Route::post('/documents/corrections/settle', [ModuleController::class, 'correctionSettle'])->name('afina.manager.correction_settle');
Route::post('/documents/corrections/record', [ModuleController::class, 'correctionRecord'])->name('afina.manager.correction_record');
Route::post('/documents/corrections/abandon', [ModuleController::class, 'correctionAbandon'])->name('afina.manager.correction_abandon');
Route::post('/documents/corrections/move', [ModuleController::class, 'correctionMove'])->name('afina.manager.correction_move');
Route::post('/documents/corrections/release', [ModuleController::class, 'correctionRelease'])->name('afina.manager.correction_release');
Route::post('/setup/advice', [ModuleController::class, 'adviceRecord'])->name('afina.manager.advice_record');
Route::post('/setup/questions/draft', [ModuleController::class, 'questionsDraft'])->name('afina.manager.questions_draft');
Route::post('/setup/questions/edit', [ModuleController::class, 'questionsEdit'])->name('afina.manager.questions_edit');
Route::post('/setup/questions/share', [ModuleController::class, 'questionsShare'])->name('afina.manager.questions_share');
Route::post('/setup/questions/revoke', [ModuleController::class, 'questionsRevoke'])->name('afina.manager.questions_revoke');
// Shows the page to print; a POST because the export is recorded.
Route::post('/setup/questions/print', [ModuleController::class, 'questionsPrint'])->name('afina.manager.questions_print');
Route::post('/setup/questions/offline', [ModuleController::class, 'questionsOffline'])->name('afina.manager.questions_offline');
Route::post('/setup/questions/accept', [ModuleController::class, 'questionsAccept'])->name('afina.manager.questions_accept');
Route::post('/setup/questions/reject', [ModuleController::class, 'questionsReject'])->name('afina.manager.questions_reject');
Route::post('/setup/questions/undo', [ModuleController::class, 'questionsUndo'])->name('afina.manager.questions_undo');
Route::post('/setup/questions/disagree', [ModuleController::class, 'questionsDisagree'])->name('afina.manager.questions_disagree');
Route::post('/obligations/fulfil', [ModuleController::class, 'obligationFulfil'])->name('afina.manager.obligation_fulfil');
Route::post('/obligations/reopen', [ModuleController::class, 'obligationReopen'])->name('afina.manager.obligation_reopen');
Route::post('/reviews/resolve', [ModuleController::class, 'reviewResolve'])->name('afina.manager.review_resolve');
Route::post('/reviews/dismiss', [ModuleController::class, 'reviewDismiss'])->name('afina.manager.review_dismiss');
Route::post('/reviews/act', [ModuleController::class, 'reviewAct'])->name('afina.manager.review_act');
Route::post('/reviews/ledger/open', [ModuleController::class, 'ledgerOpen'])->name('afina.manager.ledger_open');
Route::post('/reviews/ledger/withdraw', [ModuleController::class, 'ledgerWithdraw'])->name('afina.manager.ledger_withdraw');
Route::post('/reviews/ledger/recheck', [ModuleController::class, 'ledgerRecheck'])->name('afina.manager.ledger_recheck');
Route::post('/reviews/capture/confirm', [ModuleController::class, 'captureConfirm'])->name('afina.manager.capture_confirm');
Route::post('/reviews/preview', [ModuleController::class, 'reviewPreview'])->name('afina.manager.review_preview');
// Changes nothing; a POST so that no link, reload or other site can have personal values read.
Route::post('/reviews/personal', [ModuleController::class, 'reviewPersonal'])->name('afina.manager.review_personal');
Route::post('/setup/check', [ModuleController::class, 'setupCheck'])->name('afina.manager.setup_check');
Route::post('/issuers/rules', [ModuleController::class, 'issuerRules'])->name('afina.manager.issuer_rules');
Route::post('/email/preview', [ModuleController::class, 'emailPreview'])->name('afina.manager.email_preview');
Route::post('/email/test', [ModuleController::class, 'emailTest'])->name('afina.manager.email_test');
Route::post('/email/resend', [ModuleController::class, 'emailResend'])->name('afina.manager.email_resend');
Route::post('/email/was-sent', [ModuleController::class, 'emailWasSent'])->name('afina.manager.email_was_sent');
Route::post('/settings/preview', [ModuleController::class, 'settingPreview'])->name('afina.manager.setting_preview');
Route::post('/settings/confirm', [ModuleController::class, 'settingConfirm'])->name('afina.manager.setting_confirm');
Route::post('/settings/cancel', [ModuleController::class, 'settingCancel'])->name('afina.manager.setting_cancel');
Route::post('/issuers/plan-cancel', [ModuleController::class, 'issuerPlanCancel'])->name('afina.manager.issuer_plan_cancel');
Route::post('/issuers/assign', [ModuleController::class, 'issuerAssign'])->name('afina.manager.issuer_assign');
Route::post('/connections/oauth/connect', [ModuleController::class, 'oauthConnect'])->name('afina.manager.oauth_connect');
// The one GET that changes something: the public afina/oauth/callback page (or, for a redirect URI of an earlier
// version, the provider) sends the manager's browser back here with the session cookie
// (SameSite=Lax), so it runs as the manager who started, and the one-time state must belong to that manager.
Route::get('/oauth/callback', [ModuleController::class, 'oauthCallback'])->name('afina.manager.oauth_callback');
Route::get('/oauth/done', [ModuleController::class, 'oauthDone'])->name('afina.manager.oauth_done');
// Last: a refused form is answered on its own POST address, which the manager keeps in the browser's address. Reloading
// it opens the tab again, and changes nothing.
Route::get('/{section}/{action}', [ModuleController::class, 'reload'])->where(['section' => '[a-z-]+', 'action' => '[a-z/-]+'])->name('afina.manager.reload');

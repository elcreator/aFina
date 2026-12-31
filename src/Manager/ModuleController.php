<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\BuyerMailAdmin;
use Elcreator\aFina\Admin\ConnectionAdmin;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\aFinaServiceProvider;
use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailReviews;
use Elcreator\aFina\BuyerMail\BuyerMailSetting;
use Elcreator\aFina\BuyerMail\MailTemplateSetting;
use Elcreator\aFina\Delivery\DeliveryLane;
use Elcreator\aFina\Documents\Issuers\IssuerRules;
use Elcreator\aFina\Periods\AgentNoticeSetting;
use Elcreator\aFina\Periods\BusinessZoneSetting;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The aFina module in the manager: server-rendered pages over {@see Operations}, the same calls
 * the AI agent tools make. A page decides nothing itself: permissions, argument checks, the
 * allowlist of shown fields and the audit trail (`manager:<id>`) are those of Operations. The
 * identity is the manager session only; CSRF is checked by the `mgr` middleware of the module
 * routes. The only money action is the decision on a refund request (afina_refund); direct refunds and captures are
 * not offered. Decisions about corrections (afina_refund too) record what happened and move no money.
 *
 * A change answers with a redirect to the tab it came from and a notice code, or renders that tab
 * again with the refusal.
 */
final class ModuleController
{
    public const TABS = ['overview', 'setup', 'connections', 'deliveries', 'mappings', 'payments', 'documents', 'issuers', 'email', 'settings', 'obligations', 'reviews', 'consumers', 'scommerce'];

    /** Query parameters each tab keeps in its links and after a change. */
    public const FILTERS = [
        'overview' => [],
        'setup' => ['environment', 'connection', 'status', 'request'],
        'connections' => ['add', 'edit'],
        'deliveries' => ['consumer', 'status', 'code', 'order', 'page', 'delivery'],
        'mappings' => ['connection'],
        'payments' => ['order', 'status', 'page', 'request_status', 'request_page'],
        'documents' => ['order', 'number', 'deadline', 'changed', 'page'],
        'issuers' => ['environment', 'edit', 'order'],
        'email' => ['purpose', 'language', 'log_environment', 'log_purpose', 'log_status', 'log_order', 'log_document', 'page',
            'mails_package', 'mails_order', 'mails_page'],
        'obligations' => ['source', 'state', 'entity', 'connection', 'environment', 'order', 'period', 'code', 'page'],
        'settings' => ['before', 'change'],
        'reviews' => ['source', 'code', 'page', 'case', 'details_page', 'captures_after', 'ledgers_page'],
        'consumers' => [],
        'scommerce' => ['from', 'to', 'status', 'ids', 'preview'],
    ];

    /** A change on these tabs may settle a finding of the setup checks. */
    private const SETTING_TABS = ['connections', 'mappings', 'issuers', 'reviews', 'consumers'];

    /** Forms saved through the settings' own decision, without a save of their own. */
    private const STORED_FORMS = ['agent_notice', 'business_zone', 'buyer_mail', 'buyer_mail_template'];

    /** What a successful change may report; anything else in the query is ignored. */
    public const NOTICES = ['redelivered', 'ignored', 'mapping_saved', 'mapping_deleted', 'paused', 'resumed', 'method_added', 'method_exists',
        'retried_now', 'already_due', 'retried', 'woken', 'backfill_started', 'backfill_cancelled', 'backfill_retry_started',
        'connection_create', 'connection_update', 'connection_credentials', 'connection_disable', 'connection_enable', 'connection_delete', 'connection_test',
        'deadline_waived', 'correction_settled', 'correction_recorded', 'correction_abandoned', 'correction_moved', 'correction_released', 'correction_handed_over', 'obligation_fulfilled', 'obligation_reopened', 'review_resolved', 'review_dismissed', 'review_acted', 'ledger_opened', 'ledger_open_already', 'ledger_withdrawn', 'ledger_withdrawn_already', 'ledger_rechecked', 'capture_confirmed', 'capture_confirmed_already', 'capture_reversed', 'capture_reversed_already', 'issuer_rules_saved', 'issuer_rules_applied', 'issuer_rules_planned', 'issuer_plan_cancelled', 'setup_checked', 'advice_recorded', 'questions_drafted', 'questions_edited', 'questions_shared', 'questions_revoked',
        'questions_offline', 'questions_offline_same', 'questions_accepted', 'questions_applied', 'questions_planned', 'questions_rejected', 'issuer_assigned', 'setting_applied', 'setting_planned', 'setting_reverted', 'setting_cancelled', 'refund_request_approved', 'refund_request_refunded', 'refund_request_failed', 'refund_request_rejected',
        'external_money_adopted', 'external_money_matched', 'external_money_unchanged', 'external_money_review', 'external_money_own_export',
        'external_money_declined', 'external_money_changed',
        'payment_cancel_canceled', 'payment_cancel_captured', 'payment_cancel_failed', 'payment_cancel_unknown', 'payment_cancel_busy',
        'payment_look_up_found', 'payment_look_up_ended', 'payment_look_up_failed', 'payment_look_up_unclear', 'payment_check_changed', 'payment_check_unchanged',
        'buyer_mail_test_sent', 'buyer_mail_resent', 'buyer_mail_was_sent'];

    public function index(Request $request): HttpResponse
    {
        return $this->page($request, $request->query->all());
    }

    /** The address of a form, opened as a page: to the tab the form is on. */
    public function reload(Request $request, string $section): HttpResponse
    {
        $tab = $section === 'payment-methods' ? 'connections' : $section;

        return new RedirectResponse(self::moduleUrl($request) . (in_array($tab, self::TABS, true) ? '?' . http_build_query(['tab' => $tab]) : ''), 303, ['Cache-Control' => 'no-store']);
    }

    public function redeliver(Request $request): HttpResponse
    {
        return $this->change($request, 'deliveries', static fn (Operations $o, array $in) => [
            $o->redeliver(self::pick($in, ['delivery', 'reason'])), 'redelivered',
        ]);
    }

    public function ignore(Request $request): HttpResponse
    {
        return $this->change($request, 'deliveries', static fn (Operations $o, array $in) => [
            $o->ignore(self::pick($in, ['delivery', 'reason', 'confirm'])), 'ignored',
        ]);
    }

    public function retryNow(Request $request): HttpResponse
    {
        return $this->change($request, 'deliveries', static function (Operations $o, array $in) {
            $result = $o->deliveryRetryNow(self::pick($in, ['delivery', 'reason']));

            return [$result, $result['changed'] ? 'retried_now' : 'already_due'];
        });
    }

    public function retryCode(Request $request): HttpResponse
    {
        return $this->change($request, 'deliveries', static function (Operations $o, array $in) {
            $result = $o->deliveriesRetry(self::pick($in, ['code', 'consumer', 'subject', 'reason']));

            return [$result, 'retried', $result['retried']];
        });
    }

    public function wake(Request $request): HttpResponse
    {
        return $this->change($request, 'deliveries', static function (Operations $o, array $in) {
            $result = $o->deliveriesWake(self::pick($in, ['subject', 'consumer', 'reason']));

            return [$result, 'woken', $result['woken']];
        });
    }

    public function mappingSave(Request $request): HttpResponse
    {
        return $this->change($request, 'mappings', static function (Operations $o, array $in) {
            $args = self::pick($in, ['connection', 'domain', 'key', 'source', 'value', 'json', 'reason']);

            if (isset($in['expected_revision']) && is_scalar($in['expected_revision']) && (string) $in['expected_revision'] !== '') {
                $args['expected_revision'] = (string) $in['expected_revision'];
            }

            $saved = $o->mappingSave($args);

            return [$saved, 'mapping_saved', (int) $saved['requeued']];
        });
    }

    public function mappingDelete(Request $request): HttpResponse
    {
        return $this->change($request, 'mappings', static fn (Operations $o, array $in) => [
            $o->mappingDelete(self::pick($in, ['connection', 'domain', 'key', 'source', 'expected_revision', 'reason', 'confirm'])), 'mapping_deleted',
        ]);
    }

    /** An operator pause holds the history lane only; live deliveries pause by themselves while a service is down. */
    public function consumerPause(Request $request): HttpResponse
    {
        return $this->change($request, 'consumers', static fn (Operations $o, array $in) => [
            $o->consumerPause(self::pick($in, ['consumer', 'reason']) + ['lane' => DeliveryLane::HISTORY]), 'paused',
        ]);
    }

    public function consumerResume(Request $request): HttpResponse
    {
        return $this->change($request, 'consumers', static fn (Operations $o, array $in) => [
            $o->consumerResume(self::pick($in, ['consumer', 'lane', 'reason'])), 'resumed',
        ]);
    }

    public function paymentMethodAdd(Request $request): HttpResponse
    {
        return $this->change($request, 'connections', static function (Operations $o, array $in) {
            $added = $o->paymentMethodAdd(self::pick($in, ['connection', 'method', 'reason']));

            return [$added, $added['payment_method']['created'] ? 'method_added' : 'method_exists'];
        });
    }

    /** Starts sending existing sCommerce orders, after the count the form came from and a confirmation. */
    public function backfillStart(Request $request): HttpResponse
    {
        return $this->change($request, 'scommerce', static fn (Operations $o, array $in) => [
            $o->scommerceBackfill(self::pick($in, ['from', 'to', 'status', 'ids', 'reason', 'confirm'])), 'backfill_started',
        ]);
    }

    /** Sends again only the orders the last backfill could not send. */
    public function backfillRetryFailed(Request $request): HttpResponse
    {
        return $this->change($request, 'scommerce', static fn (Operations $o, array $in) => [
            $o->scommerceBackfillRetryFailed(self::pick($in, ['reason', 'confirm'])), 'backfill_retry_started',
        ]);
    }

    public function backfillCancel(Request $request): HttpResponse
    {
        return $this->change($request, 'scommerce', static fn (Operations $o, array $in) => [
            $o->scommerceBackfillCancel(self::pick($in, ['reason'])), 'backfill_cancelled',
        ]);
    }

    /** Every change of a connection; after it the tab shows that connection (none after a delete). */
    public function connectionSave(Request $request): HttpResponse
    {
        return $this->change($request, 'connections', static function (Operations $o, array $in) {
            $args = self::pick($in, ['action', 'connection', 'provider', 'type', 'environment', 'account', 'expected_revision', 'credentials_revision', 'reason', 'confirm']);

            foreach (['config', 'credentials'] as $key) {
                if (isset($in[$key]) && is_array($in[$key])) {
                    $args[$key] = self::pick($in[$key], array_map('strval', array_keys($in[$key])));
                }
            }

            // The edit form sends every setting, so one left empty is removed.
            $saved = $o->connectionAdmin()->save($args + ['replace' => '1']);
            $deleted = ($saved['deleted'] ?? false) === true;

            return [$saved, 'connection_' . $saved['action'], null, ['add' => null, 'edit' => $deleted ? null : $saved['connection']['id']]];
        });
    }

    public function connectionTest(Request $request): HttpResponse
    {
        return $this->change($request, 'connections', static function (Operations $o, array $in) {
            $tested = $o->connectionAdmin()->test(self::pick($in, ['connection']));

            return [$tested, 'connection_test', null, ['edit' => $tested['connection']['id']]];
        });
    }

    public function deadlineWaive(Request $request): HttpResponse
    {
        return $this->change($request, 'documents', static fn (Operations $o, array $in) => [
            $o->documentDeadlineWaive(self::pick($in, ['document', 'kind', 'reason'])), 'deadline_waived',
        ]);
    }

    public function correctionSettle(Request $request): HttpResponse
    {
        return $this->change($request, 'documents', static fn (Operations $o, array $in) => [
            $o->correctionAdmin()->settle(self::pick($in, ['correction', 'seen', 'with', 'refund', 'amount', 'settled_on', 'evidence', 'reason', 'confirm'])), 'correction_settled',
        ]);
    }

    public function correctionRecord(Request $request): HttpResponse
    {
        return $this->change($request, 'documents', static fn (Operations $o, array $in) => [
            $o->correctionAdmin()->record(self::pick($in, ['correction', 'seen', 'number', 'evidence', 'reason', 'confirm'])), 'correction_recorded',
        ]);
    }

    public function correctionAbandon(Request $request): HttpResponse
    {
        return $this->change($request, 'documents', static fn (Operations $o, array $in) => [
            $o->correctionAdmin()->abandon(self::pick($in, ['correction', 'seen', 'reason_code', 'reason', 'confirm'])), 'correction_abandoned',
        ]);
    }

    public function correctionMove(Request $request): HttpResponse
    {
        return $this->change($request, 'documents', static fn (Operations $o, array $in) => [
            $o->correctionAdmin()->move(self::pick($in, ['correction', 'seen', 'settlement', 'target', 'reason', 'confirm'])), 'correction_moved',
        ]);
    }

    public function correctionRelease(Request $request): HttpResponse
    {
        return $this->change($request, 'documents', static function (Operations $o, array $in) {
            $done = $o->correctionAdmin()->release(self::pick($in, ['correction', 'seen', 'settlement', 'reason', 'confirm']));

            return [$done, $done['handed_over_minor'] > 0 ? 'correction_handed_over' : 'correction_released'];
        });
    }

    /** Records what the owner says about professional advice; it changes no setting and no answer of a check. */
    public function adviceRecord(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static fn (Operations $o, array $in) => [
            $o->setupAdmin()->record(self::pick($in, ['subject', 'connection', 'answer', 'on', 'adviser', 'note', 'evidence', 'review_by', 'confirm'])), 'advice_recorded',
        ]);
    }

    /** Questions for an accountant. Drafting shows them to nobody: the draft opens as the preview to share. */
    public function questionsDraft(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static function (Operations $o, array $in) {
            $draft = $o->questionnaireAdmin()->draft(self::pick($in, ['connection', 'recipient_user_id', 'recipient', 'effective_on', 'time_zone']) + ['subjects' => self::strings($in, 'subjects')]);

            return [$draft, 'questions_drafted', null, ['request' => $draft['id']], 'af-questions'];
        });
    }

    public function questionsEdit(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static fn (Operations $o, array $in) => [
            $o->questionnaireAdmin()->edit(self::pick($in, ['id', 'reason', 'effective_on', 'time_zone']) + ['subjects' => self::strings($in, 'subjects')]), 'questions_edited', null, [], 'af-questions',
        ]);
    }

    public function questionsShare(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static fn (Operations $o, array $in) => [
            $o->questionnaireAdmin()->share(self::pick($in, ['id', 'hash', 'expires_on'])), 'questions_shared', null, [], 'af-questions',
        ]);
    }

    public function questionsRevoke(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static fn (Operations $o, array $in) => [
            $o->questionnaireAdmin()->revoke(self::pick($in, ['id', 'reason'])), 'questions_revoked', null, [], 'af-questions',
        ]);
    }

    /** The shared questions as a page of their own to print, as the accountant sees them. A POST: the export is recorded. */
    public function questionsPrint(Request $request): HttpResponse
    {
        $in = $request->request->all();

        try {
            $questions = $this->operations()->questionnaireAdmin()->export(self::pick($in, ['id']));
        } catch (AdminFailure $e) {
            parse_str(self::scalar($in['return'] ?? ''), $back);

            return $this->page($request, ['tab' => 'setup'] + self::filters('setup', $back), $e);
        }

        return $this->html('aFina::manager.questions-print', ['ui' => $this->ui($request, 'setup', []), 'request' => $questions], 200);
    }

    /** Advice given outside aFina. An empty value proposes none. */
    public function questionsOffline(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static function (Operations $o, array $in) {
            $args = self::pick($in, ['id', 'revision', 'subject', 'respondent', 'answered_on', 'explanation', 'evidence', 'value', 'json']);

            if (trim($args['value'] ?? '') === '') {
                unset($args['value']);
            }

            $stored = $o->questionnaireAdmin()->recordOffline($args);

            return [$stored, $stored['duplicate'] ? 'questions_offline_same' : 'questions_offline', null, [], 'af-questions'];
        });
    }

    /** With `apply` and the token of the preview the proposed value is applied, or planned; without them only the advice is recorded. */
    public function questionsAccept(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static function (Operations $o, array $in) {
            $done = $o->questionnaireAdmin()->accept(self::pick($in, ['answer', 'reason', 'apply', 'token']));

            if ($done['change'] !== null) {
                $o->setupAdmin()->settingChanged();
            }

            return [$done, 'questions_' . $done['status'], null, [], 'af-questions'];
        });
    }

    public function questionsReject(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static fn (Operations $o, array $in) => [
            $o->questionnaireAdmin()->reject(self::pick($in, ['answer', 'reason'])), 'questions_rejected', null, [], 'af-questions',
        ]);
    }

    public function obligationFulfil(Request $request): HttpResponse
    {
        return $this->change($request, 'obligations', static fn (Operations $o, array $in) => [
            $o->obligationFulfil(self::pick($in, ['source', 'ref', 'reason', 'evidence', 'confirm'])), 'obligation_fulfilled',
        ]);
    }

    public function obligationReopen(Request $request): HttpResponse
    {
        return $this->change($request, 'obligations', static fn (Operations $o, array $in) => [
            $o->obligationReopen(self::pick($in, ['source', 'ref', 'reason', 'confirm'])), 'obligation_reopened',
        ]);
    }

    public function reviewResolve(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static fn (Operations $o, array $in) => [
            $o->reviewResolve(self::pick($in, ['source', 'id', 'reason', 'confirm'])), 'review_resolved',
        ]);
    }

    public function reviewDismiss(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static fn (Operations $o, array $in) => [
            $o->reviewDismiss(self::pick($in, ['source', 'id', 'reason', 'confirm'])), 'review_dismissed',
        ]);
    }

    public function reviewAct(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static function (Operations $o, array $in) {
            $done = $o->reviewAct(self::pick($in, ['source', 'id', 'action', 'preview_token', 'reason', 'confirm']) + ['inputs' => $in['inputs'] ?? []]);

            return [$done, 'review_acted', null, ['case' => null, 'details_page' => null, 'note' => isset($done['notice']) ? FlashedNotice::keep($done['notice']) : null]];
        }, fn (AdminFailure $e) => isset($request->request->all()['preview_token']) ? $this->previewPage($request, $e) : null);
    }

    /** A person says that a ledger counts as open until they say otherwise. */
    public function ledgerOpen(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static function (Operations $o, array $in) {
            $done = $o->ledgerAdmin()->give(self::pick($in, ['ledger', 'seen', 'reason', 'confirm']));

            return [$done, $done['given'] ? 'ledger_opened' : 'ledger_open_already', null, [], 'af-ledgers'];
        });
    }

    public function ledgerWithdraw(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static function (Operations $o, array $in) {
            $done = $o->ledgerAdmin()->withdraw(self::pick($in, ['answer', 'reason', 'confirm']));

            return [$done, $done['withdrawn'] ? 'ledger_withdrawn' : 'ledger_withdrawn_already', null, [], 'af-ledgers'];
        });
    }

    public function ledgerRecheck(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static fn (Operations $o, array $in) => [$o->ledgerAdmin()->recheck(self::pick($in, ['ledger'])), 'ledger_rechecked', null, [], 'af-ledgers']);
    }

    /** A person checked a payment counted from a paid status: it is right. */
    public function captureConfirm(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static function (Operations $o, array $in) {
            $done = $o->earlierCaptureAdmin()->confirm(self::pick($in, ['payment', 'reason', 'reference', 'confirm']));

            return [$done, $done['decided'] ? 'capture_confirmed' : 'capture_confirmed_already', null, [], 'af-captures'];
        });
    }

    /** A person takes a payment counted from a paid status back. */
    public function captureReverse(Request $request): HttpResponse
    {
        return $this->change($request, 'reviews', static function (Operations $o, array $in) {
            $done = $o->earlierCaptureAdmin()->reverse(self::pick($in, ['payment', 'order', 'held', 'reason', 'confirm']));

            return [$done, $done['decided'] ? 'capture_reversed' : 'capture_reversed_already', null, [], 'af-captures'];
        });
    }

    /** What an action would do, with the form that runs it. Changes nothing; a POST, so that no input is in an address. */
    public function reviewPreview(Request $request): HttpResponse
    {
        return $this->previewPage($request);
    }

    /** The preview as it is now, under the refusal of the action when there is one; else the tab with the refusal. */
    private function previewPage(Request $request, ?AdminFailure $failure = null): HttpResponse
    {
        $in = $request->request->all();
        parse_str(self::scalar($in['return'] ?? ''), $back);
        $query = ['tab' => 'reviews'] + self::filters('reviews', $back);

        try {
            $shown = $this->operations()->reviewPreview(self::pick($in, ['source', 'id', 'action']) + ['inputs' => $in['inputs'] ?? []]);
        } catch (AdminFailure $e) {
            return $this->page($request, $query, $failure ?? $e, $in);
        }

        return $this->page($request, $query, $failure, $in, data: ['preview' => $shown, 'confirm_all_actions' => $this->operations()->confirmAllReviewActions()]);
    }

    /** Shows one review with the personal values of both sides, read for this answer only. */
    public function reviewPersonal(Request $request): HttpResponse
    {
        $in = self::pick($request->request->all(), ['source', 'case']);
        $query = ['tab' => 'reviews'] + $in;

        try {
            $case = $this->operations()->reviewCase($in, true);
        } catch (AdminFailure $e) {
            return $this->page($request, $query, $e);
        }

        return $this->page($request, $query, data: $case === null ? [] : ['case' => $case]);
    }

    /** Every change of the rules for who issues invoices. */
    public function issuerRules(Request $request): HttpResponse
    {
        return $this->change($request, 'issuers', static function (Operations $o, array $in) {
            $saved = $o->issuerAdmin()->save(self::pick($in, ['environment', 'action', 'rule', 'position', 'provider', ...IssuerRules::FIELDS,
                'expected_revision', 'reason', 'confirm', 'accept_warnings', 'effective_on', 'time_zone', 'token', 'preview', 'revision']));

            return $saved['planned'] !== null
                ? [$saved, 'issuer_rules_planned', null, ['environment' => $saved['environment'], 'edit' => null]]
                : [$saved, $saved['woken'] === null ? 'issuer_rules_applied' : 'issuer_rules_saved', $saved['woken'], ['environment' => $saved['environment'], 'edit' => null]];
        });
    }

    /** Withdraws a planned change of the rules for who issues invoices. */
    public function issuerPlanCancel(Request $request): HttpResponse
    {
        return $this->change($request, 'issuers', static function (Operations $o, array $in) {
            $done = $o->issuerAdmin()->cancelPlan(self::pick($in, ['environment', 'change', 'reason']));

            return [$done, 'issuer_plan_cancelled', null, ['environment' => $done['environment']]];
        });
    }

    /** Runs the setup checks on request; after a change of a setting they run by themselves. */
    public function setupCheck(Request $request): HttpResponse
    {
        return $this->change($request, 'setup', static fn (Operations $o, array $in) => [$o->setupAdmin()->recheck(), 'setup_checked']);
    }

    public function issuerAssign(Request $request): HttpResponse
    {
        return $this->change($request, 'issuers', static fn (Operations $o, array $in) => [
            $o->issuerAdmin()->assign(self::pick($in, ['order', 'provider', 'reason', 'against_duty'])), 'issuer_assigned',
        ]);
    }

    /** The E-mail tab with the typed subject and body rendered with sample values. Saves nothing. */
    public function emailPreview(Request $request): HttpResponse
    {
        $in = $request->request->all();
        $query = ['tab' => 'email'] + self::filters('email', $in);

        try {
            $data = $this->operations()->buyerMailAdmin()->tab(self::filters('email', $in), self::pick($in, ['subject', 'body']));
        } catch (AdminFailure $e) {
            return $this->page($request, $query, $e, $in);
        }

        return $this->page($request, $query, null, $in, data: $data);
    }

    public function emailTest(Request $request): HttpResponse
    {
        return $this->change($request, 'email', static fn (Operations $o, array $in) => [
            $o->buyerMailAdmin()->test(self::pick($in, ['purpose', 'language'])), 'buyer_mail_test_sent',
        ]);
    }

    public function emailResend(Request $request): HttpResponse
    {
        return $this->change($request, 'email', static fn (Operations $o, array $in) => [
            $o->buyerMailLog()->resend(self::pick($in, ['mail', 'reason', 'confirm'])), 'buyer_mail_resent', null, ['page' => null], 'af-mail-log',
        ]);
    }

    /** Closes the review of an unclear e-mail from the log. */
    public function emailWasSent(Request $request): HttpResponse
    {
        return $this->change($request, 'email', static fn (Operations $o, array $in) => [
            $o->reviewAct(['source' => BuyerMailReviews::KEY, 'id' => self::scalar($in['mail'] ?? ''), 'action' => BuyerMailReviews::WAS_SENT] + self::pick($in, ['reason', 'confirm'])),
            'buyer_mail_was_sent', null, [], 'af-mail-log',
        ]);
    }

    /**
     * The step before a save of a connection's settings or a mapping, and before taking a change back: what would
     * change and who is affected. Changes nothing.
     */
    public function settingPreview(Request $request): HttpResponse
    {
        return $this->settingPage($request, $request->request->all(), null);
    }

    /**
     * After the preview. With a date or for a revert, the change is stored by its decision ({@see SettingAdmin});
     * otherwise, once the preview still holds, by the form's own save, which also wakes the work that waited for it.
     */
    public function settingConfirm(Request $request): HttpResponse
    {
        $in = $request->request->all();
        $form = self::scalar($in['form'] ?? '');

        try {
            $admin = $this->operations()->settingAdmin();
            $args = self::settingArgs($form, $in) + self::pick($in, ['token', 'reason']);
            $later = ($args['effective_on'] ?? '') !== '';

            if ($form === 'revert') {
                $admin->revert($args + ['change' => self::scalar($in['change'] ?? '')]);

                return $this->settingDone($request, $later ? 'setting_planned' : 'setting_reverted');
            }

            if ($later) {
                $admin->apply($args, true);

                return $this->settingDone($request, 'setting_planned');
            }

            if (in_array($form, self::STORED_FORMS, true)) {
                $admin->apply($args, false);

                return $this->settingDone($request, 'setting_applied', $form);
            }

            $admin->verify($args);
            self::noMask($in);
        } catch (AdminFailure $e) {
            return $this->settingPage($request, $in, $e);
        }

        // Only what was previewed goes on to the form's own save: no credentials with it, and always an update.
        $request->request->remove('credentials');
        $form === 'connection' && $request->request->set('action', 'update');

        return match ($form) {
            'connection' => $this->connectionSave($request),
            'mapping' => $this->mappingSave($request),
            default => $this->mappingDelete($request),
        };
    }

    /**
     * The form's own save stores what it is given. A mask in a value would be stored as it is, while a decided change
     * reads it as "keep what is stored there": the owner enters the whole value, or leaves the secret part alone.
     *
     * @param array<string, mixed> $in
     */
    private static function noMask(array $in): void
    {
        $values = [$in['value'] ?? '', ...(is_array($in['config'] ?? null) ? $in['config'] : [])];

        foreach ($values as $value) {
            if (is_string($value) && str_contains($value, SecretMask::MASK)) {
                throw AdminFailure::invalid('settings', 'The value holds the mask of a hidden value, which would be saved as it is. Enter the whole value, with the secret part.');
            }
        }
    }

    public function settingCancel(Request $request): HttpResponse
    {
        return $this->change($request, 'settings', static fn (Operations $o, array $in) => [
            $o->settingAdmin()->cancel(self::pick($in, ['change', 'reason'])), 'setting_cancelled',
        ]);
    }

    private function settingDone(Request $request, string $notice, string $form = ''): HttpResponse
    {
        $tab = 'settings';
        $filters = [];

        if (str_starts_with($form, 'buyer_mail')) {
            $tab = 'email';
            parse_str(self::scalar($request->request->get('return')), $back);
            $filters = self::filters($tab, $back);
        }

        return new RedirectResponse(self::moduleUrl($request) . '?' . http_build_query(['tab' => $tab] + $filters + ['notice' => $notice]), 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * The preview page, or the form's own tab with the refusal when there is nothing to preview. A refusal at the
     * confirmation shows the preview again, as it is now.
     *
     * @param array<string, mixed> $in
     */
    private function settingPage(Request $request, array $in, ?AdminFailure $failure): HttpResponse
    {
        $form = self::scalar($in['form'] ?? '');
        parse_str(self::scalar($in['return'] ?? ''), $back);
        $origin = match ($form) {
            'connection' => 'connections',
            'mapping', 'mapping_delete' => 'mappings',
            'buyer_mail', 'buyer_mail_template' => 'email',
            default => 'settings',
        };

        try {
            $shown = $this->operations()->settingAdmin()->preview(self::settingArgs($form, $in));
        } catch (AdminFailure $e) {
            return $this->page($request, ['tab' => $origin] + self::filters($origin, $back), $failure ?? $e, $in);
        }

        return $this->page($request, ['tab' => 'settings'] + self::filters('settings', $back), $failure, $in, [
            'form' => $form, 'shown' => $shown, 'carry' => self::carry($in, $shown), 'origin' => $origin, 'back' => $back,
            'date' => self::pick($in, ['effective_on', 'time_zone']),
        ]);
    }

    /**
     * The form's fields as the arguments of the settings preview.
     *
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function settingArgs(string $form, array $in): array
    {
        $date = self::pick($in, ['effective_on', 'time_zone']);
        $mapping = self::pick($in, ['connection', 'domain', 'key', 'source']);

        return $date + match ($form) {
            'connection' => ['settings' => [['connection' => self::scalar($in['connection'] ?? ''), 'replace' => true,
                'config' => is_array($in['config'] ?? null) ? self::pick($in['config'], array_map('strval', array_keys($in['config']))) : []]]],
            'mapping' => ['settings' => [$mapping + self::pick($in, ['value', 'json'])]],
            'mapping_delete' => ['settings' => [$mapping + ['remove' => true]]],
            'agent_notice' => ['settings' => [['kind' => AgentNoticeSetting::KIND, 'id' => AgentNoticeSetting::ID]
                + (($address = trim(self::scalar($in['value'] ?? ''))) === '' ? ['remove' => true] : ['value' => $address])]],
            'business_zone' => ['settings' => [['kind' => BusinessZoneSetting::KIND, 'id' => BusinessZoneSetting::ID]
                + (($zone = trim(self::scalar($in['value'] ?? ''))) === '' ? ['remove' => true] : ['value' => $zone])]],
            'revert' => ['revert' => self::scalar($in['change'] ?? '')],
            'buyer_mail' => ['settings' => [['kind' => BuyerMailSetting::KIND, 'id' => BuyerMailSetting::ID, 'environment' => self::scalar($in['environment'] ?? ''),
                'value' => self::buyerMailValue($in)]]],
            'buyer_mail_template' => ['settings' => [['kind' => MailTemplateSetting::KIND, 'id' => self::scalar($in['purpose'] ?? '') . '.' . self::scalar($in['language'] ?? '')]
                + (self::scalar($in['remove'] ?? '') === '1' ? ['remove' => true] : ['value' => [
                    'subject' => self::scalar($in['subject'] ?? ''),
                    'body' => BuyerMailAdmin::fromEditor(self::scalar($in['body'] ?? '')),
                ]])]],
            default => throw AdminFailure::invalid('form', 'There is nothing to preview.'),
        };
    }

    /**
     * An unticked box sends nothing, so every purpose is named.
     *
     * @param array<string, mixed> $in `on_<purpose>` and `sender_<purpose>`
     * @return array<string, array{on: bool, sender: ?string}>
     */
    private static function buyerMailValue(array $in): array
    {
        $value = [];

        foreach (BuyerMail::PURPOSES as $purpose) {
            $sender = self::scalar($in['sender_' . $purpose] ?? '');
            $value[$purpose] = ['on' => self::scalar($in['on_' . $purpose] ?? '') === '1', 'sender' => $sender === '' ? null : $sender];
        }

        return $value;
    }

    /**
     * What the confirmation carries on from the form, as name and value, and which of it must be entered again:
     * a value with a hidden place is never put in a page.
     *
     * @param array<string, mixed> $in
     * @param array<string, mixed> $shown
     * @return list<array{name: string, value: string, again: bool}>
     */
    private static function carry(array $in, array $shown): array
    {
        $hidden = array_merge([], ...array_column($shown['items'], 'hidden'));
        $again = static function (string $name) use ($hidden): bool {
            if ($hidden === []) {
                return false;
            }

            // A mapping value is one place; a connection has one place per setting.
            if (!str_starts_with($name, 'config[')) {
                return $name === 'value';
            }

            // Escaped as a JSON pointer, as the places are.
            $key = strtr(explode(']', substr($name, 7), 2)[0], ['~' => '~0', '/' => '~1']);

            return array_filter($hidden, static fn (string $place) => $place === '/' . $key || str_starts_with($place, '/' . $key . '/')) !== [];
        };
        $out = [];
        $walk = static function (string $name, mixed $value) use (&$walk, &$out, $again): void {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    $walk($name . '[' . $key . ']', $item);
                }
            } elseif (is_scalar($value)) {
                $out[] = ['name' => $name, 'value' => (string) $value, 'again' => $again($name)];
            }
        };

        $mail = ['environment', 'purpose', 'language', 'subject', 'body', 'remove',
            ...array_map(static fn (string $p) => 'on_' . $p, BuyerMail::PURPOSES), ...array_map(static fn (string $p) => 'sender_' . $p, BuyerMail::PURPOSES)];

        foreach (['change', 'connection', 'domain', 'key', 'source', 'value', 'json', 'action', 'expected_revision', 'config', ...$mail] as $field) {
            if (isset($in[$field])) {
                $walk($field, $in[$field]);
            }
        }

        return $out;
    }

    public function refundRequestApprove(Request $request): HttpResponse
    {
        return $this->change($request, 'payments', static function (Operations $o, array $in) {
            $result = $o->refundRequestApprove(self::pick($in, ['request', 'amount_minor', 'reason', 'confirm']));

            return [$result, 'refund_request_' . $result['refund_request']['status']];
        });
    }

    public function paymentCancel(Request $request): HttpResponse
    {
        return $this->change($request, 'payments', static function (Operations $o, array $in) {
            $result = $o->paymentCancel(self::pick($in, ['payment', 'reason', 'confirm']));

            return [$result, 'payment_cancel_' . $result['outcome']];
        });
    }

    public function paymentLookUp(Request $request): HttpResponse
    {
        return $this->change($request, 'payments', static function (Operations $o, array $in) {
            $result = $o->paymentLookUp(self::pick($in, ['payment', 'reason', 'confirm']));

            return [$result, 'payment_look_up_' . $result['outcome']];
        });
    }

    public function paymentCheck(Request $request): HttpResponse
    {
        return $this->change($request, 'payments', static function (Operations $o, array $in) {
            $result = $o->paymentCheck(self::pick($in, ['payment']));

            return [$result, 'payment_check_' . $result['outcome']];
        });
    }

    public function externalMoneyReport(Request $request): HttpResponse
    {
        return $this->change($request, 'payments', static function (Operations $o, array $in) {
            $result = $o->externalMoneyReport(self::pick($in, ['connection', 'service', 'organization', 'kind', 'remote_id', 'amount', 'currency',
                'occurred_on', 'evidence', 'reference', 'order', 'reason', 'confirm']));

            return [$result, 'external_money_' . $result['status']];
        });
    }

    public function refundRequestReject(Request $request): HttpResponse
    {
        return $this->change($request, 'payments', static fn (Operations $o, array $in) => [
            $o->refundRequestReject(self::pick($in, ['request', 'reason', 'confirm'])), 'refund_request_rejected',
        ]);
    }

    /** POST: off to the provider's authorize page, or back to the connection with the reason. */
    public function oauthConnect(Request $request): HttpResponse
    {
        $in = $request->request->all();
        $id = self::scalar($in['connection'] ?? '');

        try {
            $started = $this->operations()->connectionAdmin()->oauthStart(self::pick($in, ['connection']), OAuthCallback::url(), OAuthCallback::managerUrl() ?: null);
        } catch (AdminFailure $e) {
            return $this->oauthEnd($request, $id, null, $e);
        }

        return isset($started['url']) ? self::away($started['url']) : self::oauthBack($request, $started['connection'] ?? $id, $started['outcome']);
    }

    /**
     * GET from the public callback page, without the provider's Referer (the browser comes back with the manager session): finishes the connect and always goes
     * on to oauthDone() with an outcome code, so the code and the state leave the address. Never echoes the query.
     */
    public function oauthCallback(Request $request): HttpResponse
    {
        try {
            $done = $this->operations()->connectionAdmin()->oauthCallback($request->query->all(), OAuthCallback::candidates());
        } catch (AdminFailure $e) {
            return self::oauthBack($request, null, $e->error === 'forbidden' ? 'forbidden' : 'failed');
        }

        $this->operations()->setupAdmin()->settingChanged();

        return self::oauthBack($request, $done['connection'], $done['outcome']);
    }

    /** GET: the result of a connect, in the window the Connect button opened. Changes nothing. */
    public function oauthDone(Request $request): HttpResponse
    {
        $outcome = self::scalar($request->query->all()['oauth'] ?? '');

        return $this->oauthEnd($request, self::scalar($request->query->all()['edit'] ?? ''), in_array($outcome, ConnectionAdmin::OAUTH_OUTCOMES, true) ? $outcome : 'failed');
    }

    /**
     * Downloads a file of a legal document, checked against its hash, as an attachment; never inline, so
     * a stored XML or HTML file cannot run in the manager's origin.
     */
    public function documentFile(Request $request): HttpResponse
    {
        $query = $request->query->all();

        try {
            $download = $this->operations()->documentFile(self::pick($query, ['document', 'file']));
        } catch (AdminFailure $e) {
            return $this->page($request, ['tab' => 'documents'], $e);
        }

        $file = $download['file'];
        $stream = $download['stream'];
        $name = $file->name ?? ($download['document']->number ?? $download['document']->id) . '-' . $file->role;
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);

        return new StreamedResponse(static function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size,
            'Content-Disposition' => "attachment; filename=\"{$fallback}\"; filename*=UTF-8''" . rawurlencode($name),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'no-store',
        ]);
    }

    /** From the form on sCommerce's order page ({@see OrderReceiptForm}); answers in JSON. */
    public function orderReceipt(Request $request): JsonResponse
    {
        $in = $request->request->all();
        $ui = $this->ui($request, 'scommerce', []);

        try {
            $recorded = $this->operations()->orderReceipt(self::pick($in, ['order', 'amount', 'method', 'note', 'nonce', 'paid_on', 'reference']));
        } catch (AdminFailure $e) {
            return new JsonResponse(['success' => false, 'message' => $e->getMessage()], $e->status, ['Cache-Control' => 'no-store']);
        }

        return new JsonResponse(['success' => true, 'message' => $ui->t('receipt_saved')] + $recorded, 200, ['Cache-Control' => 'no-store']);
    }

    // ---------------------------------------------------------------- rendering

    /**
     * One change through Operations, then back to its tab with the filters the form carried.
     *
     * @param callable(Operations, array<string, mixed>): array{0: array, 1: string, 2?: ?int, 3?: array<string, ?string>, 4?: string} $call the
     *        result, the notice, a count, filters to change (null drops one) and the part of the page to show
     * @param ?callable(AdminFailure): ?HttpResponse $refused another page for a refusal than the tab
     */
    private function change(Request $request, string $tab, callable $call, ?callable $refused = null): HttpResponse
    {
        parse_str((string) self::scalar($request->request->get('return')), $back);
        $query = ['tab' => $tab] + self::filters($tab, $back);

        try {
            $result = $call($this->operations(), $request->request->all());
        } catch (AdminFailure $e) {
            return ($refused === null ? null : $refused($e)) ?? $this->page($request, $query, $e, $request->request->all());
        }

        if (in_array($tab, self::SETTING_TABS, true)) {
            $this->operations()->setupAdmin()->settingChanged();
        }

        $notice = ['notice' => $result[1]] + (isset($result[2]) ? ['n' => $result[2]] : []);
        $query = array_filter(array_replace($query, $result[3] ?? []), static fn ($v) => $v !== null);

        return new RedirectResponse(self::moduleUrl($request) . '?' . http_build_query($query + $notice) . (isset($result[4]) ? '#' . $result[4] : ''), 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $old the form of a refused change, for a tab that fills it in again
     * @param ?array<string, mixed> $preview the settings tab's preview of a change, with what its confirmation carries
     * @param array<string, mixed> $data what the tab shows, when it was read already
     */
    private function page(Request $request, array $query, ?AdminFailure $failure = null, array $old = [], ?array $preview = null, array $data = []): Response
    {
        $access = Access::current(Access::MANAGER);

        if (!$access->can(Permissions::VIEW)) {
            return $this->html('aFina::manager.denied', ['ui' => $this->ui($request, 'overview', [])], 403);
        }

        $packageTabs = self::packageTabs($access);
        $package = is_string($query['tab'] ?? null) ? $packageTabs[$query['tab']] ?? null : null;
        $tab = $package?->key ?? (in_array($query['tab'] ?? null, self::TABS, true) ? (string) $query['tab'] : 'overview');
        $filters = self::filters($tab, $query);
        $operations = new Operations(Container::getInstance(), $access);
        $packageHtml = null;

        try {
            if ($package !== null) {
                $packageHtml = ($package->render)($filters, $this->ui($request, $tab, $filters));
            } elseif ($data === []) {
                $data = (new Tabs($operations))->{$tab}($filters) + ($tab === 'settings' ? ['preview' => $preview] : []);
            }
        } catch (AdminFailure $e) {
            // A filter the shared reads refuse (an unknown status, say) is shown, not thrown.
            $failure ??= $e;
        } catch (\Throwable $e) {
            if ($package === null) {
                throw $e;
            }

            // Another package's tab never breaks the module.
            $failure ??= new AdminFailure('failed', 'The tab could not be shown.', 500);
        }

        $notice = in_array($query['notice'] ?? null, self::NOTICES, true) && $failure === null ? (string) $query['notice'] : null;
        $callback = $tab === 'connections' ? OAuthCallback::url() : '';
        $oauth = $tab !== 'connections' ? null : [
            'callback' => $callback,
            'local' => $callback !== '' && OAuthCallback::local($callback),
            'outcome' => in_array($query['oauth'] ?? null, ConnectionAdmin::OAUTH_OUTCOMES, true) ? (string) $query['oauth'] : null,
        ];

        try {
            $badges = ['documents' => $operations->documentDeadlineCounts()['overdue'], 'payments' => $operations->financeReceiptCount(), 'reviews' => array_sum($operations->reviewCounts())];
        } catch (\Throwable) {
            $badges = []; // a badge never breaks the page
        }

        try {
            $read = $operations->obligationCount();
            $badges['obligations'] = $read['failed'] ? '?' : $read['count']; // a count that may be short is not shown as whole
        } catch (\Throwable) {
            $badges['obligations'] = '?'; // nor does the count of obligations, which reads every source, break the page
        }

        try {
            $issuerProblems = $operations->issuerAdmin()->problems();
        } catch (\Throwable) {
            $issuerProblems = [];
        }

        $badges['issuers'] = count($issuerProblems);

        return $this->html('aFina::manager.page', [
            'ui' => $this->ui($request, $tab, $filters),
            'tab' => $tab,
            'filters' => $filters,
            'data' => $data,
            'badges' => array_filter($badges),
            'canManage' => $access->can(Permissions::MANAGE),
            'canRefund' => $access->can(Permissions::REFUND),
            'canCapture' => $access->can(Permissions::CAPTURE),
            'notice' => $notice,
            'note' => $notice === null ? null : FlashedNotice::take($query['note'] ?? null),
            'count' => isset($query['n']) && is_numeric($query['n']) ? (int) $query['n'] : null,
            'failure' => $failure,
            'old' => array_map('strval', array_filter($old, 'is_scalar')),
            'oldSubjects' => self::strings($old, 'subjects'),
            'issuerProblems' => $issuerProblems,
            'oauth' => $oauth,
            'packageTabs' => array_values($packageTabs),
            'package' => $package,
            'packageHtml' => $packageHtml,
        ], $failure?->status ?? 200);
    }

    private static function oauthBack(Request $request, ?string $connectionId, string $outcome): HttpResponse
    {
        return self::away(self::moduleUrl($request) . '/oauth/done?' . http_build_query(self::oauthQuery($connectionId, $outcome)));
    }

    private function oauthEnd(Request $request, string $connectionId, ?string $outcome, ?AdminFailure $failure = null): Response
    {
        $query = self::oauthQuery($connectionId, $outcome);

        return $this->html('aFina::manager.oauth-done', [
            'ui' => $this->ui($request, 'connections', []),
            'connection' => $query['edit'] ?? null,
            'outcome' => $outcome,
            'failure' => $failure,
            // The manager opens the module page named in its hash inside its own frame (Evolution CMS 3.6); older ones open their start page.
            'back' => rtrim($request->getBaseUrl(), '/') . '/#' . self::moduleUrl($request) . '?' . http_build_query(['tab' => 'connections'] + $query),
        ], $failure?->status ?? 200);
    }

    /** @return array{edit?: string, oauth?: string} */
    private static function oauthQuery(?string $connectionId, ?string $outcome): array
    {
        return ($connectionId !== null && preg_match('/^[0-9a-f-]{36}$/D', $connectionId) === 1 ? ['edit' => $connectionId] : [])
            + ($outcome === null ? [] : ['oauth' => $outcome]);
    }

    /** A redirect that keeps the authorize URL, or the callback's code, out of caches and of the next site's Referer. */
    private static function away(string $url): RedirectResponse
    {
        return new RedirectResponse($url, 303, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    /** @param array<string, mixed> $data */
    private function html(string $view, array $data, int $status): Response
    {
        $html = Container::getInstance()->make('view')->make($view, $data + ['theme' => Shell::evoTheme()])->render();

        return new Response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $filters */
    private function ui(Request $request, string $tab, array $filters): Ui
    {
        $app = Container::getInstance();

        return new Ui($app->bound('translator') ? $app->make('translator') : null, self::moduleUrl($request), Shell::csrfToken(), $tab, $filters);
    }

    private function operations(): Operations
    {
        return new Operations(Container::getInstance(), Access::current(Access::MANAGER));
    }

    /**
     * The module root. `registerRoutingModule()` prefixes the routes with `modules/<md5 of the
     * module name>`; a POST sub-route's own path is not the root.
     */
    public static function moduleUrl(Request $request): string
    {
        return rtrim($request->getBaseUrl(), '/') . '/modules/' . md5(aFinaServiceProvider::NAME);
    }

    /**
     * The package tabs this manager may see, by key.
     *
     * @return array<string, PackageTab>
     */
    private static function packageTabs(Access $access): array
    {
        $app = Container::getInstance();
        $out = [];

        foreach ($app->bound(PackageTabs::class) ? $app->make(PackageTabs::class)->all() : [] as $tab) {
            if ($access->can($tab->permission)) {
                $out[$tab->key] = $tab;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, string>
     */
    public static function filters(string $tab, array $query): array
    {
        $out = [];
        $app = Container::getInstance();
        $package = !isset(self::FILTERS[$tab]) && $app->bound(PackageTabs::class) ? $app->make(PackageTabs::class)->get($tab) : null;

        foreach (self::FILTERS[$tab] ?? $package?->filters ?? [] as $key) {
            $value = trim((string) self::scalar($query[$key] ?? ''));

            if ($value !== '') {
                $out[$key] = mb_substr($value, 0, 191);
            }
        }

        return $out;
    }

    /**
     * Only the named form fields, and only scalar ones: an array where a string belongs is dropped.
     *
     * @param array<string, mixed> $in
     * @param list<string> $keys
     * @return array<string, string>
     */
    private static function pick(array $in, array $keys): array
    {
        $out = [];

        foreach ($keys as $key) {
            if (isset($in[$key]) && is_scalar($in[$key])) {
                $out[$key] = (string) $in[$key];
            }
        }

        return $out;
    }

    /**
     * The ticked values of one named field.
     *
     * @param array<string, mixed> $in
     * @return list<string>
     */
    private static function strings(array $in, string $key): array
    {
        return array_values(array_filter(is_array($in[$key] ?? null) ? $in[$key] : [], 'is_string'));
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}

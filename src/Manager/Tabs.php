<?php

namespace Elcreator\aFina\Manager;

use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Admin\Operations;
use Elcreator\aFina\Connections\OAuth\OAuthCredentials;
use Elcreator\aFina\Guidance\SettingHelps;
use Elcreator\aFina\Periods\PeriodReviews;
use Elcreator\aFina\SCommerce\Payments\ManualMoneyReviews;

/**
 * What each tab of the module shows: the shared reads of {@see Operations}, called with the tab's
 * filters. A refused part of a tab (an unknown connection or delivery) is returned as its failure
 * so the rest of the tab still shows.
 */
final class Tabs
{
    public function __construct(private Operations $operations)
    {
    }

    /** @param array<string, string> $filters */
    public function overview(array $filters): array
    {
        return ['health' => $this->operations->health([]), 'setup' => $this->operations->setupAdmin()->summary(), 'holds' => $this->operations->agentHolds()];
    }

    /** @param array<string, string> $filters */
    public function setup(array $filters): array
    {
        $setup = $this->operations->setupAdmin();
        $questions = $this->operations->questionnaireAdmin();
        $report = $setup->report($filters);
        [$request, $failure] = isset($filters['request']) ? self::attempt(static fn () => $questions->show(['id' => $filters['request']])) : [null, null];
        // An open request is of its own connection, whatever the filter says.
        $connection = $request['connection_id'] ?? $filters['connection'] ?? '';

        return ['report' => $report, 'questions' => $questions->list($filters) + ['request' => $request, 'request_failure' => $failure,
            'connection' => $connection, 'decisions' => $setup->openDecisions($connection)]];
    }

    /** @param array<string, string> $filters */
    public function connections(array $filters): array
    {
        $list = $this->operations->connections([]);
        // Only for afina_manage: a viewer's refusal leaves the form out.
        [$edit, $failure] = isset($filters['edit']) ? self::attempt(fn () => $this->operations->connectionAdmin()->edit(['connection' => $filters['edit']])) : [null, null];
        if (isset($edit['oauth'])) {
            $edit['oauth']['redirect_moved'] = self::redirectMoved($edit['oauth']['redirect_hash'] ?? null);
        }

        $add = array_values(array_filter($list['providers'], static fn (array $p) => $p['provider'] === ($filters['add'] ?? null)))[0] ?? null;

        return [
            'connections' => $list['connections'],
            'providers' => $list['providers'],
            'add' => $add,
            'examples' => $this->operations->settingHelps()->view(SettingHelps::EXAMPLES),
            'edit' => $edit,
            'edit_failure' => $failure?->error === 'forbidden' ? null : $failure,
            'payment_methods' => Operations::scommerceActive() ? $this->operations->paymentMethods([]) : null,
        ];
    }

    /** @param array<string, string> $filters */
    public function deliveries(array $filters): array
    {
        $list = $this->operations->deliveries(array_intersect_key($filters, array_flip(['consumer', 'status', 'code', 'order', 'page'])) + ['limit' => Operations::PAGE_LIMIT]);
        [$show, $showFailure] = isset($filters['delivery'])
            ? self::attempt(fn () => $this->operations->deliveryShow(['delivery' => $filters['delivery']])['delivery'])
            : [null, null];

        return [
            'list' => $list,
            'consumers' => $this->operations->consumerIds(),
            'show' => $show,
            'show_failure' => $showFailure,
        ];
    }

    /** @param array<string, string> $filters */
    public function mappings(array $filters): array
    {
        $connections = $this->operations->connections([])['connections'];
        $connection = $filters['connection'] ?? (string) ($connections[0]['id'] ?? '');
        [$mappings, $failure] = $connection === '' ? [null, null] : self::attempt(fn () => $this->operations->mappings(['connection' => $connection]));

        $provider = (string) (array_column($connections, 'provider', 'id')[$connection] ?? '');

        return ['connections' => $connections, 'connection' => $connection, 'mappings' => $mappings, 'mappings_failure' => $failure,
            'examples' => $this->operations->settingHelps()->view(SettingHelps::EXAMPLES), 'guides' => $this->operations->settingHelps()->mappings($provider)];
    }

    /** @param array<string, string> $filters */
    public function payments(array $filters): array
    {
        [$list, $failure] = self::attempt(fn () => $this->operations->payments(array_intersect_key($filters, array_flip(['order', 'status', 'page'])) + ['limit' => Operations::PAGE_LIMIT]));

        // The only refusal of payments(): no Finance tables on this site.
        if ($failure !== null && $failure->error !== 'refused') {
            throw $failure;
        }

        $receipts = $failure === null ? $this->operations->financeReceipts(['limit' => Operations::PAGE_LIMIT]) : null;
        // Its table came later than the payments table: a site whose migrations have not run shows no requests.
        [$requests, $refused] = $failure === null ? self::attempt(fn () => $this->operations->refundRequests(['limit' => Operations::PAGE_LIMIT]
            + (isset($filters['request_status']) ? ['status' => $filters['request_status']] : []) + (isset($filters['request_page']) ? ['page' => $filters['request_page']] : []))) : [null, null];

        if ($refused !== null && $refused->error !== 'refused') {
            throw $refused;
        }

        return ['finance' => $failure === null, 'list' => $list, 'receipts' => $receipts, 'requests' => $requests];
    }

    /** @param array<string, string> $filters */
    public function documents(array $filters): array
    {
        [$list, $failure] = self::attempt(fn () => $this->operations->documents(array_intersect_key($filters, array_flip(['order', 'number', 'deadline', 'changed', 'page'])) + ['limit' => Operations::PAGE_LIMIT]));

        // The only refusal of documents(): no documents table yet.
        if ($failure !== null && $failure->error !== 'refused') {
            throw $failure;
        }

        return ['installed' => $failure === null, 'list' => $list];
    }

    /** @param array<string, string> $filters */
    public function email(array $filters): array
    {
        return $this->operations->buyerMailAdmin()->tab($filters);
    }

    /** @param array<string, string> $filters */
    public function issuers(array $filters): array
    {
        $admin = $this->operations->issuerAdmin();
        [$check, $failure] = isset($filters['order']) ? self::attempt(static fn () => $admin->check(['order' => $filters['order']])) : [null, null];

        return $admin->rules(array_intersect_key($filters, ['environment' => true])) + ['check' => $check, 'check_failure' => $failure];
    }

    /**
     * The planned and recent changes of settings. Only for afina_manage: a viewer sees a note instead.
     *
     * @param array<string, string> $filters
     */
    public function settings(array $filters): array
    {
        $admin = $this->operations->settingAdmin();
        [$overview, $failure] = self::attempt(fn () => $admin->overview(array_intersect_key($filters, ['before' => true])));
        [$detail, $detailFailure] = isset($filters['change']) && $failure === null ? self::attempt(fn () => $admin->history(['change' => $filters['change']])) : [null, null];
        $failure ??= $detailFailure;

        return ['overview' => $overview, 'detail' => $detail, 'forbidden' => $failure?->error === 'forbidden', 'failure' => $failure?->error === 'forbidden' ? null : $failure];
    }

    /** @param array<string, string> $filters */
    public function obligations(array $filters): array
    {
        return ['list' => $this->operations->obligations(array_intersect_key($filters, array_flip(['source', 'state', 'entity', 'connection', 'environment', 'order', 'period', 'code', 'page'])))];
    }

    /** @param array<string, string> $filters */
    public function reviews(array $filters): array
    {
        $wanted = isset($filters['source'], $filters['case']);
        $case = $wanted ? $this->operations->reviewCase($filters) : null;

        if ($case !== null) {
            return ['case' => $case];
        }

        $ledgers = ($filters['source'] ?? PeriodReviews::KEY) === PeriodReviews::KEY ? $this->operations->ledgerAdmin()->list(max(1, min(100000, (int) ($filters['ledgers_page'] ?? 1)))) : null;

        $after = $filters['captures_after'] ?? '';
        $captures = ($filters['source'] ?? ManualMoneyReviews::KEY) === ManualMoneyReviews::KEY
            ? $this->operations->earlierCaptureAdmin()->page(ctype_digit($after) ? (int) $after : 0) : null;

        return ['gone' => $wanted, 'captures' => $captures, 'ledgers' => $ledgers, 'list' => $this->operations->reviews(array_intersect_key($filters, array_flip(['source', 'code', 'page'])))];
    }

    /** @param array<string, string> $filters */
    public function consumers(array $filters): array
    {
        return $this->operations->consumers([]);
    }

    /**
     * The backfill of existing orders: its state and, with `preview` in the filters, the count for
     * the filter (managers only; a refusal is shown in place of the count).
     *
     * @param array<string, string> $filters
     */
    public function scommerce(array $filters): array
    {
        if (!Operations::scommerceOrdersActive()) {
            return ['active' => false];
        }

        $status = $this->operations->scommerceBackfillStatus([]);
        $running = (bool) ($status['backfill']['active'] ?? false);
        [$preview, $failure] = isset($filters['preview']) && !$running
            ? self::attempt(fn () => $this->operations->scommerceBackfill(array_intersect_key($filters, array_flip(['from', 'to', 'status', 'ids'])) + ['dry_run' => true]))
            : [null, null];

        return ['active' => true, 'backfill' => $status['backfill'], 'statuses' => $status['statuses'], 'preview' => $preview, 'preview_failure' => $failure];
    }

    /**
     * Whether a client registered at the provider by hand was last connected with another redirect URI than the one
     * shown now. A connect that stored none used the default of its day, the module route, unless one was configured.
     */
    private static function redirectMoved(?string $hash): bool
    {
        $current = OAuthCallback::url();

        if ($hash === null || $current === '') {
            return false;
        }

        return $hash === '' ? OAuthCallback::configured() === '' : !hash_equals($hash, OAuthCredentials::redirectHash($current));
    }

    /**
     * @param callable(): mixed $read
     * @return array{0: mixed, 1: ?AdminFailure}
     */
    private static function attempt(callable $read): array
    {
        try {
            return [$read(), null];
        } catch (AdminFailure $e) {
            return [null, $e];
        }
    }
}

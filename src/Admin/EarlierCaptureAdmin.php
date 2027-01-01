<?php

namespace Elcreator\aFina\Admin;

use Carbon\Carbon;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\SCommerce\Payments\EarlierCaptures;
use Elcreator\aFina\SCommerce\Payments\ManualMoney;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/** Payments counted from a paid status alone, in the Reviews tab. Only a person confirms one; an agent reads the list. */
final class EarlierCaptureAdmin
{
    /** Payments on a page, and how many reads of 500 look for them before the page is shown as it is. */
    public const PAGE = 20;
    private const READS = 5;

    public function __construct(private Container $app, private Access $access, private LoggerInterface $log, private ?WriteGate $gate = null)
    {
    }

    /** Whether this manager may decide, as for a paid status that waits. */
    public function allowed(): bool
    {
        return $this->access->channel === Access::MANAGER && $this->access->can(Permissions::MANAGE) && $this->access->can(Permissions::CAPTURE);
    }

    /**
     * @param int $after the cursor `next` of the page before
     * @return array{rows: list<array<string, mixed>>, next: int|null, after: int}|null see ManualMoney::earlier(); null on a site without shop payments or their tables
     */
    public function list(int $after = 0): ?array
    {
        $this->access->require(Permissions::VIEW);

        // During an installation the packages are there before their tables; the other reviews stay readable.
        if (!$this->app->bound(ManualMoney::class) || array_filter(['afina_payments', 'afina_transactions', 's_order_payments'], static fn (string $table) => !Schema::hasTable($table)) !== []) {
            return null;
        }

        $rows = [];
        $next = $after;

        for ($read = 0; $read < self::READS && $next !== null && count($rows) < self::PAGE; $read++) {
            $page = $this->app->make(ManualMoney::class)->earlier(self::PAGE - count($rows), $next);
            $rows = [...$rows, ...$page['rows']];
            $next = $page['next'];
        }

        return ['rows' => $rows, 'next' => $next, 'after' => $after];
    }

    /**
     * The list with the latest decisions. What people wrote is null for a manager who may not decide.
     *
     * @return array{rows: list<array<string, mixed>>, next: int|null, after: int, allowed: bool, ready: bool, decided: list<array<string, mixed>>}|null
     */
    public function page(int $after = 0): ?array
    {
        $list = $this->list($after);

        if ($list === null) {
            return null;
        }

        $allowed = $this->allowed();

        return $list + ['allowed' => $allowed, 'ready' => $this->app->make(ManualMoney::class)->installed(),
            'decided' => array_map(static fn (object $row) => ['order' => (string) $row->order_local_id, 'amount' => ManualMoney::amount($row), 'state' => (string) $row->state,
                'actor' => (string) $row->decided_by, 'at' => Carbon::parse((string) $row->decided_at)->toIso8601String(), 'reason' => $allowed ? implode(' · ', array_filter([(string) $row->reason, (string) $row->transaction_ref], static fn ($v) => $v !== '')) : null],
                $this->app->make(EarlierCaptures::class)->decided())];
    }

    /**
     * @param array<string, mixed> $a `payment`, `reason` or `reference`, `confirm`
     * @return array{decided: bool} false when it was confirmed already
     */
    public function confirm(array $a): array
    {
        $reference = $this->text($a, 'reference');

        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::refused('Only a person confirms a payment counted from a paid status: a manager does it in the Reviews tab.', 403);
        }

        $this->gate?->check(true);
        $this->access->require(Permissions::MANAGE);
        $this->access->require(Permissions::CAPTURE);

        if (!$this->app->bound(EarlierCaptures::class)) {
            throw AdminFailure::notFound('Shop payments are not set up.');
        }

        $payment = $this->text($a, 'payment');
        $reason = $this->text($a, 'reason');

        if (($reason === '' && $reference === '') || mb_strlen($reason) > EarlierCaptures::MAX_REASON) {
            throw AdminFailure::invalid('reason', 'Say how you checked it: a reason of at most 500 characters, or a reference.');
        }

        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', 'Confirm the order and the amount this is about.');
        }

        try {
            $decided = $this->app->make(EarlierCaptures::class)->confirm($payment, $this->access->actorId(), $reason, $reference);
        } catch (ReviewException $e) {
            throw AdminFailure::conflict($e->getMessage());
        }

        $this->log->info('aFina payment counted from a paid status.', ['decision' => ManualMoney::CONFIRMED, 'payment' => $payment, 'actor' => $this->access->actorId(), 'recorded' => $decided]);

        return ['decided' => $decided];
    }

    /** @param array<string, mixed> $a */
    private function text(array $a, string $key): string
    {
        return is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';
    }
}

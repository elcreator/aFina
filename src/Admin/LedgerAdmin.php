<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Periods\PeriodException;
use Elcreator\aFina\Periods\StandingAnswers;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;

/** The ledgers with a person's standing answer about their periods. Only a person gives or withdraws one; an agent sees that it stands. */
final class LedgerAdmin
{
    public const PER_PAGE = 50;

    public function __construct(private Container $app, private Access $access, private LoggerInterface $log, private ?WriteGate $gate = null)
    {
    }

    /**
     * What people wrote needs afina_manage; anybody else sees only that it exists (null).
     *
     * @return array{rows: list<array<string, mixed>>, page: int, has_more: bool} rows: see StandingAnswers::ledgers()
     */
    public function list(int $page = 1): array
    {
        $this->access->require(Permissions::VIEW);
        $written = $this->access->can(Permissions::MANAGE);
        $act = static fn (?array $act): ?array => $act === null || $written ? $act : ['reason' => null] + $act;

        $rows = $this->answers()->ledgers(false, self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);

        return ['rows' => array_map(static fn (array $row) => ['standing' => $act($row['standing']), 'history' => array_map($act, $row['history'])] + $row, array_slice($rows, 0, self::PER_PAGE)),
            'page' => $page, 'has_more' => count($rows) > self::PER_PAGE];
    }

    /** @return list<array{provider: string, connection: string, environment: string, entity: string, ledger: string, since: string}> the ledgers that count as open, without who said so and why */
    public function standingForAgent(): array
    {
        $this->access->require(Permissions::VIEW);

        return array_map(static fn (array $row) => ['provider' => $row['ledger']->provider, 'connection' => $row['ledger']->connectionId, 'environment' => $row['ledger']->environment,
            'entity' => $row['ledger']->entity, 'ledger' => $row['ledger']->ledger, 'since' => $row['standing']['at']], $this->answers()->ledgers(true));
    }

    /**
     * @param array<string, mixed> $a `ledger`, `seen` (as listed), `reason`, `confirm`
     * @return array{answer: int, given: bool}
     */
    public function give(array $a): array
    {
        $ledger = $this->id($a, 'ledger');
        $seen = $this->id($a, 'seen');

        return $this->decide($a, 'given', ['ledger' => $ledger], fn (string $actor, string $reason) => $this->answers()->give($ledger, $seen, $actor, $reason));
    }

    /**
     * @param array<string, mixed> $a `answer`, `reason`, `confirm`
     * @return array{withdrawn: bool} false when it was withdrawn already
     */
    public function withdraw(array $a): array
    {
        $answer = $this->id($a, 'answer');

        return $this->decide($a, 'withdrawn', ['answer' => $answer], fn (string $actor, string $reason) => ['withdrawn' => $this->answers()->withdraw($answer, $actor, $reason)]);
    }

    /**
     * Checks the postings that still wait although the answer stands, for example after an interrupted run.
     *
     * @param array<string, mixed> $a `ledger`
     */
    public function recheck(array $a): array
    {
        $ledger = $this->id($a, 'ledger');
        $this->person();
        $this->run(fn () => $this->answers()->recheck($ledger, $this->access->actorId()));

        return ['ledger' => $ledger];
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, int> $about
     * @param \Closure(string, string): array<string, mixed> $call
     * @return array<string, mixed>
     */
    private function decide(array $a, string $act, array $about, \Closure $call): array
    {
        $this->person();
        $reason = is_scalar($a['reason'] ?? null) ? trim((string) $a['reason']) : '';

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw AdminFailure::invalid('reason', 'A reason of at most 500 characters is required.');
        }

        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', 'Confirm the ledger this is about.');
        }

        $result = $this->run(fn () => $call($this->access->actorId(), $reason));
        $this->log->info('aFina standing answer about the periods of a ledger.', ['act' => $act, 'actor' => $this->access->actorId()] + $about + $result);

        return $result;
    }

    private function person(): void
    {
        $this->gate?->check(true);
        $this->access->require(Permissions::MANAGE);

        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::refused('Only a person says that the periods of a ledger count as open: the owner does it in the Reviews tab of the manager.', 403);
        }
    }

    private function run(\Closure $call): mixed
    {
        try {
            return $call();
        } catch (PeriodException $e) {
            throw $e->reason === PeriodException::UNKNOWN ? AdminFailure::notFound($e->getMessage()) : AdminFailure::conflict($e->getMessage());
        }
    }

    /** @param array<string, mixed> $a */
    private function id(array $a, string $key): int
    {
        return Input::revision($a, $key) ?? throw AdminFailure::invalid($key, "{$key} is a number, as listed.");
    }

    private function answers(): StandingAnswers
    {
        return $this->app->make(StandingAnswers::class);
    }
}

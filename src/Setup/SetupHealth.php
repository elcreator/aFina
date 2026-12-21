<?php

namespace Elcreator\aFina\Setup;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;

/**
 * Runs the setup checks and keeps their last answers. The answers only inform people: no sale, payment, document or
 * delivery reads them. Reading them runs nothing and writes nothing; running them calls no service.
 */
final class SetupHealth
{
    public const TABLE = 'afina_setup_results';

    private bool $installed = false;

    /** @param int $outdatedMinutes an answer older than this is not relied on */
    public function __construct(private SetupChecks $checks, private SetupState $state, private LoggerInterface $logger, private int $outdatedMinutes = 60)
    {
    }

    public function installed(): bool
    {
        return $this->installed = $this->installed || Schema::hasTable(self::TABLE);
    }

    /**
     * Runs every check and replaces the answers. A check that fails is kept as unknown, never left out.
     *
     * @param string $by what started it: `schedule`, `console`, `manager:5`
     * @return int answers kept
     */
    public function run(string $by): int
    {
        if (!$this->installed()) {
            throw new \RuntimeException('Run the aFina migrations first.');
        }

        // Before the checks: a setting changed while they run makes their answers out of date.
        $state = $this->state->current() ?? '';
        $answers = [];

        foreach ($this->checks->all() as $key => $check) {
            foreach ($this->ask($key, $check) as [$scope, $result]) {
                $answers[hash('sha256', $key . '|' . $scope->key())] = [$key, $scope, $result];
            }
        }

        // Every run writes in the same order, so two at once do not lock each other out.
        ksort($answers);
        $now = Carbon::now();
        $by = mb_strcut(trim($by), 0, 64);

        DB::connection()->transaction(function () use ($answers, $state, $now, $by): void {
            $table = static fn () => DB::connection()->table(self::TABLE);
            $before = $table()->get(['id', 'status', 'since'])->keyBy('id');

            foreach ($answers as $id => [$key, $scope, $result]) {
                $old = $before->get($id);
                $table()->upsert([[
                    'id' => $id,
                    'check_key' => $key,
                    'environment' => $scope->environment,
                    'connection_id' => $scope->connectionId,
                    'scope' => json_encode($scope->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'status' => $result->status->value,
                    'result' => json_encode($result->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'state' => $state,
                    'ran_by' => $by,
                    'ran_at' => $now,
                    'since' => $old !== null && $old->status === $result->status->value ? $old->since : $now,
                ]], ['id'], ['scope', 'status', 'result', 'state', 'ran_by', 'ran_at', 'since']);
            }

            foreach (array_chunk(array_values(array_diff($before->keys()->all(), array_keys($answers))), 200) as $gone) {
                $table()->whereIn('id', $gone)->delete();
            }
        }, 3);

        return count($answers);
    }

    /** Runs when nothing ran yet, a setting changed, or the last run is older than that. */
    public function runIfDue(int $everyMinutes, string $by): bool
    {
        if (!$this->installed()) {
            return false;
        }

        $oldest = DB::connection()->table(self::TABLE)->min('ran_at');
        $state = $this->state->current();

        if ($oldest !== null && $state !== null && Carbon::parse((string) $oldest)->greaterThan(Carbon::now()->subMinutes(max(1, $everyMinutes)))
            && !DB::connection()->table(self::TABLE)->where('state', '!=', $state)->exists()) {
            return false;
        }

        $this->run($by);

        return true;
    }

    /** @return list<SetupRow> the most urgent first; empty before the first run */
    public function rows(): array
    {
        if (!$this->installed()) {
            return [];
        }

        $state = $this->state->current();
        $order = array_flip(array_keys($this->checks->all()));
        $rows = [];

        foreach (DB::connection()->table(self::TABLE)->orderBy('id')->get() as $row) {
            $ran = Carbon::parse((string) $row->ran_at);
            $rows[] = new SetupRow((string) $row->check_key, ...$this->stored($row), stale: match (true) {
                $state === null, !hash_equals($state, (string) $row->state) => SetupRow::CHANGED,
                $ran->lessThan(Carbon::now()->subMinutes(max(1, $this->outdatedMinutes))) => SetupRow::OLD,
                default => null,
            }, ranAt: $ran, by: (string) $row->ran_by, since: Carbon::parse((string) $row->since));
        }

        usort($rows, static fn (SetupRow $a, SetupRow $b) => [$a->status()->rank(), $order[$a->check] ?? PHP_INT_MAX, $a->scope->environment, $a->scope->provider, $a->scope->connectionId]
            <=> [$b->status()->rank(), $order[$b->check] ?? PHP_INT_MAX, $b->scope->environment, $b->scope->provider, $b->scope->connectionId]);

        return $rows;
    }

    /** @return list<array{0: SetupScope, 1: SetupResult}> */
    private function ask(string $key, SetupCheck $check): array
    {
        try {
            $scopes = $check->scopes();
        } catch (\Throwable $e) {
            return [[SetupScope::site(), $this->failed($key, $e)]];
        }

        $out = [];

        foreach ($scopes as $scope) {
            try {
                $out[] = [$scope, $check->run($scope)];
            } catch (\Throwable $e) {
                $out[] = [$scope, $this->failed($key, $e)];
            }
        }

        return $out;
    }

    /** The text of another package's exception may hold anything: only its class is kept. */
    private function failed(string $key, \Throwable $e): SetupResult
    {
        $this->logger->warning('An aFina setup check failed.', ['check' => $key, 'error' => $e::class]);

        return self::broken('check_failed', ['error' => (new \ReflectionClass($e))->getShortName()]);
    }

    /** @return array{0: SetupScope, 1: SetupResult} */
    private function stored(object $row): array
    {
        try {
            $scope = SetupScope::fromArray((array) json_decode((string) $row->scope, true, 16, JSON_THROW_ON_ERROR));

            return [$scope, SetupResult::fromArray((array) json_decode((string) $row->result, true, 32, JSON_THROW_ON_ERROR))];
        } catch (\Throwable) {
            return [$scope ?? new SetupScope((string) $row->environment, (string) $row->connection_id), self::broken('result_unreadable')];
        }
    }

    /** @param array<string, string> $params */
    private static function broken(string $code, array $params = []): SetupResult
    {
        return SetupResult::of([new SetupFinding(SetupStatus::UNKNOWN, $code, "aFina::setup.{$code}", '', null, SetupRole::DEVELOPER, "aFina::setup.{$code}_action", null, $params)]);
    }
}

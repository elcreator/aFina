<?php

namespace Elcreator\aFina\Connections;

use Carbon\Carbon;
use Psr\Log\LoggerInterface;

/** One bounded run of the automatic connection tests (`afina:connections:check`). See docs/connections.md, "Automatic tests". */
final class AutomaticChecks
{
    public function __construct(private ConnectionChecks $checks, private ConnectionManager $manager, private ?LoggerInterface $logger = null)
    {
    }

    /**
     * @param int $limit most connections asked
     * @param int $seconds no further connection is asked after this
     * @return array{tested: int, failed: int, dropped: int, waiting: int} `dropped`: outcomes thrown away; `waiting`: due ones left for the next run
     */
    public function run(int $limit, int $seconds): array
    {
        $out = ['tested' => 0, 'failed' => 0, 'dropped' => 0, 'waiting' => 0];
        $started = microtime(true);
        $this->checks->plan();

        foreach ($this->checks->nextDue(max(1, $limit)) as $due) {
            if (microtime(true) - $started >= $seconds) {
                break;
            }

            try {
                $result = $this->test((string) $due->connection_id, (int) $due->next_ts);
            } catch (\Throwable $e) {
                // The claim ends by itself; the other connections are still tested.
                $this->logger?->error('aFina: an automatic connection test could not be kept.', ['connection' => $due->connection_id, 'error' => (new \ReflectionClass($e))->getShortName()]);
                $result = 'dropped';
            }

            match ($result) {
                null => null,
                'dropped' => $out['dropped']++,
                ConnectionChecks::NO_ANSWER, ConnectionChecks::REFUSED => [$out['tested']++, $out['failed']++],
                default => $out['tested']++,
            };
        }

        return ['waiting' => $this->checks->dueCount()] + $out;
    }

    /** @return ?string the result kept, `dropped`, or null when nothing was asked */
    private function test(string $id, int $next): ?string
    {
        $token = $this->checks->claim($id, $next);

        if ($token === null) {
            return null;
        }

        // Read after the claim: a test by hand or a change before it is known, one after it is noticed by finish().
        try {
            $connection = $this->manager->get($id);
        } catch (ConnectionRefused) {
            return null; // deleted meanwhile
        }

        // Paused or rate limited since the list was read: the service is not asked.
        if (!in_array($connection->status(), ConnectionChecks::TESTED, true)) {
            $this->checks->release($token);

            return null;
        }

        if ($connection->isThrottled()) {
            $this->checks->release($token, $connection->throttledUntil()->getTimestamp() + 1);

            return null;
        }

        [$check, $refused, $until] = $this->manager->probe($connection);

        return $this->checks->finish($token, $connection, $check, $refused, $until) ?? 'dropped';
    }
}

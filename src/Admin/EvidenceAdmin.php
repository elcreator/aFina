<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Advice\EvidenceException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Contracts\Container\Container;

/**
 * Who may record and read decision evidence. Everything needs `afina_manage`. Acknowledging the notice, deciding and
 * withdrawing are done by a person signed in to the manager: an agent reads the history, without actors and reasons,
 * and records none of it. The actor is the signed-in manager, never an argument. An adviser's account
 * (`afina_advice_answer` alone) reads none of it; their answers are recorded where they give them.
 */
final class EvidenceAdmin
{
    public function __construct(private Container $app, private Access $access, private ?WriteGate $gate = null)
    {
    }

    /** @param array<string, mixed> $a connection (left out: the whole site) */
    public function previewAcknowledgment(array $a): array
    {
        $this->person(false);

        return $this->guard(fn (DecisionEvidence $e) => $e->previewAcknowledgment(self::text($a, 'connection', 36) ?: null, $this->access->actorId()));
    }

    /** @param array<string, mixed> $a connection, hash of the preview */
    public function acknowledge(array $a): array
    {
        $this->person(true);

        return ['id' => $this->guard(fn (DecisionEvidence $e) => $e->acknowledge(self::text($a, 'connection', 36) ?: null, self::text($a, 'hash', 64), $this->access->actorId()))];
    }

    /** @param array<string, mixed> $a connection, subject, outcome, choice (present when decided), referral, reason, prior, relation, guidance */
    public function previewDecision(array $a): array
    {
        $this->person(false);

        return $this->guard(fn (DecisionEvidence $e) => $e->previewDecision(...self::decision($a)));
    }

    /** @param array<string, mixed> $a as previewDecision, with the hash of the preview */
    public function decide(array $a): array
    {
        $this->person(true);
        $d = self::decision($a);

        return ['id' => $this->guard(fn (DecisionEvidence $e) => $e->decide($d[0], $d[1], $d[2], self::text($a, 'hash', 64), $this->access->actorId(), $d[3], $d[4], $d[5], $d[6],
            $d[7], $d[8]))];
    }

    /** @param array<string, mixed> $a id, connection, reason, hash (left out: the preview) */
    public function withdraw(array $a): array
    {
        $this->person(($a['hash'] ?? '') !== '');

        return $this->guard(fn (DecisionEvidence $e) => $e->withdraw((int) ($a['id'] ?? 0), self::text($a, 'connection', 36), $this->access->actorId(),
            self::text($a, 'reason', 500) ?: null, self::text($a, 'hash', 64) ?: null));
    }

    /** @param array<string, mixed> $a connection ('' or left out: the acknowledgments of the site), subject */
    public function history(array $a): array
    {
        $this->access->require(Permissions::MANAGE);

        return ['records' => $this->guard(fn (DecisionEvidence $e) => $e->history(self::text($a, 'connection', 36), self::text($a, 'subject', 320) ?: null, $this->personal()))];
    }

    /** @param array<string, mixed> $a id, connection */
    public function trace(array $a): array
    {
        $this->access->require(Permissions::MANAGE);

        return ['trace' => $this->guard(fn (DecisionEvidence $e) => $e->trace((int) ($a['id'] ?? 0), self::text($a, 'connection', 36), $this->personal()))];
    }

    /** @param array<string, mixed> $a connection, after (the `next` of the page before): the history to hand over, without actors, reasons or accounts */
    public function export(array $a): array
    {
        $this->access->require(Permissions::MANAGE);

        return $this->guard(fn (DecisionEvidence $e) => $e->export(self::text($a, 'connection', 36), ($a['after'] ?? null) === null ? null : (int) $a['after']));
    }

    /** A person in the manager with afina_manage; an agent never acknowledges or decides for somebody. */
    private function person(bool $writes): void
    {
        if ($writes) {
            $this->gate?->check(false);
        }

        $this->access->require(Permissions::MANAGE);

        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::forbidden('A person signed in to the manager records this, not an agent.');
        }
    }

    private function personal(): bool
    {
        return $this->access->channel === Access::MANAGER;
    }

    /** @return array{0: string, 1: string, 2: string, 3: mixed, 4: ?string, 5: ?string, 6: ?int, 7: ?string, 8: list<string>} */
    private static function decision(array $a): array
    {
        $guidance = $a['guidance'] ?? [];
        $guidance = is_string($guidance) ? preg_split('/[\s,]+/', $guidance, -1, PREG_SPLIT_NO_EMPTY) : $guidance;

        if (!is_array($guidance) || count($guidance) > 20 || array_filter($guidance, static fn ($g) => !is_string($g) || strlen($g) > 191) !== []) {
            throw AdminFailure::invalid('guidance', 'guidance is a list of at most 20 id@version.');
        }

        $choice = $a['choice'] ?? null;

        if ($choice !== null && !is_scalar($choice)) {
            throw AdminFailure::invalid('choice', 'choice is one value.');
        }

        return [self::connection($a), self::text($a, 'subject', 320), self::text($a, 'outcome', 24), $choice, self::text($a, 'referral', 24) ?: null,
            self::text($a, 'reason', 500) ?: null, ($a['prior'] ?? null) === null || $a['prior'] === '' ? null : (int) $a['prior'], self::text($a, 'relation', 16) ?: null,
            array_values($guidance)];
    }

    private static function connection(array $a): string
    {
        return self::text($a, 'connection', 36) ?: throw AdminFailure::invalid('connection', 'Name the connection.');
    }

    private function guard(callable $call): mixed
    {
        try {
            return $call($this->app->bound(DecisionEvidence::class) ? $this->app->make(DecisionEvidence::class) : new DecisionEvidence($this->app));
        } catch (EvidenceException $e) {
            $message = SecretMask::redact($e->getMessage(), 500);

            throw match ($e->reason) {
                EvidenceException::NOT_FOUND => AdminFailure::notFound($message),
                EvidenceException::STALE => AdminFailure::conflict($message, ['evidence_error' => $e->reason]),
                EvidenceException::DUPLICATE => AdminFailure::conflict($message, ['evidence_error' => $e->reason, 'existing' => $e->existing]),
                default => AdminFailure::invalid('evidence', $message),
            };
        }
    }

    private static function text(array $a, string $key, int $max): string
    {
        $value = is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        if (strlen($value) > $max) {
            throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
        }

        return $value;
    }
}

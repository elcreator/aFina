<?php

namespace Elcreator\aFina\Privacy;

use Elcreator\aFina\Hooks\SoftEvents;
use Illuminate\Container\Container;

/**
 * Asks other installed packages about the same data subject through the string event
 * `evo.SubjectData {action: find|export|erase, subject: {email, user_id, external_ids}, dry_run}`.
 * A listener answers for its own package with `{package, locations[], found, exported?, erased?}`
 * or null when it holds nothing of that kind. An erase answer may add `needs_review: [{location, id, reason}]`:
 * rows the package left untouched for an operator to check (id and reason only, never content). Export and erase are shared only while the owner
 * turned on `privacy.shared_subject` (off by default); find always is.
 */
final class SharedSubject
{
    public const SETTING = 'cms.settings.aFina.privacy.shared_subject';
    public const ACTIONS = ['find', 'export', 'erase'];
    private const ID_MAX = 191;
    private const LOCATION_MAX = 128;

    public static function enabled(): bool
    {
        try {
            $app = Container::getInstance();

            return $app->bound('config') && (bool) $app['config']->get(self::SETTING, false);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Whether this action goes to other packages at all; false before asking means they were not asked. */
    public static function shares(string $action): bool
    {
        return $action === 'find' || self::enabled();
    }

    public static function hasListeners(): bool
    {
        return SoftEvents::hasListeners(SoftEvents::SUBJECT_DATA);
    }

    /**
     * @param list<string> $externalIds
     * @return array{email: ?string, user_id: ?string, external_ids: list<string>}
     */
    public static function subject(?string $email, ?string $userId, array $externalIds): array
    {
        return ['email' => $email, 'user_id' => $userId, 'external_ids' => array_values($externalIds)];
    }

    /**
     * The listeners' answers, in order. One that throws or answers nonsense is listed with its
     * position and, for a throw, the exception class; it never stops the others.
     *
     * @param array{email: ?string, user_id: ?string, external_ids: list<string>} $subject
     * @param array<string, mixed> $extra more context for erase: actor, reason, erasure_id
     * @return list<array<string, mixed>>
     */
    public function ask(string $action, array $subject, bool $dryRun, array $extra = []): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('A subject action is find, export or erase.');
        }

        if (!self::shares($action)) {
            return [];
        }

        $answers = [];

        foreach (SoftEvents::collect(SoftEvents::SUBJECT_DATA, ['action' => $action, 'subject' => $subject, 'dry_run' => $dryRun] + $extra) as $i => $result) {
            if (!$result['ok']) {
                $answers[] = ['package' => null, 'listener' => $i + 1, 'error' => 'listener_failed', 'exception' => $result['exception']];
            } elseif ($result['answer'] !== null) {
                $answers[] = self::normalize($result['answer'], $action, $dryRun) ?? ['package' => null, 'listener' => $i + 1, 'error' => 'invalid_answer'];
            }
        }

        return $answers;
    }

    /** @return array<string, mixed>|null */
    private static function normalize(mixed $answer, string $action, bool $dryRun): ?array
    {
        if (!is_array($answer) || !is_string($answer['package'] ?? null) || trim($answer['package']) === '') {
            return null;
        }

        $out = [
            'package' => mb_substr(trim($answer['package']), 0, 64),
            'locations' => array_values(array_map(static fn ($l) => mb_substr((string) $l, 0, 128),
                array_filter(is_array($answer['locations'] ?? null) ? $answer['locations'] : [], 'is_scalar'))),
            'found' => self::count($answer['found'] ?? 0),
        ];

        if ($action === 'export' && !$dryRun) {
            $out['exported'] = $answer['exported'] ?? null;

            // Data the archive cannot hold would blank the whole export, aFina's own part included.
            try {
                json_encode($out['exported'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            } catch (\JsonException) {
                return null;
            }
        }

        if ($action === 'erase' && !$dryRun) {
            $out['erased'] = self::count($answer['erased'] ?? 0);
            $out += self::review($answer['needs_review'] ?? null);
        }

        return $out;
    }

    /** @return array{needs_review?: list<array{location: string, id: string, reason: string}>, needs_review_overflow?: int} */
    private static function review(mixed $entries): array
    {
        $rows = [];
        $overflow = 0;

        foreach (is_array($entries) ? $entries : [] as $entry) {
            $row = is_array($entry) ? array_map(static fn ($k) => is_scalar($entry[$k] ?? null) ? trim(mb_scrub((string) $entry[$k], 'UTF-8')) : '', ['location' => 'location', 'id' => 'id', 'reason' => 'reason']) : [];

            if (($row['location'] ?? '') === '' || $row['id'] === '' || $row['reason'] === '') {
                continue;
            }

            if (count($rows) >= SubjectData::REVIEW_LIMIT) {
                $overflow++;
            } else {
                $rows[] = ['location' => self::cut($row['location'], self::LOCATION_MAX), 'id' => self::cut($row['id'], self::ID_MAX), 'reason' => mb_substr($row['reason'], 0, 32)];
            }
        }

        return $rows === [] ? [] : ['needs_review' => $rows, 'needs_review_overflow' => $overflow];
    }

    /** A cut value ends in "...[cut]", so it is never mistaken for a whole one. */
    private static function cut(string $value, int $max): string
    {
        return mb_strlen($value) <= $max ? $value : mb_substr($value, 0, $max - 8) . '...[cut]';
    }

    private static function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}

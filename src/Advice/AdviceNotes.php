<?php

namespace Elcreator\aFina\Advice;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Setup\SetupException;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the owner recorded about professional advice (`afina_advice_notes`). It records statements; it checks no
 * credentials, asks no adviser and changes no setting, no setup answer, no document and no payment.
 *
 * The state is derived from what is given: a named adviser with a day and a reference is a confirmation; anything
 * less that says what was advised is an owner report. A role alone ("my accountant") names nobody.
 */
final class AdviceNotes
{
    public const TABLE = 'afina_advice_notes';

    /** What the person did. */
    public const ASKED = 'asked';
    public const ADVISED = 'advised';
    public const WITHDRAW = 'withdraw';
    public const ANSWERS = [self::ASKED, self::ADVISED, self::WITHDRAW];

    /** Words that name a kind of adviser and nobody in particular. */
    private const ROLES = ['accountant', 'taxadviser', 'taxadvisor', 'taxconsultant', 'taxlawyer', 'lawyer', 'adviser', 'advisor', 'consultant', 'bookkeeper', 'auditor',
        'professional', 'expert', 'specialist', 'firm', 'office', 'company', 'someone', 'somebody', 'unknown'];

    public function __construct(private ?string $connection = null)
    {
    }

    public function installed(): bool
    {
        return Schema::connection($this->connection)->hasTable(self::TABLE);
    }

    public static function key(string $subject, string $connectionId): string
    {
        return hash('sha256', $subject . "\n" . $connectionId);
    }

    /** Whether a name names somebody: not empty, and not only the kind of adviser, with or without "my", "our" or "the". */
    public static function named(?string $adviser): bool
    {
        $plain = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', (string) preg_replace('/^\s*(my|our|the|a|an)\s+/iu', '', (string) $adviser)));

        return $plain !== '' && !in_array($plain, self::ROLES, true) && preg_match('/\p{L}/u', (string) $adviser) === 1;
    }

    /**
     * Records what the owner says. The state follows from it.
     *
     * @param string $answer one of {@see ANSWERS}
     * @param ?string $on day asked or advised, Y-m-d; today when it is left out for a question, required for advice
     * @param ?string $fingerprint of the setting's value now, to find out later that it changed
     * @param ?int $id gets the id of the statement inserted; stays null when none was
     * @return ?string the state recorded (awaiting_response, owner_reported, confirmed, withdrawn); null when the same
     *         statement stands already and nothing changed
     * @throws SetupException when the statement is not enough for the answer given
     */
    public function record(string $subject, string $connectionId, string $answer, string $actor, ?string $on = null, ?string $adviser = null, ?string $note = null,
        ?string $evidence = null, ?string $reviewBy = null, string $role = '', ?string $topic = null, ?string $fingerprint = null, ?Carbon $now = null, ?int &$id = null): ?string
    {
        try {
            SettingId::parse($subject);
        } catch (GuidanceException) {
            throw new SetupException('The subject is a setting id such as connection:example.gift_cards.');
        }

        if (!in_array($answer, self::ANSWERS, true)) {
            throw new SetupException('The answer is one of ' . implode(', ', self::ANSWERS) . '.');
        }

        $now = ($now ?? Carbon::now())->copy()->utc();
        [$adviser, $note, $evidence] = array_map(static fn (?string $v) => $v === null || trim($v) === '' ? null : SecretMask::redact(trim($v), 500), [$adviser, $note, $evidence]);
        $on = $on === null || trim($on) === '' ? null : trim($on);

        foreach ([$on, $reviewBy = $reviewBy === null || trim($reviewBy) === '' ? null : trim($reviewBy)] as $day) {
            if ($day !== null && !DocumentDates::date($day)) {
                throw new SetupException('A day is written Y-m-d.');
            }
        }

        if ($on !== null && $on > $now->format('Y-m-d')) {
            throw new SetupException('Advice cannot be dated in the future.');
        }

        $adviser = self::named($adviser) ? $adviser : null;

        if ($answer === self::WITHDRAW) {
            [$state, $on, $adviser, $note, $evidence, $reviewBy] = ['withdrawn', null, null, $note, null, null];
        } elseif ($answer === self::ASKED) {
            $state = 'awaiting_response';
            $on ??= $now->format('Y-m-d');
            [$evidence, $reviewBy] = [null, null];
        } else {
            if ($on === null) {
                throw new SetupException('Say on which day the advice was given.');
            }

            if ($adviser === null && $note === null && $evidence === null) {
                throw new SetupException('Say what the advice was, who gave it or where it is written down.');
            }

            // The role of the person who records it, the name of a kind of adviser or a bare note establishes nothing.
            $state = $adviser !== null && $evidence !== null ? 'confirmed' : 'owner_reported';
        }

        $row = [
            'scope_key' => self::key($subject, $connectionId),
            'subject' => $subject,
            'connection_id' => $connectionId,
            'state' => $state,
            'role' => mb_substr($role, 0, 16),
            'topic' => $topic === null || trim($topic) === '' ? null : mb_substr(SecretMask::redact($topic, 300), 0, 300),
            'adviser' => $adviser === null ? null : mb_substr($adviser, 0, 191),
            'on_date' => $on,
            'note' => $note === null ? null : mb_substr($note, 0, 500),
            'evidence' => $evidence === null ? null : mb_substr($evidence, 0, 500),
            'review_by' => $reviewBy,
            'fingerprint' => $state === 'withdrawn' ? null : $fingerprint,
            'actor' => mb_substr($actor, 0, 64),
        ];
        $last = $this->db()->table(self::TABLE)->where('scope_key', $row['scope_key'])->orderByDesc('id')->first();

        // Pressing the button twice, or an agent repeating itself: the same statement stands already.
        if ($last !== null && array_diff_assoc(array_diff_key($row, ['topic' => 0, 'role' => 0]), array_map(static fn ($v) => $v === null ? null : (string) $v, (array) $last)) === []) {
            return null;
        }

        if ($state === 'withdrawn' && ($last === null || $last->state === 'withdrawn')) {
            throw new SetupException('Nothing is recorded to withdraw.');
        }

        $id = (int) $this->db()->table(self::TABLE)->insertGetId($row + ['created_at' => $now]);

        return $state;
    }

    /**
     * The newest statement of each scope that is not withdrawn.
     *
     * @return array<string, object> by scope key
     */
    public function standing(): array
    {
        if (!$this->installed()) {
            return [];
        }

        $newest = $this->db()->table(self::TABLE)->selectRaw('max(id) as id')->groupBy('scope_key');
        $out = [];

        foreach ($this->db()->table(self::TABLE)->whereIn('id', $newest)->where('state', '!=', 'withdrawn')->orderBy('id')->get() as $row) {
            $out[(string) $row->scope_key] = $row;
        }

        return $out;
    }

    /** @return list<object> every statement of a scope, the newest first */
    public function history(string $subject, string $connectionId): array
    {
        return !$this->installed() ? [] : $this->db()->table(self::TABLE)->where('scope_key', self::key($subject, $connectionId))->orderByDesc('id')->limit(50)->get()->all();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}

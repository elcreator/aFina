<?php

namespace Elcreator\aFina\Review;

use Carbon\Carbon;
use Elcreator\aFina\Obligations\Obligation;
use Elcreator\aFina\Obligations\ObligationScope;
use Elcreator\aFina\Obligations\Obligations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The daily mail to the operator: how many reviews each source has open, how many came since the last digest and
 * how many have waited longer than `reviews.overdue_days`, with a link to the Reviews tab. Sent only when something
 * is new or overdue, only to `operator_email` (empty: never), and carries counts only, no review content.
 *
 * With {@see Obligations} it also reminds about accounting obligations that are overdue, blocked, skipped or unknown (not
 * those of a review, which is counted above). A reminder names an obligation once per `reviews.overdue_days`: the digest
 * keeps a short hash of each one it mentioned (`_obligations`) and leaves those out of the next digests within that time,
 * so a duty nobody has dealt with does not repeat daily and a new one is never held back.
 */
final class ReviewDigest
{
    public const TABLE = 'afina_review_digests';
    public const ACTION_SCAN_PAGES = 10;

    public function __construct(
        private ReviewSources $sources,
        private DigestMailer $mailer,
        private ?object $translator,
        private string $recipient,
        private int $overdueDays,
        private string $tabUrl = '',
        private ?Obligations $obligations = null,
    ) {
    }

    /**
     * @return array{sent: bool, reason: string, counts: array<string, array{open: int, new: int, overdue: int}>}
     * @throws ReviewException when the mail was not sent (nothing is recorded, the next run tries again)
     */
    public function run(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $to = trim($this->recipient);

        if ($to === '') {
            return ['sent' => false, 'reason' => 'no_recipient', 'counts' => []];
        }

        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['sent' => false, 'reason' => 'bad_recipient', 'counts' => []];
        }

        if (!Schema::hasTable(self::TABLE)) {
            return ['sent' => false, 'reason' => 'not_installed', 'counts' => []];
        }

        $rows = DB::table(self::TABLE)->orderByDesc('sent_at')->orderByDesc('id')->limit(100)->get(['sent_at', 'counts'])->all();
        $cutoff = $now->copy()->subDays(max(1, $this->overdueDays));
        $counts = [];
        $labels = [];
        $deciding = [];
        $failed = [];
        $seen = [];
        $new = 0;
        $overdue = 0;

        foreach ($this->sources->all() as $key => $source) {
            $since = $this->since($rows, $key);

            try {
                $open = $source->openCount(null);
                $fresh = $open <= 0 || $since === null ? $open : $source->openCount($since);
                $late = $open <= 0 ? 0 : max(0, $open - $source->openCount($cutoff));
            } catch (\Throwable) {
                $failed[] = $key; // a broken source never stops the others' digest

                continue;
            }

            $seen[] = $key; // only when every count succeeded

            try {
                $waiting = $open > 0 && $source instanceof ResolvesWithAction ? $this->awaitingAction($source, $open) : '0';
            } catch (\Throwable) {
                $waiting = '0'; // the hint is extra: a failing list never drops the source's counts
            }

            if ($open <= 0) {
                continue;
            }

            $counts[$key] = ['open' => $open, 'new' => min($open, $fresh), 'overdue' => $late];
            $labels[$key] = $this->label($source, $key);
            $waiting !== '0' && $deciding[$key] = $waiting;
            $new += $counts[$key]['new'];
            $overdue += $late;
        }

        $reminders = $this->obligationReminders($rows, $now);

        if ($new === 0 && $overdue === 0 && $reminders['hashes'] === []) {
            return ['sent' => false, 'reason' => 'nothing_new', 'counts' => $counts];
        }

        $subject = $counts === [] ? $this->t('review_digest_subject_obligations', 'aFina: accounting obligations need attention') : $this->t('review_digest_subject', 'aFina: reviews need attention');
        $this->mailer->send($to, $subject, $this->body($counts, $labels, $deciding, $reminders['states']));
        DB::table(self::TABLE)->insert(['sent_at' => $now, 'counts' => json_encode($counts + ['_seen' => $seen] + ($failed === [] ? [] : ['_failed' => $failed])
            + ($reminders['hashes'] === [] ? [] : ['_obligations' => $reminders['hashes']]), JSON_THROW_ON_ERROR)]);

        return ['sent' => true, 'reason' => 'sent', 'counts' => $counts];
    }

    /**
     * The obligations to remind about now: outstanding, not merely due, and not named by a digest of the last
     * `overdue_days` days. A failing source never stops the digest.
     *
     * @param list<object> $rows the newest digests
     * @return array{hashes: list<string>, states: array<string, int>}
     */
    private function obligationReminders(array $rows, Carbon $now): array
    {
        $none = ['hashes' => [], 'states' => []];

        if ($this->obligations === null) {
            return $none;
        }

        try {
            $since = $now->copy()->subDays(max(1, $this->overdueDays));
            $named = [];

            foreach ($rows as $row) {
                $data = Carbon::parse($row->sent_at)->gte($since) ? json_decode((string) $row->counts, true) : null;
                is_array($data) && $named += array_flip((array) ($data['_obligations'] ?? []));
            }

            $hashes = [];
            $states = [];

            foreach ($this->obligations->flagged(new ObligationScope(now: $now), static fn (Obligation $duty) => isset($named[substr($duty->key(), 0, 16)])) as $duty) {
                $hash = substr($duty->key(), 0, 16);

                if (!isset($named[$hash]) && !isset($hashes[$hash])) {
                    $hashes[$hash] = $hash;
                    $states[$duty->state] = ($states[$duty->state] ?? 0) + 1;
                }
            }

            return ['hashes' => array_values($hashes), 'states' => $states];
        } catch (\Throwable) {
            return $none; // the reminder is extra: a failing source never drops the reviews' digest
        }
    }

    /** Open reviews that offer a decision (actions), counted over the first pages only: "N+" when more were left unscanned. */
    private function awaitingAction(ResolvesWithAction $source, int $open): string
    {
        $n = 0;
        $scanned = 0;

        for ($page = 1; $page <= self::ACTION_SCAN_PAGES; $page++) {
            $items = $source->open($page);
            $scanned += count($items);

            foreach ($items as $item) {
                $n += $item->actions === [] ? 0 : 1;
            }

            if (count($items) < ReviewSource::PAGE_SIZE) {
                break;
            }
        }

        return $open > $scanned ? $n . '+' : (string) $n;
    }

    private function label(ReviewSource $source, string $key): string
    {
        try {
            return $source->label();
        } catch (\Throwable) {
            return $key; // as the Reviews tab does
        }
    }

    /** The newest digest that really looked at this source: one it failed in, or was not registered for, does not move its "since". */
    private function since(array $rows, string $key): ?Carbon
    {
        foreach ($rows as $row) {
            $data = json_decode((string) $row->counts, true);

            if (is_array($data) && in_array($key, (array) ($data['_seen'] ?? []), true)) {
                return Carbon::parse($row->sent_at);
            }
        }

        return null;
    }

    /**
     * @param array<string, array{open: int, new: int, overdue: int}> $counts
     * @param array<string, string> $labels
     * @param array<string, string> $deciding open reviews per source that wait for a decision (an action)
     * @param array<string, int> $reminders obligations to remind about, by state
     */
    private function body(array $counts, array $labels, array $deciding = [], array $reminders = []): string
    {
        $lines = [$counts === [] ? $this->t('review_digest_intro_obligations', 'These obligations wait for an operator.') : $this->t('review_digest_intro', 'These reviews wait for an operator.'), ''];

        foreach ($counts as $key => $c) {
            $lines[] = $this->t('review_digest_line', ':source: :open open, :new new, :overdue overdue', [
                'source' => $this->t($labels[$key], $labels[$key]), 'open' => $c['open'], 'new' => $c['new'], 'overdue' => $c['overdue'],
            ]);

            if (isset($deciding[$key])) {
                $lines[] = $this->t('review_digest_actions', ':source: :n of them wait for a decision in the Reviews tab', [
                    'source' => $this->t($labels[$key], $labels[$key]), 'n' => $deciding[$key],
                ]);
            }
        }

        if ($reminders !== []) {
            $lines[] = $this->t('review_digest_obligations', ':n accounting obligations need attention (:overdue overdue, :blocked blocked, :skipped skipped, :unknown unknown)', [
                'n' => array_sum($reminders), 'overdue' => $reminders['overdue'] ?? 0, 'blocked' => $reminders['blocked'] ?? 0,
                'skipped' => $reminders['skipped'] ?? 0, 'unknown' => $reminders['unknown'] ?? 0,
            ]);
        }

        if ($this->tabUrl !== '') {
            $lines[] = '';
            $lines[] = $this->t('review_digest_link', 'Open the Reviews tab:') . ' ' . $this->tabUrl;

            if ($reminders !== []) {
                $lines[] = $this->t('review_digest_obligations_link', 'Open the Obligations tab:') . ' ' . str_replace('tab=reviews', 'tab=obligations', $this->tabUrl);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param array<string, scalar> $replace */
    private function t(string $key, string $fallback, array $replace = []): string
    {
        $text = null;

        try {
            $name = str_contains($key, '::') ? $key : 'aFina::global.' . $key;

            if ($this->translator !== null && $this->translator->has($name, 'en', false)) {
                $text = (string) $this->translator->get($name, [], null, false);
            }
        } catch (\Throwable) {
            // the English fallback below
        }

        $text ??= $fallback;

        foreach ($replace as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }
}

<?php

namespace Elcreator\aFina\Review;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The daily mail to the operator: how many reviews each source has open, how many came since the last digest and
 * how many have waited longer than `reviews.overdue_days`, with a link to the Reviews tab. Sent only when something
 * is new or overdue, only to `operator_email` (empty: never), and carries counts only, no review content.
 */
final class ReviewDigest
{
    public const TABLE = 'afina_review_digests';

    public function __construct(
        private ReviewSources $sources,
        private DigestMailer $mailer,
        private ?object $translator,
        private string $recipient,
        private int $overdueDays,
        private string $tabUrl = '',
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

            if ($open <= 0) {
                continue;
            }

            $counts[$key] = ['open' => $open, 'new' => min($open, $fresh), 'overdue' => $late];
            $labels[$key] = $this->label($source, $key);
            $new += $counts[$key]['new'];
            $overdue += $late;
        }

        if ($new === 0 && $overdue === 0) {
            return ['sent' => false, 'reason' => 'nothing_new', 'counts' => $counts];
        }

        $this->mailer->send($to, $this->t('review_digest_subject', 'aFina: reviews need attention'), $this->body($counts, $labels));
        DB::table(self::TABLE)->insert(['sent_at' => $now, 'counts' => json_encode($counts + ['_seen' => $seen] + ($failed === [] ? [] : ['_failed' => $failed]), JSON_THROW_ON_ERROR)]);

        return ['sent' => true, 'reason' => 'sent', 'counts' => $counts];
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
     */
    private function body(array $counts, array $labels): string
    {
        $lines = [$this->t('review_digest_intro', 'These reviews wait for an operator.'), ''];

        foreach ($counts as $key => $c) {
            $lines[] = $this->t('review_digest_line', ':source: :open open, :new new, :overdue overdue', [
                'source' => $this->t($labels[$key], $labels[$key]), 'open' => $c['open'], 'new' => $c['new'], 'overdue' => $c['overdue'],
            ]);
        }

        if ($this->tabUrl !== '') {
            $lines[] = '';
            $lines[] = $this->t('review_digest_link', 'Open the Reviews tab:') . ' ' . $this->tabUrl;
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

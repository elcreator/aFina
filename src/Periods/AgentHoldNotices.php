<?php

namespace Elcreator\aFina\Periods;

use Carbon\Carbon;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Review\DigestMailer;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Tells people that an adjustment decided by an agent is held: counts for the manager, and one e-mail per decision when
 * an address is set ({@see AgentNoticeSetting}). The mail names the end of the hold and where to look, and nothing of
 * the decision.
 *
 * It runs on its own after the decision was committed, outside any transaction, and writes the notice_ columns of the
 * decision only: no failure here can release, shorten or block a hold.
 */
final class AgentHoldNotices
{
    public const SENDING = 'sending';
    public const SENT = 'sent';
    /** Refused by the site's mail; tried again while tries are left and the adjustment is held. */
    public const FAILED = 'failed';
    /** The process ended while it sent, so the mail may have gone out. Never sent again. */
    public const UNKNOWN = 'unknown';

    /** Minutes to wait after the first, second, ... failed try. */
    private const WAITS = [1 => 5, 2 => 15, 3 => 30, 4 => 60];
    public const MAX_TRIES = 5;

    private const LOST_AFTER_MINUTES = 30;
    private const PER_RUN = 20;

    /** What the mail says when no translation can be read. */
    private const TEXTS = [
        'subject' => 'aFina: an adjustment by an agent is held',
        'body' => 'An adjustment that an agent decided is held until :until. No person has confirmed it. After that time it can be sent to the accounting system, unless somebody undoes it before.',
        'where' => 'See it in the manager: aFina, Reviews tab, Decided by agents.',
    ];

    public function __construct(private AgentNoticeSetting $setting, private DigestMailer $mailer, private LoggerInterface $logger,
        private ?Translator $translator = null, private string $tabUrl = '')
    {
    }

    /** @return array{sent: int, failed: int} */
    public function run(): array
    {
        $report = ['sent' => 0, 'failed' => 0];

        if (!$this->installed()) {
            return $report;
        }

        DB::table(PeriodQueries::DECISIONS)->where('notice_state', self::SENDING)->where('notice_at', '<=', Carbon::now()->subMinutes(self::LOST_AFTER_MINUTES))
            ->update(['notice_state' => self::UNKNOWN]);
        $to = $this->address();

        if (!AgentNoticeSetting::valid($to)) {
            return $report;
        }

        foreach ($this->due() as $row) {
            // Whoever raises the count has the try; a decision settled meanwhile needs no mail.
            $try = (int) $row->notice_tries + 1;
            $mine = DB::table(PeriodQueries::DECISIONS)->where('id', $row->id)->whereNull('closed_at')->where('notice_tries', $row->notice_tries)
                ->update(['notice_state' => self::SENDING, 'notice_tries' => $try, 'notice_at' => Carbon::now()]);

            if ($mine !== 1) {
                continue;
            }

            try {
                $this->mailer->send($to, $this->text('subject'), $this->body((string) $row->held_until));
                $state = self::SENT;
            } catch (\Throwable $e) {
                $state = self::FAILED;
                // The class only: the message of a mail server may name the address.
                $this->logger->warning('aFina could not mail the notice about a held adjustment.', ['decision' => (int) $row->id, 'try' => $try, 'of' => self::MAX_TRIES, 'error' => $e::class]);
            }

            DB::table(PeriodQueries::DECISIONS)->where('id', $row->id)->where('notice_tries', $try)->update(['notice_state' => $state]);
            $report[$state]++;
        }

        return $report;
    }

    /**
     * For the manager: what is held now and how the mails about open decisions went.
     *
     * @return array{held: int, until: ?string, failed: int, unknown: int, bad_address: bool} until: the end of the first hold to end
     */
    public function summary(): array
    {
        $out = ['held' => 0, 'until' => null, 'failed' => 0, 'unknown' => 0, 'bad_address' => false];

        if (!DB::connection()->getSchemaBuilder()->hasColumn(PeriodQueries::POSTINGS, 'decision_id')) {
            return $out;
        }

        $until = $this->held()->min('p.held_until');
        $out = ['held' => $this->held()->count(), 'until' => $until === null ? null : AgentDecisions::shown((string) $until)] + $out;

        if (!$this->installed()) {
            return $out;
        }

        $address = $this->address();
        $mails = DB::table(PeriodQueries::DECISIONS)->whereNull('closed_at')->whereIn('notice_state', [self::FAILED, self::UNKNOWN])
            ->selectRaw('notice_state, count(*) as n')->groupBy('notice_state')->pluck('n', 'notice_state');

        return ['failed' => (int) ($mails[self::FAILED] ?? 0), 'unknown' => (int) ($mails[self::UNKNOWN] ?? 0),
            'bad_address' => $address !== null && !AgentNoticeSetting::valid($address)] + $out;
    }

    private function address(): mixed
    {
        return $this->setting->value(AgentNoticeSetting::key());
    }

    /** Whether the columns of the notice are there. */
    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasColumn(PeriodQueries::DECISIONS, 'notice_state');
    }

    /** The decisions in effect whose adjustment is held now, as AgentDecisions::stateOf() tells it. */
    private function held(): Builder
    {
        return DB::table(PeriodQueries::DECISIONS . ' as d')->join(PeriodQueries::POSTINGS . ' as p', 'p.decision_id', '=', 'd.id')
            ->whereNull('d.closed_at')->where('p.status', PostingRecord::WAITING)->where('p.held_until', '>', Timestamp::format(Carbon::now()));
    }

    /** @return list<object> held adjustments without a mail, and those whose last try failed long enough ago */
    private function due(): array
    {
        return $this->held()->where(static function (Builder $q): void {
            $q->whereNull('d.notice_state');

            foreach (self::WAITS as $tries => $minutes) {
                $q->orWhere(static fn (Builder $q) => $q->where('d.notice_state', self::FAILED)->where('d.notice_tries', $tries)
                    ->where('d.notice_at', '<=', Carbon::now()->subMinutes($minutes)));
            }
        })->orderBy('d.id')->limit(self::PER_RUN)->get(['d.id', 'd.notice_tries', 'p.held_until'])->all();
    }

    private function body(string $until): string
    {
        return $this->text('body', ['until' => AgentDecisions::shown($until)]) . "\n\n" . $this->text('where') . ($this->tabUrl === '' ? '' : "\n" . $this->tabUrl) . "\n";
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace = []): string
    {
        $full = 'aFina::global.agent_hold_mail_' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($full, $replace, $locale);

            if (is_string($text) && $text !== $full) {
                return $text;
            }
        }

        return strtr(self::TEXTS[$key], array_combine(array_map(static fn ($name) => ':' . $name, array_keys($replace)), array_values($replace)));
    }
}

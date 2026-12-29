<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\BuyerMailException;
use Elcreator\aFina\BuyerMail\BuyerMails;
use Elcreator\aFina\Review\TakesProposals;
use Elcreator\aFina\Security\Permissions;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * The log of e-mails to buyers for the manager and the agent tools: which were sent, to a masked address, and why others
 * were not. A person has one sent again; an agent only proposes it. No text, link or whole address is in here.
 */
final class BuyerMailLog
{
    public const STATUSES = [BuyerMail::WAITING, BuyerMail::SENDING, BuyerMail::SENT, BuyerMail::SKIPPED, BuyerMail::FAILED, BuyerMail::UNCONFIRMED];

    public function __construct(private Container $app, private Access $access, private LoggerInterface $log, private ?WriteGate $gate = null)
    {
    }

    /**
     * @param array<string, mixed> $a `order`, `document` (number or aFina id), `purpose`, `status`, `environment`, `page`, `limit`
     * @return array{total: int, page: int, limit: int, has_more: bool, emails: list<array<string, mixed>>}
     */
    public function list(array $a): array
    {
        $this->access->require(Permissions::VIEW);

        if (!self::installed()) {
            throw AdminFailure::refused('The tables of e-mails to buyers are missing or old; run the migrations.');
        }

        $page = $this->number($a, 'page', 1, 100000);
        $limit = $this->number($a, 'limit', 20, Operations::PAGE_LIMIT);
        $query = DB::table(BuyerMails::TABLE);

        foreach (['purpose' => BuyerMail::PURPOSES, 'status' => self::STATUSES, 'environment' => ['live', 'test']] as $key => $known) {
            if (($value = self::text($a, $key, 32)) !== '') {
                in_array($value, $known, true) ? $query->where($key, $value) : throw AdminFailure::invalid($key, "{$key} is one of " . implode(', ', $known) . '.');
            }
        }

        if (($order = self::text($a, 'order', 191)) !== '') {
            $query->where('local_id', $order);
        }

        if (($document = self::text($a, 'document', 191)) !== '') {
            $query->where('purpose', '<>', BuyerMail::PAYMENT_THANKS)->where(static fn (Builder $q) => $q->where('occasion', $document)
                ->orWhereIn('occasion', DB::table('afina_documents')->where('number', $document)->limit(100)->pluck('uuid')->all()));
        }

        $total = (clone $query)->count();

        return ['total' => $total, 'page' => $page, 'limit' => $limit, 'has_more' => $page * $limit < $total,
            'emails' => $this->views($query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get()->all())];
    }

    /**
     * The e-mails about these documents, newest first.
     *
     * @param list<string> $ids
     * @return array<string, list<array<string, mixed>>> by document id
     */
    public function ofDocuments(array $ids): array
    {
        if ($ids === [] || !self::installed()) {
            return [];
        }

        $out = [];

        foreach ($this->views(DB::table(BuyerMails::TABLE)->whereIn('occasion', $ids)->where('purpose', '<>', BuyerMail::PAYMENT_THANKS)->orderByDesc('id')->get()->all()) as $view) {
            $out[$view['document']['id']][] = $view;
        }

        return $out;
    }

    /**
     * Has an e-mail sent again. For one nobody knows the end of this closes its review too.
     *
     * @param array<string, mixed> $a `mail`, `reason`, `confirm`
     * @return array{id: string, resend_of: string, status: string}
     */
    public function resend(array $a): array
    {
        $this->gate?->check(true);
        $this->access->require(Permissions::MANAGE);

        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::refused('Only a person has an e-mail sent again: propose it with afina.buyer_mail.propose.', 403);
        }

        $id = $this->id($a, 'mail');
        $reason = $this->reason($a, 500);

        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', 'Confirm that the buyer gets this e-mail: it cannot be taken back.');
        }

        try {
            $mail = $this->app->make(BuyerMails::class)->resend($id, $this->access->actorId(), $reason);
        } catch (BuyerMailException $e) {
            throw AdminFailure::conflict($e->getMessage());
        }

        $this->log->info('aFina e-mail to a buyer is sent again.', ['mail' => $id, 'new' => $mail->id, 'actor' => $this->access->actorId()]);

        return ['id' => $mail->id, 'resend_of' => $id, 'status' => $mail->status];
    }

    /**
     * Asks a person to have an e-mail sent again: shown in Reviews with the reason, in place of an earlier proposal.
     *
     * @param array<string, mixed> $a `id`, `reason`
     * @return array{id: string, status: string}
     */
    public function propose(array $a): array
    {
        $this->gate?->check(false);
        $this->access->require(Permissions::MANAGE);
        $id = $this->id($a, 'id');
        $reason = $this->reason($a, TakesProposals::MAX_REASON);

        try {
            $this->app->make(BuyerMails::class)->proposeResend($id, $this->access->actorId(), $reason);
        } catch (BuyerMailException $e) {
            throw AdminFailure::conflict($e->getMessage());
        }

        $this->log->info('aFina proposal to send an e-mail to a buyer again kept.', ['mail' => $id, 'actor' => $this->access->actorId()]);

        return ['id' => $id, 'status' => 'proposed'];
    }

    /**
     * @param list<object> $rows
     * @return list<array<string, mixed>>
     */
    private function views(array $rows): array
    {
        $ids = array_values(array_unique(array_map(static fn (object $r) => (string) $r->occasion, array_filter($rows, static fn (object $r) => $r->purpose !== BuyerMail::PAYMENT_THANKS))));
        $numbers = $ids === [] ? [] : DB::table('afina_documents')->whereIn('uuid', $ids)->pluck('number', 'uuid')->all();
        $utc = static fn (mixed $seconds) => $seconds === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $seconds);

        // One that waits for a payment keeps that reason, and the code tells what else holds it.
        $held = static fn (object $r) => $r->status === BuyerMail::WAITING && $r->error_code === BuyerMail::ORDER_CANCELLED;
        $reason = static fn (object $r) => $held($r) ? BuyerMail::ORDER_CANCELLED : $r->reason;

        return array_map(fn (object $r) => [
            'id' => (string) $r->uuid,
            'environment' => (string) $r->environment,
            'order' => (string) $r->local_id,
            'order_type' => (string) $r->local_type,
            'order_source' => (string) $r->source,
            'purpose' => (string) $r->purpose,
            'document' => $r->purpose === BuyerMail::PAYMENT_THANKS ? null : ['id' => (string) $r->occasion, 'number' => $numbers[$r->occasion] ?? null],
            'payment' => $r->purpose === BuyerMail::PAYMENT_THANKS ? (string) $r->occasion : null,
            // The service by its name, as there may be several.
            'sender' => $r->sender === BuyerMail::SERVICE ? (string) $r->provider : $r->sender,
            'to' => $r->address_masked,
            'status' => (string) $r->status,
            'reason' => $reason($r),
            'reason_text' => $reason($r) === null ? null : $this->reasonText((string) $reason($r)),
            'error_code' => $held($r) ? null : $r->error_code,
            'attempts' => (int) $r->attempts,
            'at' => $utc($r->settled_ts ?? $r->claimed_ts ?? $r->decided_ts),
            'happened_at' => $utc($r->happened_ts),
            'zone' => $r->day_zone,
            'zone_from' => $r->day_zone_from,
            'due_at' => $r->status === BuyerMail::WAITING ? $utc($r->due_ts) : null,
            'resend_of' => $r->resend_of === '' ? null : (string) $r->resend_of,
            'resend_by' => $r->resend_by,
            'sent_again' => $r->resent_ts !== null,
            'can_send_again' => BuyerMails::repeatable($r),
            'proposed' => $r->proposed_ts === null ? null : ['by' => $r->proposed_by, 'at' => $utc($r->proposed_ts)],
        ], $rows);
    }

    private static function installed(): bool
    {
        return Schema::hasColumn(BuyerMails::TABLE, BuyerMails::LAST_COLUMN);
    }

    private function reasonText(string $reason): string
    {
        $key = 'aFina::global.ui_mail_reason_' . $reason;

        foreach ($this->app->bound('translator') ? [null, 'en'] : [] as $locale) {
            $text = $this->app->make('translator')->get($key, [], $locale);

            if (is_string($text) && $text !== $key) {
                return $text;
            }
        }

        return $reason;
    }

    /** @param array<string, mixed> $a */
    private static function text(array $a, string $key, int $max): string
    {
        $value = is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        return strlen($value) <= $max ? $value : throw AdminFailure::invalid($key, "{$key} is at most {$max} bytes.");
    }

    /** @param array<string, mixed> $a */
    private function id(array $a, string $key): string
    {
        $id = strtolower(self::text($a, $key, 36));

        return Str::isUuid($id) ? $id : throw AdminFailure::invalid($key, "{$key} is the id of an e-mail from afina.buyer_mail.list.");
    }

    /** @param array<string, mixed> $a */
    private function reason(array $a, int $max): string
    {
        $reason = self::text($a, 'reason', $max);

        return $reason !== '' ? $reason : throw AdminFailure::invalid('reason', 'A reason is required: say why it is sent again.');
    }

    /** @param array<string, mixed> $a */
    private function number(array $a, string $key, int $default, int $max): int
    {
        $value = $a[$key] ?? '';

        if ($value === '') {
            return $default;
        }

        return is_numeric($value) ? max(1, min($max, (int) $value)) : throw AdminFailure::invalid($key, "{$key} is a number.");
    }
}

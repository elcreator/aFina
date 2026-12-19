<?php

namespace Elcreator\aFina\Addresses;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Commerce\OrderSources;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerException;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Review\ResolvesWithActionInputs;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewActionInput;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * What a person has to do about addresses: switch the rule on (one item, first, with what the newest orders lack) and
 * complete the orders that wait for one (AddressRequests).
 */
final class AddressReviews implements ResolvesWithActionInputs
{
    public const KEY = 'order_address';
    public const RULE = 'rule';

    public const NOT_ENFORCED = 'ADDRESS_RULE_OFF';
    public const ENFORCED = 'ADDRESS_RULE_SWITCHED_ON';
    public const MISSING = 'ORDER_ADDRESS_MISSING';

    private const SWITCH_ON = 'switch_on';
    private const COMPLETE = 'complete';
    private const NOBODY = 'nobody';

    /** The newest orders the warning looks at. */
    private const SAMPLE = 20;

    /**
     * @param \Closure(): ?OrderProviderInterface $orders the site's order source
     * @param \Closure(): ?OrderAddressWriter $writer
     */
    public function __construct(
        private AddressRule $rule,
        private AddressRequests $requests,
        private DocumentIssuers $issuers,
        private \Closure $orders,
        private \Closure $writer,
        private OrderSources $sources,
        private ?Translator $translator = null,
    ) {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_order_address';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        $rule = $this->ruleOpen();

        return (int) $this->requests->open()?->when($since !== null, static fn ($q) => $q->where('asked_at', '>=', Carbon::instance($since)))->count()
            + ($rule !== null && ($since === null || $rule->greaterThanOrEqualTo($since)) ? 1 : 0);
    }

    public function open(int $page, array $filters = []): array
    {
        $page = max(1, $page);
        $code = isset($filters['code']) ? (string) $filters['code'] : null;
        $rule = $this->ruleOpen() === null ? null : $this->ruleItem();
        $rule = $rule === null || ($code !== null && $code !== $rule->code) ? null : $rule;
        $first = $rule === null ? 0 : 1;
        $rows = $code !== null && $code !== self::MISSING ? [] : (array) $this->requests->open()?->orderBy('asked_at')->orderBy('id')
            ->offset(max(0, ($page - 1) * self::PAGE_SIZE - $first))->limit(self::PAGE_SIZE - ($page === 1 ? $first : 0))->get()->all();

        return [...($page === 1 && $rule !== null ? [$rule] : []), ...array_map($this->item(...), $rows)];
    }

    public function find(string $id): ?ReviewItem
    {
        if ($id === self::RULE) {
            return $this->ruleOpen() === null ? null : $this->ruleItem();
        }

        $row = $this->requests->open()?->where('id', $id)->first();

        return $row === null ? null : $this->item($row);
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        if ($id === self::RULE) {
            $this->rule->enforced() || throw new ReviewException('This review closes only when the rule is switched on.');
            $this->rule->note();

            return;
        }

        $order = self::identity($this->row($id));
        $missing = AddressCheck::missing($this->order($order)?->billingAddress);

        if ($missing !== []) {
            throw new ReviewException('The order still lacks: ' . implode(', ', $missing) . '. Complete it, or dismiss the review when the order needs no address any more.');
        }

        $this->requests->close($order, AddressRequests::DONE, $actor, $reason);
        $this->issuers->decideAgain($order, mb_strcut($actor, 0, 64), 'address completed');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        if ($id === self::RULE) {
            $this->resolve($id, $actor, $reason);

            return;
        }

        $this->requests->close(self::identity($this->row($id)), AddressRequests::DISMISSED, $actor, $reason);
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $this->resolveWithInputs($id, $action, $actor, $reason, []);
    }

    public function resolveWithInputs(string $id, string $action, string $actor, string $reason, array $inputs): void
    {
        $actor = mb_strcut($actor, 0, 64);

        if ($id === self::RULE && $action === self::SWITCH_ON) {
            $this->rule->switchOn($actor, $reason) || throw new ReviewException('The rule is on already.');
            $this->rule->note();

            return;
        }

        $order = self::identity($this->row($id));

        match ($action) {
            self::COMPLETE => $this->complete($order, $actor, $reason, $inputs),
            self::NOBODY => $this->nobody($order, $actor, $reason),
            default => throw new ReviewException('Unknown decision.'),
        };
    }

    /** @param array<string, string|bool> $inputs */
    private function complete(OrderIdentity $order, string $actor, string $reason, array $inputs): void
    {
        $writer = $this->writer($order) ?? throw new ReviewException("aFina cannot change the orders of {$order->source}; complete the address there.");
        $address = $this->order($order)?->billingAddress;
        $fields = array_filter(array_intersect_key($inputs, array_flip(AddressCheck::FIELDS)), static fn ($value) => is_string($value) && $value !== '');

        if (isset($fields[AddressCheck::COUNTRY])) {
            $fields[AddressCheck::COUNTRY] = Countries::code($fields[AddressCheck::COUNTRY])
                ?? throw new ReviewException('The country is a two-letter code such as SK, or the name of one country.');
        }

        $missing = AddressCheck::missing(new PostalAddress(
            line1: $fields[AddressCheck::STREET] ?? $address?->line1,
            city: $fields[AddressCheck::CITY] ?? $address?->city,
            postcode: $fields[AddressCheck::POSTCODE] ?? $address?->postcode,
            country: $fields[AddressCheck::COUNTRY] ?? $address?->country,
            countryText: isset($fields[AddressCheck::COUNTRY]) ? null : $address?->countryText,
        ));

        if ($missing !== []) {
            throw new ReviewException('The address still lacks: ' . implode(', ', $missing) . '.');
        }

        try {
            $writer->write($order->localId, $fields, $actor);
        } catch (NotFoundException) {
            throw new ReviewException('The order does not exist any more; dismiss the review.');
        }

        $this->requests->close($order, AddressRequests::DONE, $actor, $reason);
        $this->issuers->decideAgain($order, $actor, 'address completed');
    }

    private function nobody(OrderIdentity $order, string $actor, string $reason): void
    {
        try {
            $this->issuers->assign($order, IssuerDecision::NOBODY, $actor, $reason);
        } catch (IssuerException|\InvalidArgumentException $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        }

        $this->requests->close($order, AddressRequests::DISMISSED, $actor, $reason);
    }

    /** Since when the rule needs a person: it is off in a shop, or aFina switched it on because documents need it. */
    private function ruleOpen(): ?Carbon
    {
        $row = $this->rule->row();

        if ($row === null || $row->noted_at !== null || $row->enforced_by === 'install' || ($row->enforced_at === null && $this->sources->names() === [])) {
            return null;
        }

        return Carbon::parse((string) ($row->enforced_at ?? $row->created_at));
    }

    private function ruleItem(): ReviewItem
    {
        $row = $this->rule->row();
        $on = $row?->enforced_at !== null;
        $why = $on ? ['switched_on_by' => (string) $row->enforced_by] : [];

        return new ReviewItem(
            self::RULE,
            $on ? self::ENFORCED : self::NOT_ENFORCED,
            'address_rule',
            Carbon::parse((string) ($on ? $row->enforced_at : $row?->created_at)),
            $this->text($on ? 'review_address_rule_on_title' : 'review_address_rule_title'),
            $this->text($on ? 'review_address_rule_on_remedy' : 'review_address_rule_remedy'),
            $why + $this->sample(),
            $on ? [] : [new ReviewAction(self::SWITCH_ON, 'aFina::global.review_address_switch_on', 'aFina::global.review_address_switch_on_confirm')],
            $on ? ReviewItem::CLOSABLE_ANY : ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /** @return array<string, int|string> how many of the newest orders lack what, so the owner sees whether the checkout sends it */
    public function sample(): array
    {
        // As aFina last saw them, whatever shop they come from. Older orders read in later have a higher id, so more are looked at.
        $orders = DB::table('afina_source_state')->where('local_type', 'order')->whereNull('deleted_at')->whereNotNull('last_snapshot')
            ->orderByDesc('id')->limit(5 * self::SAMPLE)->pluck('last_snapshot')
            ->map(static fn ($json) => (array) json_decode((string) $json, true))->sortByDesc('created_at')->take(self::SAMPLE);

        if ($orders->isEmpty()) {
            return ['newest_orders' => 0];
        }

        $counts = array_fill_keys(AddressCheck::FIELDS, 0);
        $incomplete = [];

        foreach ($orders as $order) {
            $address = (array) ($order['billing_address'] ?? []);
            $text = static fn (string $key): ?string => is_scalar($address[$key] ?? null) ? (string) $address[$key] : null;
            $missing = AddressCheck::missing(new PostalAddress(line1: $text('line1'), city: $text('city'), postcode: $text('postcode'),
                
                // Read again: an order from before the update is stored without the code of a country written as text.
                country: Countries::fromProfile($text('country_text')) ?? Countries::code($text('country'))));
            $missing !== [] && $incomplete[] = $order;

            foreach ($missing as $field) {
                $counts[$field]++;
            }
        }

        $out = ['newest_orders' => $orders->count(), 'without_address' => count($incomplete)];

        foreach (array_filter($counts) as $field => $count) {
            $out['without_' . $field] = $count;
        }

        return $out + ($incomplete === [] ? [] : ['last_without_address' => "order {$incomplete[0]['local_id']}, {$incomplete[0]['created_at']}"]);
    }

    private function item(object $row): ReviewItem
    {
        $order = self::identity($row);
        $missing = array_values(array_intersect(AddressCheck::FIELDS, explode(',', (string) $row->missing)));
        $actions = [];

        if ($this->writer($order) !== null) {
            // Not known yet whether the country has postal codes.
            $optional = in_array(AddressCheck::COUNTRY, $missing, true) && !in_array(AddressCheck::POSTCODE, $missing, true) ? [AddressCheck::POSTCODE] : [];
            $actions[] = new ReviewAction(self::COMPLETE, 'aFina::global.review_address_complete', inputs: array_map(
                static fn (string $field) => new ReviewActionInput($field, 'text', 'aFina::global.address_field_' . $field, !in_array($field, $optional, true),
                    help: match ($field) {
                        AddressCheck::COUNTRY => 'aFina::global.address_field_country_help',
                        AddressCheck::POSTCODE => 'aFina::global.address_field_postcode_help',
                        default => '',
                    }),
                [...$missing, ...$optional],
            ));
        }

        if ($row->cause === AddressRequests::DOCUMENT) {
            $actions[] = new ReviewAction(self::NOBODY, 'aFina::global.review_issuer_nobody', 'aFina::global.review_issuer_nobody_confirm');
        }

        return new ReviewItem(
            (string) $row->id,
            self::MISSING,
            'order:' . $order->localId,
            Carbon::parse((string) $row->asked_at),
            $this->text('review_address_title', ['order' => $order->localId]),
            $this->text('review_address_remedy'),
            [
                'missing' => implode(', ', $missing),
                'needed_for' => (string) $row->cause,
                'order' => "{$order->source} {$order->localType} {$order->localId}",
                'environment' => $order->environment,
            ],
            $actions,
        );
    }

    private function row(string $id): object
    {
        return $this->requests->open()?->where('id', $id)->first() ?? throw new ReviewException('The review is unknown or closed already.');
    }

    private function writer(OrderIdentity $order): ?OrderAddressWriter
    {
        $writer = $order->localType === 'order' ? ($this->writer)() : null;

        return $writer?->source() === $order->source ? $writer : null;
    }

    private function order(OrderIdentity $order): ?OrderSnapshot
    {
        $provider = $order->localType === 'order' ? ($this->orders)() : null;

        try {
            $snapshot = $provider?->get($order->localId);
        } catch (NotFoundException) {
            return null;
        }

        return $snapshot?->source === $order->source ? $snapshot : null;
    }

    private static function identity(object $row): OrderIdentity
    {
        return new OrderIdentity((string) $row->environment, (string) $row->source, (string) $row->local_id, (string) $row->local_type);
    }

    private function text(string $key, array $replace = []): string
    {
        $key = 'aFina::global.' . $key;

        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($key, $replace, $locale);

            if (is_string($text) && $text !== $key) {
                return $text;
            }
        }

        return $key . ($replace === [] ? '' : ' ' . implode(' ', $replace));
    }
}

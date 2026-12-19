<?php

namespace Elcreator\aFina\Documents\Issuers;

use Carbon\Carbon;
use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewAction;
use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\DB;

/**
 * The orders nobody could be chosen for (DocumentIssuers), one review per order however many services wait for it.
 * An item closes when an operator chooses a service, or by itself once a later claim can decide.
 */
final class IssuerReviews implements ResolvesWithAction
{
    public const KEY = 'document_issuer';

    private const ASSIGN = 'assign.';
    private const NOBODY = 'nobody';

    /** @var array<string, array<string, string>> label by provider, per environment */
    private array $issuing = [];

    public function __construct(private DocumentIssuers $issuers, private IssuerRegistry $registry, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_document_issuer';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->query()->when($since !== null, static fn ($q) => $q->where('created_at', '>=', Carbon::instance($since)))->count();
    }

    public function open(int $page, array $filters = []): array
    {
        $this->issuing = [];

        return $this->query()->when(isset($filters['code']), static fn ($q) => $q->where('code', (string) $filters['code']))
            ->orderBy('created_at')->orderBy('id')->offset((max(1, $page) - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->get()
            ->map(fn (object $row) => $this->item(IssuerAssignment::fromRow($row)))->values()->all();
    }

    public function find(string $id): ?ReviewItem
    {
        $row = $this->query()->where('id', $id)->first();
        $this->issuing = [];

        return $row === null ? null : $this->item(IssuerAssignment::fromRow($row));
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('This review closes only when a service is chosen.');
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        throw new ReviewException('This review closes only when a service is chosen.');
    }

    public function resolveWith(string $id, string $action, string $actor, string $reason): void
    {
        $row = $this->query()->where('id', $id)->first() ?? throw new ReviewException('The review is unknown or decided already.');
        $provider = $action === self::NOBODY ? IssuerDecision::NOBODY : (str_starts_with($action, self::ASSIGN) ? substr($action, strlen(self::ASSIGN)) : '');

        if ($provider === '') {
            throw new ReviewException('Unknown decision.');
        }

        try {
            $this->issuers->assign(IssuerAssignment::fromRow($row)->order, $provider, mb_strcut($actor, 0, 64), $reason, true);
        } catch (IssuerException|\InvalidArgumentException $e) {
            throw new ReviewException($e->getMessage(), 0, $e);
        }
    }

    private function query()
    {
        return DB::table('afina_document_issuers')->where('state', '!=', IssuerAssignment::ASSIGNED);
    }

    private function item(IssuerAssignment $a): ReviewItem
    {
        $conflict = $a->state === IssuerAssignment::CONFLICT;
        $actions = [];

        foreach (array_slice($conflict ? $this->labels($a->providers) : $this->issuing($a->order->environment), 0, ReviewItem::MAX_ACTIONS - 1, true) as $provider => $label) {
            $actions[] = new ReviewAction(self::ASSIGN . $provider, $this->text($conflict ? 'review_issuer_keep' : 'review_issuer_assign', ['provider' => $label]));
        }

        if (!$conflict) {
            $actions[] = new ReviewAction(self::NOBODY, 'aFina::global.review_issuer_nobody', 'aFina::global.review_issuer_nobody_confirm');
        }

        return new ReviewItem(
            $a->id,
            $a->code,
            'order:' . $a->order->localId,
            $a->createdAt,
            $this->text($conflict ? 'review_issuer_conflict_title' : 'review_issuer_title', ['order' => $a->order->localId, 'providers' => implode(', ', $a->providers)]),
            $this->text('remedy_' . strtolower($a->code)),
            [
                'why' => $a->reason,
                'order' => "{$a->order->source} {$a->order->localType} {$a->order->localId}",
                'environment' => $a->order->environment,
                'country' => $a->country,
            ],
            $actions,
            ReviewItem::CLOSABLE_ACTIONS_ONLY,
        );
    }

    /** @return array<string, string> label by provider of the services an order of the environment can be given to */
    private function issuing(string $environment): array
    {
        if (!isset($this->issuing[$environment])) {
            $providers = [];

            foreach ($this->registry->all() as $provider => $issuer) {
                try {
                    $issuer->issuesIn($environment) && $providers[] = $provider;
                } catch (\Throwable) {
                    // Not offered while it cannot answer; the others still are.
                }
            }

            $this->issuing[$environment] = $this->labels($providers);
        }

        return $this->issuing[$environment];
    }

    /**
     * @param list<string> $providers
     * @return array<string, string>
     */
    private function labels(array $providers): array
    {
        $labels = [];

        foreach ($providers as $provider) {
            $label = trim((string) $this->registry->get($provider)?->label());
            $labels[$provider] = $label === '' ? $provider : $this->translated($label);
        }

        return $labels;
    }

    private function text(string $key, array $replace = []): string
    {
        return $this->translated('aFina::global.' . $key, $replace);
    }

    private function translated(string $key, array $replace = []): string
    {
        foreach ($this->translator === null ? [] : [null, 'en'] as $locale) {
            $text = $this->translator->get($key, $replace, $locale);

            if (is_string($text) && $text !== $key) {
                return $text;
            }
        }

        return $key . ($replace === [] ? '' : ' ' . implode(' ', $replace));
    }
}

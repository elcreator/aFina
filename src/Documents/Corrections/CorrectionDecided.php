<?php

namespace Elcreator\aFina\Documents\Corrections;

use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Security\Actor;

/**
 * A person decided about a correction by hand (docs/legal-documents.md#the-event-of-a-decision). Published by CorrectionDecisions in the
 * transaction that stores the decision, once per decision. No money moved with it: it is no refund and no reason to issue a document.
 *
 * It may leave the site (a consumer can take every type), so it has ids, codes and amounts only: never the ref of a settlement, which
 * is the evidence for money outside aFina, nor the key, the evidence, the note or who decided.
 */
final class CorrectionDecided
{
    public const TYPE = 'CorrectionDecided';
    public const VERSION = 1;
    public const SOURCE = 'afina';
    public const ENTITY = 'document_correction';

    public const PERSON = 'person';
    public const AGENT = 'agent';

    /**
     * @param CorrectionRecord $correction as it was before the decision
     * @param object $original afina_documents row of the corrected document
     * @param array<string, int|string|null> $decision what the decision adds: decision_id, decision, amount_minor and what applies to it; null is left out
     */
    public static function event(CorrectionRecord $correction, object $original, array $decision, string $actor, \DateTimeInterface $at): IntegrationEvent
    {
        $at = Timestamp::format($at);

        return new IntegrationEvent(IntegrationEvent::newId(), self::TYPE, self::VERSION, self::SOURCE, self::ENTITY, $correction->id, null, $at, $at,
            IntegrationEvent::newId(), null, array_filter([
                'correction_id' => $correction->id,
                'correction_source' => $correction->source,
                'document_id' => $correction->originalId,
                'environment' => (string) $original->environment,
                'currency' => $correction->currency,
            ] + $decision + [
                'decided_by' => Actor::isAgent($actor) ? self::AGENT : self::PERSON,
                'decided_at' => $at,
            ], static fn (mixed $value) => $value !== null));
    }
}

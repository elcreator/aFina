<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Events\Timestamp;

/** The answer of one check for one scope: nothing found, findings, or nothing to check. */
final readonly class SetupResult
{
    /** Findings kept of one answer; the most urgent stay. */
    public const MAX_FINDINGS = 20;

    /** @var list<SetupFinding> the most urgent first */
    public array $findings;

    /** @var array<string, string> */
    public array $params;

    /** Null: the check does not say. A result without a service's evidence rests on this site's data. */
    public ?SetupBasis $basis;

    /**
     * @param list<SetupFinding> $findings
     * @param string $note translation key or text: what was looked at, or why it does not apply
     * @param array<string, scalar> $params of the note
     * @param ?\DateTimeInterface $evidenceAt when a service last confirmed what the answer relies on; null when it
     *        relies on the data of this site alone
     * @param ?SetupBasis $basis what the answer rests on; left out, it is local data without evidence and unstated with it,
     *        because a package that sets evidence but does not say whether the service was a test one must not read as live
     */
    private function __construct(public SetupStatus $status, array $findings, public string $note, array $params, public ?\DateTimeInterface $evidenceAt, ?SetupBasis $basis = null)
    {
        $this->basis = $basis ?? ($evidenceAt === null ? SetupBasis::LOCAL : null);
        usort($findings, static fn (SetupFinding $a, SetupFinding $b) => $a->status->rank() <=> $b->status->rank());
        $this->findings = array_slice($findings, 0, self::MAX_FINDINGS);
        $this->params = array_map('strval', $params);
    }

    /**
     * Passed without findings, else as urgent as the worst of them.
     *
     * @param list<SetupFinding> $findings
     * @param array<string, scalar> $params
     */
    public static function of(array $findings, string $note = '', ?\DateTimeInterface $evidenceAt = null, array $params = [], ?SetupBasis $basis = null): self
    {
        $status = SetupStatus::PASSED;

        foreach ($findings as $finding) {
            $status = $finding->status->rank() < $status->rank() ? $finding->status : $status;
        }

        return new self($status, $findings, $note, $params, $evidenceAt, $basis);
    }

    /** @param string $why translation key or text */
    public static function inapplicable(string $why): self
    {
        return new self(SetupStatus::INAPPLICABLE, [], $why, [], null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'note' => SetupFinding::masked($this->note),
            'params' => SetupFinding::maskedParams($this->params),
            'evidence_at' => $this->evidenceAt === null ? null : Timestamp::format($this->evidenceAt),
            'basis' => $this->basis?->value,
            'findings' => array_map(static fn (SetupFinding $f) => $f->toArray(), $this->findings),
        ];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        $status = SetupStatus::from((string) $a['status']);

        // A damaged row must not read as passed.
        if (!is_array($a['findings'] ?? null)) {
            throw new SetupException('A stored setup answer has no findings.');
        }

        $result = $status === SetupStatus::INAPPLICABLE ? self::inapplicable((string) $a['note']) : self::of(
            array_map(SetupFinding::fromArray(...), array_values($a['findings'])),
            (string) ($a['note'] ?? ''),
            isset($a['evidence_at']) ? new \DateTimeImmutable((string) $a['evidence_at']) : null,
            (array) ($a['params'] ?? []),
            // Stored by 0.1.81 and before: no key, which reads as unstated or local by the rule above.
            is_string($a['basis'] ?? null) ? SetupBasis::tryFrom($a['basis']) : null,
        );

        return $result->status === $status ? $result : throw new SetupException('The status and the findings of a stored setup answer differ.');
    }
}

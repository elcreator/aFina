<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Guidance\GuidanceException;
use Elcreator\aFina\Guidance\SettingId;
use Elcreator\aFina\Security\SecretMask;

/**
 * One gap in the setup, or the reason why a check could not be completed. It is about the setup, never about one
 * order, payment or document: those belong in a {@see \Elcreator\aFina\Review\ReviewSource}.
 *
 * Texts are translation keys (any namespace) or plain text, with $params in their placeholders. They carry no
 * customer data and no secrets.
 */
final readonly class SetupFinding
{
    /** @var array<string, string> */
    public array $params;

    /**
     * @param SetupStatus $status ATTENTION, BLOCKED or UNKNOWN
     * @param string $code stable, such as `mapping_missing`
     * @param string $message what is missing, or why the check could not be completed
     * @param string $affects the work it touches
     * @param ?bool $continues whether that work goes on meanwhile; null when not known
     * @param string $action what to do next
     * @param array<string, scalar> $params
     * @param ?\DateTimeInterface $deadline a date the package knows; never one worked out from a guess
     * @param string $deadlineSource where the date comes from: the provision, or the notice of the service
     * @param string $subject the setting id of the decision the finding is about, such as `question:example.gift_cards`; with a
     *        `who` of an accountant or tax adviser the decision is listed for professional review. The connection is the scope's
     */
    public function __construct(
        public SetupStatus $status,
        public string $code,
        public string $message,
        public string $affects = '',
        public ?bool $continues = null,
        public SetupRole $who = SetupRole::MANAGER,
        public string $action = '',
        public ?SetupTarget $target = null,
        array $params = [],
        public ?\DateTimeInterface $deadline = null,
        public string $deadlineSource = '',
        public string $subject = '',
    ) {
        if (!in_array($status, [SetupStatus::ATTENTION, SetupStatus::BLOCKED, SetupStatus::UNKNOWN], true)) {
            throw new SetupException('A finding needs attention, blocks or is unknown.');
        }

        if (preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $code) !== 1 || trim($message) === '') {
            throw new SetupException('A finding has a code in lower case and a message.');
        }

        if ($deadline !== null && trim($deadlineSource) === '') {
            throw new SetupException('A deadline names its source.');
        }

        if ($subject !== '') {
            try {
                SettingId::parse($subject);
            } catch (GuidanceException) {
                throw new SetupException('The subject of a finding is a setting id such as question:example.gift_cards.');
            }
        }

        $this->params = array_map('strval', $params);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status->value,
            'code' => $this->code,
            'message' => self::masked($this->message),
            'affects' => self::masked($this->affects),
            'continues' => $this->continues,
            'who' => $this->who->value,
            'action' => self::masked($this->action),
            'target' => $this->target?->toArray(),
            'params' => self::maskedParams($this->params),
            'deadline' => $this->deadline?->format('Y-m-d'),
            'deadline_source' => self::masked($this->deadlineSource),
            'subject' => $this->subject,
        ];
    }

    /** A translation key as it is; text without what looks like a secret. */
    public static function masked(string $text): string
    {
        return preg_match('/^[A-Za-z0-9_.:\\-]+$/D', $text) === 1 ? $text : SecretMask::redact($text, 1000);
    }

    /**
     * @param array<string, string> $params
     * @return array<string, string>
     */
    public static function maskedParams(array $params): array
    {
        return array_map(static fn (string $value) => SecretMask::redact($value, 300), $params);
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            SetupStatus::from((string) $a['status']),
            (string) $a['code'],
            (string) $a['message'],
            (string) ($a['affects'] ?? ''),
            $a['continues'] ?? null,
            SetupRole::from((string) $a['who']),
            (string) ($a['action'] ?? ''),
            is_array($a['target'] ?? null) ? SetupTarget::fromArray($a['target']) : null,
            (array) ($a['params'] ?? []),
            isset($a['deadline']) ? new \DateTimeImmutable((string) $a['deadline'], new \DateTimeZone('UTC')) : null,
            (string) ($a['deadline_source'] ?? ''),
            (string) ($a['subject'] ?? ''),
        );
    }
}

<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Documents\DocumentChange;

/** The packages that ask aFina before their service e-mails a buyer, by provider id. */
final class BuyerMailSenders
{
    /** @var array<string, BuyerMailSender> */
    private array $senders = [];

    /** @throws \InvalidArgumentException for a bad provider id or one another class took */
    public function register(BuyerMailSender $sender): void
    {
        $provider = $sender->provider();

        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || $provider === BuyerMail::AFINA) {
            throw new \InvalidArgumentException('A sender is registered under the provider id of its documents, such as fakturoid.');
        }

        if (isset($this->senders[$provider]) && $this->senders[$provider]::class !== $sender::class) {
            throw new \InvalidArgumentException("The sender {$provider} is already registered by " . $this->senders[$provider]::class . '.');
        }

        $this->senders[$provider] = $sender;
        ksort($this->senders);
    }

    public function get(string $provider): ?BuyerMailSender
    {
        return $this->senders[$provider] ?? null;
    }

    /** @return array<string, BuyerMailSender> by provider id, in its order */
    public function all(): array
    {
        return $this->senders;
    }
}

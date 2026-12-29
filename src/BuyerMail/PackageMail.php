<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;

/**
 * An e-mail another package wrote and wants sent with {@see PackageMails}. Holds the address and the text: never store or
 * log it.
 */
final readonly class PackageMail
{
    /** Who gets it: the buyer of an order, a third person the buyer named, a member such as a subscriber, or the people who run the site. */
    public const BUYER = 'buyer';
    public const RECIPIENT = 'recipient';
    public const MEMBER = 'member';
    public const OPERATOR = 'operator';

    public const AUDIENCES = [self::BUYER, self::RECIPIENT, self::MEMBER, self::OPERATOR];

    /** A shorter reference may stand in a text by chance. */
    private const TELLING_LENGTH = 8;

    /**
     * @param string $package the package that sends, by its plugin name (`aExample`, also the namespace of its translations) or composer name
     * @param string $kind what the e-mail is, a constant code such as `card_delivered`; its label is the translation `<package>::global.mail_kind_<kind>`
     * @param string $audience one of AUDIENCES
     * @param string $environment `live` or `test`
     * @param string $subject one line of plain text
     * @param string $html ready to send; its values are escaped already
     * @param ?OrderIdentity $order the order it is about
     * @param string $reference an id by which your own page finds it, such as the number of a row; see keptReference()
     * @throws \InvalidArgumentException for a package, kind, audience or environment no code should name
     */
    public function __construct(
        public string $package,
        public string $kind,
        public string $audience,
        public string $environment,
        #[\SensitiveParameter] public string $recipient,
        #[\SensitiveParameter] public string $subject,
        #[\SensitiveParameter] public string $html,
        public ?OrderIdentity $order = null,
        #[\SensitiveParameter] public string $reference = '',
    ) {
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}(?:/[A-Za-z0-9][A-Za-z0-9_.\-]{0,62})?$~D', $package) !== 1) {
            throw new \InvalidArgumentException('The package of an e-mail is a plugin name or a composer name.');
        }

        if (preg_match('/^[A-Za-z][A-Za-z0-9_\-]{0,63}$/D', $kind) !== 1) {
            throw new \InvalidArgumentException('The kind of an e-mail is a code of letters, digits, _ and -, at most 64.');
        }

        if (!in_array($audience, self::AUDIENCES, true)) {
            throw new \InvalidArgumentException('The audience of an e-mail is one of: ' . implode(', ', self::AUDIENCES) . '.');
        }

        if (!in_array($environment, ['live', 'test'], true) || ($order !== null && $order->environment !== $environment)) {
            throw new \InvalidArgumentException('The environment of an e-mail is live or test, the one of its order.');
        }
    }

    /**
     * The reference as the log keeps it. Null when there is none, when it is no plain code or id, and when it stands in the
     * e-mail itself: what a person gets there, such as a gift card code, may be worth money or open something.
     */
    public function keptReference(): ?string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,190}$/D', $this->reference) !== 1) {
            return null;
        }

        $bare = static fn (string $text): string => strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $text));
        $needle = $bare($this->reference);

        if (strlen($needle) >= self::TELLING_LENGTH) {
            // With and without the tags: a code may be split by them, or stand in a link. Also as the reader sees it, and as a link opens.
            foreach ([$this->subject, $this->html, strip_tags($this->html)] as $text) {
                $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                foreach ([$text, $decoded, rawurldecode($decoded)] as $form) {
                    if (str_contains($bare($form), $needle)) {
                        return null;
                    }
                }
            }
        }

        return $this->reference;
    }
}

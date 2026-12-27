<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\QueryException;

/**
 * The address where the buyer opens a legal document without a login (`afina_documents.buyer_url`). Whoever has it can
 * read the document, so it is no part of LegalDocument, events, exports, logs or agent answers.
 *
 * @internal for the kernel; packages call DocumentRegistry::setBuyerLink(), shop templates SCommerce\BuyerDocuments
 */
final class BuyerLink
{
    public const COLUMN = 'buyer_url';
    public const MAX_BYTES = 2048;

    /**
     * The address as given, with its query string: that may hold the key of the service.
     *
     * @throws \InvalidArgumentException without the address in the message
     */
    public static function checked(#[\SensitiveParameter] string $url): string
    {
        $url = trim($url);

        if (strlen($url) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The link of a document is at most ' . self::MAX_BYTES . ' bytes.');
        }

        // The host is matched by hand: parse_url() and browsers disagree about a backslash, for example.
        if (preg_match('~^https://(?:[a-z0-9.\-]+|\[[0-9a-f:.]+\])(?::\d{1,5})?(?:[/?#][\x21\x23-\x3b\x3d\x3f-\x5b\x5d-\x5f\x61-\x7e]*)?$~iD', $url) !== 1) {
            throw new \InvalidArgumentException('The link of a document is an absolute https address without a user name, a password, spaces or unencoded characters.');
        }

        return $url;
    }

    /** The same database error without the address among its bindings and texts; a caller can still tell a deadlock. */
    public static function withoutLink(QueryException $e, #[\SensitiveParameter] ?string $url): QueryException
    {
        $secrets = $url === null ? [] : [$url];
        $cause = $e->getPrevious();
        $clean = new class(SecretMask::scrub($cause?->getMessage() ?? '', $secrets), $e->getCode(), $e->errorInfo) extends \PDOException {
            public function __construct(string $message, int|string $code, ?array $info)
            {
                parent::__construct($message);
                $this->code = $code;
                $this->errorInfo = $info === null ? null : [$info[0] ?? null, $info[1] ?? null, $message];
            }
        };

        return new QueryException((string) $e->getConnectionName(), $e->getSql(),
            array_map(static fn (mixed $v) => $url !== null && $v === $url ? SecretMask::MASK : $v, $e->getBindings()), $clean);
    }
}

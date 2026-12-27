<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Security\Crypt;
use Elcreator\aFina\Security\CryptException;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;

/**
 * The address where the buyer opens a legal document without a login (`afina_documents.buyer_url`). Whoever has it can
 * read the document, so it is stored encrypted and is no part of LegalDocument, events, exports, logs or agent answers.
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

    /** The value to store: encrypted for its document, so neither the database nor a log of its queries gives the address. */
    public static function sealed(string $documentId, #[\SensitiveParameter] string $url): string
    {
        return self::crypt()->encrypt($url, self::context($documentId));
    }

    /** The address of a stored value; null without one, and when aFina's secret key cannot read it any more. */
    public static function opened(string $documentId, ?string $stored): ?string
    {
        try {
            return $stored === null ? null : self::crypt()->decrypt($stored, self::context($documentId));
        } catch (CryptException) {
            return null;
        }
    }

    /**
     * Encrypts the links of a previous key with the current one, so that the previous can be removed.
     *
     * @return array{rewritten: int, current: int, unreadable: list<string>} unreadable: ids of documents, left as they are
     */
    public static function rotate(Connection $db): array
    {
        $report = ['rewritten' => 0, 'current' => 0, 'unreadable' => []];

        if (!$db->getSchemaBuilder()->hasColumn('afina_documents', self::COLUMN)) {
            return $report;
        }

        $crypt = self::crypt();
        $db->table('afina_documents')->select(['id', 'uuid', self::COLUMN])->whereNotNull(self::COLUMN)
            ->chunkById(500, static function ($rows) use ($db, $crypt, &$report) {
                foreach ($rows as $row) {
                    [$stored, $context] = [(string) $row->{self::COLUMN}, self::context((string) $row->uuid)];

                    try {
                        // Only the value that was read: a link replaced or erased meanwhile stays so.
                        $rewritten = $crypt->needsRotation($stored, $context) && $db->table('afina_documents')->where('id', $row->id)
                            ->where(self::COLUMN, $stored)->update([self::COLUMN => $crypt->rotate($stored, $context)]) === 1;
                        $report[$rewritten ? 'rewritten' : 'current']++;
                    } catch (CryptException) {
                        $report['unreadable'][] = (string) $row->uuid;
                    }
                }
            });

        return $report;
    }

    private static function context(string $documentId): string
    {
        return 'document-link:' . $documentId;
    }

    private static function crypt(): Crypt
    {
        return Container::getInstance()->make(Crypt::class);
    }
}

<?php

namespace Elcreator\aFina\Privacy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Evolution CMS users named by an email, so a request by email alone reaches the data other packages keep under the
 * user id. One lookup for the console, the admin and MCP.
 */
final class CmsUsers
{
    /** Users listed per email; an email more users share is refused. */
    public const LIMIT = 20;

    /**
     * Ids (`user_attributes.internalKey`) of the users whose email equals this one in any case, ascending.
     *
     * @return list<string>
     *
     * @throws \OverflowException when more than LIMIT users share the email, so none is left out unnoticed
     */
    public static function idsByEmail(string $email, ?string $connection = null): array
    {
        $email = mb_strtolower(trim($email));

        // An empty needle would match every user saved without an email.
        if ($email === '' || !Schema::connection($connection)->hasTable('user_attributes')) {
            return [];
        }

        // Equality, not LIKE: an underscore in an address must not match any character. The SQL only narrows the
        // rows: an accent-insensitive collation also matches é for e, so each email is compared again here.
        $ids = [];
        $rows = DB::connection($connection)->table('user_attributes')
            ->select(['id', 'internalKey', 'email'])
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->where('internalKey', '>', 0)
            ->lazyById(100, 'id');
        foreach ($rows as $row) {
            if (mb_strtolower(trim((string) $row->email)) === $email) {
                $ids[(string) $row->internalKey] = true;
                if (count($ids) > self::LIMIT) {
                    break;
                }
            }
        }
        $ids = array_map('strval', array_keys($ids));
        sort($ids, SORT_NUMERIC);

        if (count($ids) > self::LIMIT) {
            throw new \OverflowException(sprintf('More than %d Evolution CMS users have this email.', self::LIMIT));
        }

        return $ids;
    }

    /**
     * Profile emails of the users with these ids (`user_attributes.internalKey`), empty without the table.
     *
     * @param list<string> $userIds
     * @return list<string>
     */
    public static function emailsByIds(array $userIds, ?string $connection = null): array
    {
        $ids = array_map('intval', preg_grep('/^[1-9][0-9]{0,18}$/D', $userIds) ?: []);

        if ($ids === [] || !Schema::connection($connection)->hasTable('user_attributes')) {
            return [];
        }

        return array_map('strval', DB::connection($connection)->table('user_attributes')->whereIn('internalKey', $ids)->pluck('email')->all());
    }
}

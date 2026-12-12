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
    public static function idsByEmail(string $email): array
    {
        $email = mb_strtolower(trim($email));

        // An empty needle would match every user saved without an email.
        if ($email === '' || !Schema::hasTable('user_attributes')) {
            return [];
        }

        // Equality, not LIKE: an underscore in an address must not match any character.
        $ids = DB::table('user_attributes')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('internalKey', '>', 0)
            ->distinct()
            ->orderBy('internalKey')
            ->limit(self::LIMIT + 1)
            ->pluck('internalKey')
            ->map(static fn ($id) => (string) $id)
            ->values()
            ->all();

        if (count($ids) > self::LIMIT) {
            throw new \OverflowException(sprintf('More than %d Evolution CMS users have this email.', self::LIMIT));
        }

        return $ids;
    }
}

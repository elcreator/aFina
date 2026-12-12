<?php

namespace Elcreator\aFina\Privacy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The sCommerce orders (`s_orders`) of a data subject: by the Evolution CMS user id or by the email in the order's
 * `user_info` snapshot. Read only: the orders belong to sCommerce and are usually kept for the tax retention period,
 * so the core lists them and never changes them.
 */
final class ShopOrders
{
    public const LOCATION = 'scommerce.orders';

    /** The reason an erasure lists each order for review with: anonymise it in sCommerce when its retention ends. */
    public const REASON = 'kept_by_scommerce';

    /**
     * @param list<string> $userIds Evolution CMS user ids
     * @param list<string> $emails
     * @return ?list<array{id: string, uuid: ?string, user_id: string, created_at: ?string, deleted_at: ?string, matched_by: list<string>}>
     *         null when sCommerce's order table is not there
     */
    public static function find(array $userIds, array $emails, ?string $connection = null): ?array
    {
        if (!Schema::connection($connection)->hasTable('s_orders')) {
            return null;
        }

        // user_id 0 is every guest, and a non-numeric id fails against a numeric column on PostgreSQL.
        $userIds = array_values(array_unique(array_map('intval', preg_grep('/^[1-9][0-9]{0,18}$/D', $userIds) ?: [])));
        $emails = array_values(array_unique(array_filter(array_map(static fn (string $e) => mb_strtolower(trim($e)), $emails), Erasures::isEmail(...))));

        if ($userIds === [] && $emails === []) {
            return [];
        }

        $query = DB::connection($connection)->table('s_orders')->where(function (Builder $q) use ($userIds, $emails) {
            if ($userIds !== []) {
                $q->orWhereIn('user_id', $userIds);
            }

            $column = $q->getGrammar()->wrap('user_info');
            $text = $q->getConnection()->getDriverName() === 'pgsql' ? "cast({$column} as text)" : $column;

            // A prefilter only: the email is confirmed in the decoded snapshot below. JSON may store a character escaped
            // (\/ , \u00e1, \u0027) and SQLite lowers ASCII only, so the prefilter is the longest run of characters
            // that no encoder escapes. ASCII letters and digits are never written as \uXXXX: sCommerce stores user_info
            // with PHP json_encode, which escapes only non-ASCII and `/`, so that form is not searched for.
            foreach ($emails as $email) {
                $runs = preg_split('/[^a-z0-9@.+_-]+/', $email);
                usort($runs, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
                $q->orWhereRaw("LOWER({$text}) LIKE ? ESCAPE '!'", ['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $runs[0]) . '%']);
            }
        });

        $orders = [];

        // All columns: uuid and deleted_at depend on the sCommerce version.
        foreach ($query->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $matched = [];

            if (in_array((int) ($row['user_id'] ?? 0), $userIds, true)) {
                $matched[] = 'user_id';
            }

            $info = is_string($row['user_info'] ?? null) ? json_decode($row['user_info'], true) : null;
            $email = is_array($info) && is_string($info['email'] ?? null) ? mb_strtolower(trim($info['email'])) : '';

            if ($email !== '' && in_array($email, $emails, true)) {
                $matched[] = 'email';
            }

            if ($matched !== []) {
                $orders[] = [
                    'id' => (string) $row['id'],
                    'uuid' => ($row['uuid'] ?? '') === '' ? null : (string) $row['uuid'],
                    'user_id' => (string) ($row['user_id'] ?? 0),
                    'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
                    'deleted_at' => isset($row['deleted_at']) ? (string) $row['deleted_at'] : null,
                    'matched_by' => $matched,
                ];
            }
        }

        return $orders;
    }
}

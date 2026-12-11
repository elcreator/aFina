<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Columns that may hold '' (no connection, no hash yet) become varchar on PostgreSQL, which pads a char(n) value
 * with spaces on read, so a stored '' came back as 36 spaces. MySQL, MariaDB and SQLite return char values unpadded
 * and keep their columns. The Finance half of the kernel migration of the same date. Idempotent; down() turns them back into char.
 */
return new class extends Migration {
    /** @var array<string, array<string, int>> table => column => length */
    public const COLUMNS = [
        'afina_payments' => ['connection_id' => 36],
        'afina_transactions' => ['connection_id' => 36],
        'afina_finance_webhook_receipts' => ['connection_id' => 36],
        'afina_subscriptions' => ['connection_id' => 36],
        'afina_subscription_invoices' => ['connection_id' => 36],
        'afina_payment_remote_locks' => ['connection_id' => 36],
        'afina_refund_claims' => ['connection_id' => 36, 'refund_uuid' => 36],
    ];

    public function up(): void
    {
        $this->retype('character', 'varchar');
    }

    public function down(): void
    {
        $this->retype('character varying', 'char');
    }

    private function retype(string $from, string $to): void
    {
        $db = Schema::getConnection();

        if ($db->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            $table = $db->getTablePrefix() . $table;

            foreach ($columns as $column => $length) {
                $type = DB::connection($db->getName())->selectOne(
                    'select data_type from information_schema.columns where table_schema = current_schema() and table_name = ? and column_name = ?',
                    [$table, $column],
                )?->data_type;

                if ($type === $from) {
                    // A char to varchar cast drops the padding, so stored '' values become '' again.
                    $db->statement("alter table \"{$table}\" alter column \"{$column}\" type {$to}({$length})");
                }
            }
        }
    }
};

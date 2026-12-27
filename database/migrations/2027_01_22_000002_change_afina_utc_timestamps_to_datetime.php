<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two columns hold UTC text but were made TIMESTAMP, which MySQL and MariaDB convert from the session's zone: a time the
 * clocks of that zone skip is moved or refused. As DATETIME they keep the text. The ALTER shows each stored value in the
 * same session zone it was written in, so the text stays. Other databases need no change.
 */
return new class extends Migration {
    /** table => [column, nullable] */
    private const COLUMNS = ['afina_facts' => ['occurred_at', false], 'afina_connections' => ['throttled_until', true]];

    public function up(): void
    {
        $this->change('timestamp', 'dateTime');
    }

    public function down(): void
    {
        $this->change('datetime', 'timestamp');
    }

    private function change(string $from, string $to): void
    {
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::COLUMNS as $table => [$column, $nullable]) {
            // Skipped when already changed: a second run or one that stopped halfway.
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column) || strtolower(Schema::getColumnType($table, $column)) !== $from) {
                continue;
            }

            Schema::table($table, static fn (Blueprint $t) => $t->{$to}($column, 3)->nullable($nullable)->change());
        }
    }
};

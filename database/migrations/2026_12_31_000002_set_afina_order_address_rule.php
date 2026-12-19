<?php

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new installation requires an address with every order at once. A site aFina already runs on only gets the warning:
 * its checkout may not send an address, and an update must not stop its sales.
 */
return new class extends Migration {
    private const FIRST = '2026_12_06_000001_create_afina_kernel_tables';
    private const PREVIOUS = '2026_12_31_000001_create_afina_order_addresses';

    public function up(): void
    {
        if (DB::table('afina_order_address_rule')->where('id', 1)->exists()) {
            return;
        }

        $now = Carbon::now();
        $running = $this->running();

        DB::table('afina_order_address_rule')->insertOrIgnore([
            'id' => 1,
            'enforced_at' => $running ? null : $now,
            'enforced_by' => $running ? null : 'install',
            'before' => $running ? json_encode($this->before()) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // Intentionally empty: the rule is not switched off.
    }

    /** In doubt yes: the warning can be answered, a stopped checkout loses orders. */
    private function running(): bool
    {
        foreach (['afina_connections', 'afina_source_state', 'afina_events', 'afina_checkpoints'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                return true;
            }
        }

        $app = Container::getInstance();
        $batches = $app->bound('migration.repository') && $app->make('migration.repository')->repositoryExists()
            ? $app->make('migration.repository')->getMigrationBatches() : [];

        // A site without any data yet: were its first tables made by an earlier run than this one?
        return isset($batches[self::PREVIOUS]) && ($batches[self::FIRST] ?? null) !== $batches[self::PREVIOUS];
    }

    /** @return array{rules: bool, connections: list<string>} what was there before the rule, so it is not taken for the owner's later decision */
    private function before(): array
    {
        $app = Container::getInstance();
        $rules = $app->bound('config') ? $app->make('config')->get('cms.settings.aFina.document_issuers.rules') : null;

        return [
            'rules' => is_array($rules) && ($rules['live'] ?? []) !== [],
            'connections' => array_map('strval', DB::table('afina_connections')->where('environment', 'live')->where('status', 'active')->pluck('id')->all()),
        ];
    }
};

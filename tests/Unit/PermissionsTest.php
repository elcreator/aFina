<?php

use Elcreator\aFina\Security\Permissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->app = afinaBoot();
    $this->migration = fn () => require afinaPath('database/migrations/2026_12_06_000013_add_afina_permissions.php');
});

/** The core 3.5 permission tables, as far as the migration uses them. */
function afinaCorePermissionTables(): void
{
    Schema::create('permissions_groups', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('lang_key')->default('');
        $t->timestamps();
    });
    Schema::create('permissions', function (Blueprint $t) {
        $t->increments('id');
        $t->string('name');
        $t->string('key');
        $t->string('lang_key')->default('');
        $t->unsignedInteger('group_id')->nullable();
        $t->unsignedInteger('disabled')->nullable();
        $t->timestamps();
    });
    Schema::create('role_permissions', function (Blueprint $t) {
        $t->increments('id');
        $t->string('permission');
        $t->unsignedInteger('role_id');
        $t->timestamps();
    });
}

it('does nothing without the core permission tables', function () {
    ($this->migration)()->up();

    expect(Schema::hasTable('permissions'))->toBeFalse();
});

it('registers the aFina permissions once and gives administrators view, manage and documents only', function () {
    afinaCorePermissionTables();

    ($this->migration)()->up();
    ($this->migration)()->up();

    $group = DB::table('permissions_groups')->where('name', 'aFina')->first();

    expect(DB::table('permissions_groups')->count())->toBe(1)
        ->and($group->lang_key)->toBe('aFina::global.permissions_group')
        ->and(DB::table('permissions')->where('group_id', $group->id)->orderBy('key')->pluck('key')->all())
        ->toBe(['afina_advice_answer', 'afina_capture', 'afina_documents_view', 'afina_manage', 'afina_refund', 'afina_release', 'afina_view'])
        ->and(DB::table('role_permissions')->where('role_id', 1)->orderBy('permission')->pluck('permission')->all())
        ->toBe([Permissions::DOCUMENTS, Permissions::MANAGE, Permissions::VIEW]);
});

it('adds the documents permission to a site that has the others, leaving a disabled permission disabled', function () {
    afinaCorePermissionTables();
    ($this->migration)()->up();
    DB::table('permissions')->where('key', Permissions::DOCUMENTS)->delete();
    DB::table('role_permissions')->where('permission', Permissions::DOCUMENTS)->delete();
    DB::table('permissions')->where('key', Permissions::REFUND)->update(['disabled' => 1]);
    $documents = require afinaPath('database/migrations/2026_12_15_000002_add_afina_documents_permission.php');

    $documents->up();
    $documents->up();

    expect(DB::table('permissions')->where('key', Permissions::DOCUMENTS)->count())->toBe(1)
        ->and(DB::table('permissions')->where('key', Permissions::REFUND)->value('disabled'))->toBe(1)
        ->and(DB::table('role_permissions')->where('permission', Permissions::DOCUMENTS)->pluck('role_id')->all())->toBe([1]);

    $documents->down();

    expect(DB::table('permissions')->where('key', Permissions::DOCUMENTS)->exists())->toBeFalse()
        ->and(DB::table('permissions')->count())->toBe(count(Permissions::ALL) - 1);
});

it('removes its permissions and group on down', function () {
    afinaCorePermissionTables();
    ($this->migration)()->up();

    ($this->migration)()->down();

    expect(DB::table('permissions')->count())->toBe(0)
        ->and(DB::table('role_permissions')->count())->toBe(0)
        ->and(DB::table('permissions_groups')->count())->toBe(0);
});

it('has an English label for every permission', function () {
    $messages = require afinaPath('lang/en/global.php');

    foreach ([...array_column(Permissions::ALL, 'lang_key'), 'aFina::global.permissions_group'] as $key) {
        expect($messages)->toHaveKey(substr($key, strlen('aFina::global.')));
    }
});

it('registers the answer permission without granting it to any role', function () {
    afinaCorePermissionTables();
    (require afinaPath('database/migrations/2026_12_06_000013_add_afina_permissions.php'))->up();
    DB::table('permissions')->where('key', Permissions::ADVICE_ANSWER)->delete();
    $migration = require afinaPath('database/migrations/2027_01_05_000025_add_afina_advice_answer_permission.php');
    $migration->up();
    $migration->up();

    expect(DB::table('permissions')->where('key', Permissions::ADVICE_ANSWER)->count())->toBe(1)
        ->and(DB::table('role_permissions')->where('permission', Permissions::ADVICE_ANSWER)->count())->toBe(0)
        ->and(Permissions::ADMINISTRATOR_DEFAULTS)->not->toContain(Permissions::ADVICE_ANSWER);
});

it('registers the permission to release a hold without granting it to any role', function () {
    afinaCorePermissionTables();
    (require afinaPath('database/migrations/2026_12_06_000013_add_afina_permissions.php'))->up();
    DB::table('permissions')->where('key', Permissions::RELEASE)->delete();
    $migration = require afinaPath('database/migrations/2027_01_17_000004_add_afina_agent_hold_release_and_notices.php');
    $migration->up();
    $migration->up();

    expect(DB::table('permissions')->where('key', Permissions::RELEASE)->count())->toBe(1)
        ->and(DB::table('role_permissions')->where('permission', Permissions::RELEASE)->count())->toBe(0)
        ->and(Permissions::ADMINISTRATOR_DEFAULTS)->not->toContain(Permissions::RELEASE);

    $migration->down();
    expect(DB::table('permissions')->where('key', Permissions::RELEASE)->exists())->toBeFalse();
});

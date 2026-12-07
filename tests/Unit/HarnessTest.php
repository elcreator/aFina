<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

it('runs against an isolated in-memory SQLite database', function () {
    afinaBoot();

    Capsule::schema()->create('afina_probe', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name');
    });
    Capsule::table('afina_probe')->insert(['name' => 'probe']);

    expect(Capsule::connection()->getDriverName())->toBe('sqlite')
        ->and(Capsule::connection()->getDatabaseName())->toBe(':memory:')
        ->and(Capsule::table('afina_probe')->value('name'))->toBe('probe');
});

it('starts every boot from an empty database', function () {
    afinaBoot();

    expect(Capsule::schema()->hasTable('afina_probe'))->toBeFalse();
});

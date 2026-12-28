<?php

use Carbon\Carbon;
use Elcreator\aFina\Support\SiteDay;

afterEach(function () {
    Carbon::setTestNow();
    unset(AfinaTestCore::$config['site_timezone']);
});

it('gives a time on the day at the website, never ahead once the day has begun there', function (string $zone, string $day, string $start) {
    AfinaTestCore::$config['site_timezone'] = $zone;
    $begins = new DateTimeImmutable($start);

    Carbon::setTestNow(Carbon::instance($begins)->subSecond());
    $early = [SiteDay::hasBegun($day), SiteDay::at($day) > Carbon::now(), SiteDay::today() < $day];
    expect($early)->toBe([false, true, true]);

    foreach ([0, 1, 9 * 60, 13 * 60, 22 * 60 + 59, 24 * 60 * 30] as $minutes) {
        Carbon::setTestNow(Carbon::instance($begins)->addMinutes($minutes));
        $at = SiteDay::at($day);

        expect(SiteDay::hasBegun($day))->toBeTrue()
            ->and($at <= Carbon::now())->toBeTrue()
            ->and($at->getTimezone()->getName())->toBe('UTC')
            ->and(SiteDay::of($at))->toBe($day);
    }

    // Once midnight UTC has passed, the day is the same one in UTC.
    expect(SiteDay::at($day)->format('Y-m-d'))->toBe($day);
})->with([
    'UTC' => ['UTC', '2026-12-05', '2026-12-05T00:00:00Z'],
    'Prague' => ['Europe/Prague', '2026-12-05', '2026-12-04T23:00:00Z'],
    'Prague, 23 hours' => ['Europe/Prague', '2026-03-29', '2026-03-28T23:00:00Z'],
    'Prague, 25 hours' => ['Europe/Prague', '2026-10-25', '2026-10-24T22:00:00Z'],
    'Los Angeles' => ['America/Los_Angeles', '2026-12-05', '2026-12-05T08:00:00Z'],
    'Los Angeles, 23 hours' => ['America/Los_Angeles', '2026-03-08', '2026-03-08T08:00:00Z'],
    'Auckland' => ['Pacific/Auckland', '2026-12-05', '2026-12-04T11:00:00Z'],
    'UTC+14' => ['Pacific/Kiritimati', '2026-12-05', '2026-12-04T10:00:00Z'],
    'Havana, no midnight' => ['America/Havana', '2026-03-08', '2026-03-08T05:00:00Z'],
]);

it('takes the zone of the setting on every call, and the one of the server without a usable setting', function () {
    AfinaTestCore::$config['site_timezone'] = 'Pacific/Auckland';
    $set = SiteDay::zone();
    AfinaTestCore::$config['site_timezone'] = 'Nowhere/Else';

    expect($set)->toBe('Pacific/Auckland')->and(SiteDay::zone())->toBe(date_default_timezone_get());
});

it('gives a time on the day in the zone asked for, whatever the website has', function (string $site, string $zone, string $now, string $at) {
    AfinaTestCore::$config['site_timezone'] = $site;
    Carbon::setTestNow($now);

    expect(SiteDay::at('2026-12-06', $zone)->format('Y-m-d H:i'))->toBe($at);
})->with([
    'west of the website' => ['Europe/Prague', 'America/Los_Angeles', '2026-12-09 10:00:00', '2026-12-06 08:00'],
    'east of the website' => ['America/Los_Angeles', 'Pacific/Auckland', '2026-12-09 10:00:00', '2026-12-06 00:00'],
    'east, before midnight UTC' => ['America/Los_Angeles', 'Pacific/Auckland', '2026-12-05 20:00:00', '2026-12-05 11:00'],
    'not begun there yet' => ['Europe/Prague', 'America/Los_Angeles', '2026-12-06 01:00:00', '2026-12-06 08:00'],
]);

it('refuses what is no calendar day', function (string $day) {
    expect(SiteDay::isDay($day))->toBeFalse()
        ->and(fn () => SiteDay::at($day))->toThrow(InvalidArgumentException::class)
        ->and(fn () => SiteDay::hasBegun($day))->toThrow(InvalidArgumentException::class);
})->with(['2026-02-30', '2026-2-3', "2026-12-05\n", '05.12.2026', '']);

it('tells whether a day has begun in the zone asked for', function () {
    AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    Carbon::setTestNow('2026-12-31 11:30:00');
    expect([SiteDay::hasBegun('2027-01-01'), SiteDay::hasBegun('2027-01-01', 'Pacific/Auckland')])->toBe([false, true]);

    Carbon::setTestNow('2026-12-31 23:30:00');
    expect([SiteDay::hasBegun('2027-01-01'), SiteDay::hasBegun('2027-01-01', 'America/Chicago')])->toBe([true, false]);
});

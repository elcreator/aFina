<?php

use Carbon\Carbon;
use Elcreator\aFina\Support\EventTime;
use Elcreator\aFina\Support\SiteDay;

afterEach(function () {
    Carbon::setTestNow();
    unset(AfinaTestCore::$config['site_timezone']);
});

function afinaEventUtc(?DateTimeImmutable $at): ?string
{
    return $at?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

it('takes the day of 1 January 00:30 in the zone kept with the row, whatever the website has now', function (string $zone, string $utc) {
    AfinaTestCore::$config['site_timezone'] = 'Pacific/Honolulu';
    $row = (object) ['occurred_at' => $utc, 'day_zone' => $zone];

    expect(EventTime::dayOf($row, 'occurred_at'))->toBe('2027-01-01')
        ->and(SiteDay::of(new DateTimeImmutable($utc, new DateTimeZone('UTC')), $zone))->toBe('2027-01-01')
        ->and(EventTime::dayOf((object) ['occurred_at' => null, 'day_zone' => $zone], 'occurred_at'))->toBeNull();
})->with([
    ['Europe/Bratislava', '2026-12-31 23:30:00.000'],
    ['America/New_York', '2027-01-01 05:30:00.000'],
    ['Pacific/Auckland', '2026-12-31 11:30:00.000'],
]);

it('records the zone of the website or of the source, and never an offset', function () {
    AfinaTestCore::$config['site_timezone'] = 'America/Los_Angeles';

    expect(EventTime::zone())->toBe(['day_zone' => 'America/Los_Angeles', 'day_zone_from' => 'recorded'])
        ->and(EventTime::zone('America/Chicago'))->toBe(['day_zone' => 'America/Chicago', 'day_zone_from' => 'recorded'])
        ->and(EventTime::zone('UTC', EventTime::ASSUMED))->toBe(['day_zone' => 'UTC', 'day_zone_from' => 'assumed'])
        ->and(fn () => EventTime::zone('+02:00'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EventTime::zone(''))->toThrow(InvalidArgumentException::class)
        ->and(EventTime::zoneOf((object) ['day_zone' => 'Europe/Bratislava']))->toBe('Europe/Bratislava')
        ->and(EventTime::zoneOf((object) ['day_zone' => null]))->toBe('America/Los_Angeles')
        ->and(EventTime::zoneOf((object) ['day_zone' => 'Nowhere/Else']))->toBe('America/Los_Angeles')
        ->and(EventTime::zoneOf((object) []))->toBe('America/Los_Angeles');
});

it('rounds a fraction to the side asked for', function () {
    $at = new DateTimeImmutable('2027-01-01T00:30:00.001+01:00');
    $whole = new DateTimeImmutable('2027-01-01T00:30:00+01:00');

    expect(EventTime::seconds($at, EventTime::EARLIER))->toBe($whole->getTimestamp())
        ->and(EventTime::seconds($at, EventTime::LATER))->toBe($whole->getTimestamp() + 1)
        ->and(EventTime::seconds($whole, EventTime::LATER))->toBe($whole->getTimestamp())
        ->and(fn () => EventTime::seconds($at, 'nearest'))->toThrow(InvalidArgumentException::class);
});

it('knows both moments of the repeated hour, and one of any other', function (string $zone, string $local, array $moments) {
    expect(array_map(afinaEventUtc(...), EventTime::moments($local, $zone)))->toBe($moments);
})->with([
    ['Europe/Bratislava', '2026-10-25 02:30:00', ['2026-10-25 00:30:00', '2026-10-25 01:30:00']],
    ['Europe/Bratislava', '2026-10-25 01:59:59', ['2026-10-24 23:59:59']],
    ['Europe/Bratislava', '2026-10-25 03:00:00', ['2026-10-25 02:00:00']],
    ['America/New_York', '2026-11-01 01:30:00', ['2026-11-01 05:30:00', '2026-11-01 06:30:00']],
    ['Pacific/Auckland', '2027-04-04 02:30:00', ['2027-04-03 13:30:00', '2027-04-03 14:30:00']],
    'skipped in spring' => ['Europe/Bratislava', '2027-03-28 02:30:00', ['2027-03-28 01:30:00']],
    ['UTC', '2027-01-01 00:30:00', ['2027-01-01 00:30:00']],
]);

it('reads the seconds, and the older column in the zone of the row where there are none', function () {
    AfinaTestCore::$config['site_timezone'] = 'Asia/Tokyo';
    $until = new DateTimeImmutable('2026-10-25T01:30:00Z');
    $row = (object) ['lease_until' => '2026-10-25 02:30:00', 'lease_until_ts' => $until->getTimestamp(), 'day_zone' => 'Europe/Bratislava'];
    $old = (object) ['lease_until' => '2026-10-25 02:30:00', 'lease_until_ts' => null, 'day_zone' => 'Europe/Bratislava'];
    $bare = (object) ['lease_until' => '2027-01-01 00:30:00'];
    $read = static fn (object $row, string $side, ?string $zone = null) => afinaEventUtc(EventTime::read($row, 'lease_until', $side, $zone));

    expect([$read($row, EventTime::EARLIER), $read($row, EventTime::LATER)])->toBe(['2026-10-25 01:30:00', '2026-10-25 01:30:00'])
        ->and(EventTime::stale($row, 'lease_until'))->toBeFalse()
        ->and([$read($old, EventTime::EARLIER), $read($old, EventTime::LATER)])->toBe(['2026-10-25 00:30:00', '2026-10-25 01:30:00'])
        ->and($read($bare, EventTime::LATER))->toBe('2026-12-31 15:30:00')
        ->and($read($bare, EventTime::LATER, 'UTC'))->toBe('2027-01-01 00:30:00')
        ->and($read((object) ['lease_until' => null, 'lease_until_ts' => null], EventTime::LATER))->toBeNull();
});

it('reads the older column of an event with the zone of its source in the zone it was written in', function () {
    AfinaTestCore::$config['site_timezone'] = 'America/Los_Angeles';
    $at = new DateTimeImmutable('2027-01-01T06:30:00Z');
    $row = (object) (['paid_at' => '2026-12-31 22:30:00', 'paid_at_ts' => $at->getTimestamp()] + EventTime::zone('America/Chicago'));

    expect(EventTime::stale($row, 'paid_at'))->toBeTrue()
        ->and(EventTime::stale($row, 'paid_at', SiteDay::zone()))->toBeFalse()
        ->and(afinaEventUtc(EventTime::read($row, 'paid_at', EventTime::EARLIER, SiteDay::zone())))->toBe('2027-01-01 06:30:00');
});

it('shows seconds an older worker left behind, and takes the side asked for', function () {
    AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $ts = (new DateTimeImmutable('2027-01-01T09:00:00Z'))->getTimestamp();
    $row = static fn (?string $local) => (object) ['lease_until' => $local, 'lease_until_ts' => $ts];
    $read = static fn (?string $local, string $side) => afinaEventUtc(EventTime::read($row($local), 'lease_until', $side));

    expect(EventTime::stale($row('2027-01-01 10:05:00'), 'lease_until'))->toBeTrue()
        ->and($read('2027-01-01 10:05:00', EventTime::LATER))->toBe('2027-01-01 09:05:00')
        ->and($read('2027-01-01 10:05:00', EventTime::EARLIER))->toBe('2027-01-01 09:00:00')
        ->and($read('2027-01-01 09:55:00', EventTime::LATER))->toBe('2027-01-01 09:00:00')
        // Rounded by the database or by seconds(), not changed.
        ->and(EventTime::stale($row('2027-01-01 09:59:59.400'), 'lease_until'))->toBeFalse()
        ->and(EventTime::stale($row('2027-01-01 10:00:00.900'), 'lease_until'))->toBeFalse()
        ->and(EventTime::stale($row(null), 'lease_until'))->toBeTrue()
        ->and($read(null, EventTime::LATER))->toBe('2027-01-01 09:00:00');
});

it('reads a fixed moment by its seconds, whatever zone the website has now', function (string $zone) {
    AfinaTestCore::$config['site_timezone'] = $zone;
    $row = static fn (?string $utc, ?string $local) => (object) [
        'parked_at' => $local, 'parked_ts' => $utc === null ? null : (new DateTimeImmutable($utc))->getTimestamp(),
    ];
    $read = static fn (object $row) => afinaEventUtc(EventTime::fixed($row, 'parked_at', EventTime::LATER));

    // 1 January 00:30 in Bratislava.
    expect($read($row('2026-12-31T23:30:00Z', '2027-01-01 00:30:00')))->toBe('2026-12-31 23:30:00')
        ->and($read($row('2026-12-31T23:30:00Z', null)))->toBe('2026-12-31 23:30:00')
        ->and($read($row(null, '2027-01-01 00:30:00')))
        ->toBe(afinaEventUtc(new DateTimeImmutable('2027-01-01 00:30:00', new DateTimeZone($zone))))
        ->and(EventTime::fixed($row(null, null), 'parked_at', EventTime::LATER))->toBeNull();
})->with(['Europe/Bratislava', 'Asia/Tokyo', 'America/New_York']);

it('takes both moments when the columns differ by a second, which may be rounding or an older worker', function () {
    AfinaTestCore::$config['site_timezone'] = 'Europe/Bratislava';
    $at = static fn (string $utc, string $local) => (object) ['lease_until' => $local, 'lease_until_ts' => (new DateTimeImmutable($utc))->getTimestamp()];
    $read = static fn (object $row) => [afinaEventUtc(EventTime::read($row, 'lease_until', EventTime::EARLIER)), afinaEventUtc(EventTime::read($row, 'lease_until', EventTime::LATER))];

    expect($read($at('2027-01-01T09:00:00Z', '2027-01-01 10:00:01')))->toBe(['2027-01-01 09:00:00', '2027-01-01 09:00:01'])
        ->and($read($at('2027-01-01T09:00:00Z', '2027-01-01 09:59:59')))->toBe(['2027-01-01 08:59:59', '2027-01-01 09:00:00'])
        // In the repeated hour only the moment next to the seconds counts, not its twin an hour away.
        ->and($read($at('2026-10-25T00:30:00Z', '2026-10-25 02:30:01')))->toBe(['2026-10-25 00:30:00', '2026-10-25 00:30:01'])
        ->and($read($at('2026-10-25T01:30:00Z', '2026-10-25 02:30:01')))->toBe(['2026-10-25 01:30:00', '2026-10-25 01:30:01']);
});

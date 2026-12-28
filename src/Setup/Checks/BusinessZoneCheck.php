<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Setup\SetupChecks;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;
use Elcreator\aFina\Support\BusinessZone;
use Elcreator\aFina\Support\EventTime;

/**
 * Whether the time zone of the books is set, and which connections date the books in another one. Only packages that name
 * their zone (PackageSetup::$booksZone) are compared: the zone of a bank may differ from that of the business.
 */
final class BusinessZoneCheck extends KernelCheck
{
    public function key(): string
    {
        return 'business_zone';
    }

    public function scopes(): array
    {
        return [SetupScope::site(), ...array_map(SetupScope::connection(...), array_values(array_filter($this->app->make(ConnectionRepository::class)->list(),
            fn (Connection $c) => $c->status() !== 'disabled' && $this->named($c) !== null)))];
    }

    public function run(SetupScope $scope): SetupResult
    {
        $business = BusinessZone::current();
        $target = SetupTarget::tab('settings');

        if ($scope->connectionId === '') {
            return $business->isSet
                ? SetupResult::of([], 'aFina::setup.ok_business_zone', params: ['zone' => $business->zone])
                : SetupResult::of([$this->finding(SetupStatus::ATTENTION, 'business_zone_missing', true, ['zone' => $business->zone], $target)]);
        }

        $zone = (string) $this->named($this->app->make(ConnectionRepository::class)->get($scope->connectionId));
        $params = ['zone' => $zone, 'business' => $business->zone];

        return match (true) {
            !EventTime::isZone($zone) => SetupResult::of([$this->unknown('books_zone_invalid', $params)]),
            !$business->isSet => SetupResult::inapplicable('aFina::setup.none_business_zone'),
            $business->sameDaysAs($zone) => SetupResult::of([], 'aFina::setup.ok_books_zone', params: $params),
            default => SetupResult::of([$this->finding(SetupStatus::ATTENTION, 'books_zone_differs', true, $params, $target)]),
        };
    }

    /** Null when the package names none. One whose description fails is reported by the checks that need it. */
    private function named(Connection $connection): ?string
    {
        try {
            return $this->app->make(SetupChecks::class)->described($connection)?->booksZone;
        } catch (\Throwable) {
            return null;
        }
    }
}

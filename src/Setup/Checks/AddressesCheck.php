<?php

namespace Elcreator\aFina\Setup\Checks;

use Elcreator\aFina\Addresses\AddressReviews;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Setup\SetupResult;
use Elcreator\aFina\Setup\SetupRole;
use Elcreator\aFina\Setup\SetupScope;
use Elcreator\aFina\Setup\SetupStatus;
use Elcreator\aFina\Setup\SetupTarget;

/** Whether the checkout asks for the address a document needs ({@see AddressRule}). */
final class AddressesCheck extends KernelCheck
{
    public function key(): string
    {
        return 'addresses';
    }

    public function scopes(): array
    {
        return [SetupScope::site()];
    }

    public function run(SetupScope $scope): SetupResult
    {
        if (!$this->app->bound(OrderProviderInterface::class)) {
            return SetupResult::inapplicable('aFina::setup.none_orders');
        }

        $rule = $this->app->make(AddressRule::class);

        return SetupResult::of(match (true) {
            $rule->row() === null => [$this->unknown('address_unknown', [], null, SetupRole::DEVELOPER)],
            !$rule->enforced() => [$this->finding(SetupStatus::ATTENTION, 'address_off', true, [], SetupTarget::tab('reviews', ['source' => AddressReviews::KEY]))],
            default => [],
        }, 'aFina::setup.ok_addresses');
    }
}

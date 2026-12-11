<?php

use Elcreator\aFina\SCommerce\Payments\CheckoutPayments;

it('has no refusal code for a live order without a connection, which availability() rules out', function () {
    expect(defined(CheckoutPayments::class . '::NO_CONNECTION'))->toBeFalse();
});

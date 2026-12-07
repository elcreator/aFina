<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Finance\Data\PaymentRequest;
use Elcreator\aFina\Finance\Data\PaymentResult;
use Elcreator\aFina\Finance\Data\ProviderHealth;
use Elcreator\aFina\Finance\Data\ProviderManifest;

/**
 * A payment service provider. Finance calls create() only through the
 * OperationRunner; providers return DTOs and never persist or publish.
 */
interface PaymentProviderInterface
{
    public function manifest(): ProviderManifest;

    /** Read-only: validates account and environment; never charges or refunds. */
    public function health(ConnectionInterface $connection): ProviderHealth;

    public function create(PaymentRequest $request): PaymentResult;
}

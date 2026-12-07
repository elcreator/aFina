<?php

namespace Elcreator\aFina\Commerce;

interface ProductProviderInterface
{
    /** @throws IdentityConflictException when the SKU is not unique in the source */
    public function resolveSku(SkuQuery $query): ProductMatch;
}

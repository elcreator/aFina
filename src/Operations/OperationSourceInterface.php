<?php

namespace Elcreator\aFina\Operations;

/** The operations an instance announces to a hosted service (agent hello). */
interface OperationSourceInterface
{
    /** @return list<OperationDescriptor> */
    public function operations(): array;
}

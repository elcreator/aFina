<?php

namespace Elcreator\aFina\Connections;

interface ConnectionInterface
{
    public function id(): string;

    public function provider(): string;

    public function type(): string;

    public function environment(): string;

    public function accountKey(): string;

    public function status(): string;

    /** @return list<string> */
    public function capabilities(): array;
}

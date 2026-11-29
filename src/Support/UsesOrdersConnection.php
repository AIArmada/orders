<?php

declare(strict_types=1);

namespace AIArmada\Orders\Support;

use BackedEnum;
use UnitEnum;

trait UsesOrdersConnection
{
    public function getConnectionName(): ?string
    {
        $connection = $this->connection;

        if ($connection instanceof BackedEnum) {
            return (string) $connection->value;
        }

        if ($connection instanceof UnitEnum) {
            return $connection->name;
        }

        if ($connection !== null) {
            return $connection;
        }

        $configured = config('orders.database.connection');

        return is_string($configured) && $configured !== ''
            ? $configured
            : parent::getConnectionName();
    }
}

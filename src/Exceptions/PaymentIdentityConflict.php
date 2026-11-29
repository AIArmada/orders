<?php

declare(strict_types=1);

namespace AIArmada\Orders\Exceptions;

use InvalidArgumentException;

final class PaymentIdentityConflict extends InvalidArgumentException {}

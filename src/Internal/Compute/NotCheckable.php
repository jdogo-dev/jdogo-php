<?php

declare(strict_types=1);

namespace JDogo\Internal\Compute;

/**
 * A query the independent check cannot recompute exactly.
 *
 * @internal
 */
final class NotCheckable extends \RuntimeException
{
}

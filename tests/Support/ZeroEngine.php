<?php

declare(strict_types=1);

namespace Dev1\Pey\Tests\Support;

use Random\Engine;

/**
 * A random engine that always returns zeros, so a Randomizer always draws the
 * lowest value. It stands for a broken random source.
 */
final class ZeroEngine implements Engine
{
    public function generate(): string
    {
        return "\0\0\0\0\0\0\0\0";
    }
}

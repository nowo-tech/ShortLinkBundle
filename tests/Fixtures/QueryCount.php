<?php

declare(strict_types=1);

namespace Nowo\ShortLinkBundle\Tests\Fixtures;

/**
 * The number that every {@see QueryCounter} of a kernel adds to (a shared service).
 */
final class QueryCount
{
    public int $statements = 0;
}

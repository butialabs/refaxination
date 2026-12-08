<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class SkipFile extends \RuntimeException
{
    public function __construct(string $reason, public readonly bool $log = false)
    {
        parent::__construct($reason);
    }
}

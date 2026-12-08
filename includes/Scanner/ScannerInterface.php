<?php

declare(strict_types=1);

namespace Refaxination\Scanner;

use Refaxination\Enum\SourceType;

interface ScannerInterface
{
    public function getSourceType(): SourceType;

    public function scan(array $fileBatch): int;

    public function isAvailable(): bool;
}

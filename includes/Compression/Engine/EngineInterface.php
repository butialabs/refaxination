<?php

declare(strict_types=1);

namespace Refaxination\Compression\Engine;

use Refaxination\Compression\CompressionProfile;
use Refaxination\Compression\ImageInfo;

interface EngineInterface
{
    public function name(): string;

    public function isAvailable(): bool;

    public function version(): string;

    public function formats(): array;

    public function supports(ImageInfo $info): bool;

    public function compress(ImageInfo $info, string $dest, CompressionProfile $profile): void;

    public function pixelsIdentical(string $original, string $compressed, ImageInfo $info): bool;
}

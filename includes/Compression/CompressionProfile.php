<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class CompressionProfile
{
    public function __construct(
        public readonly int $quality,
        public readonly bool $lossless,
        public readonly ?string $subsampling,
    ) {}

    public static function for(ImageInfo $info, int $maxQuality): self
    {
        $estimated = $info->mime === ImageInfo::JPEG ? $info->detail('quality') : null;
        $quality   = $estimated !== null ? min((int) $estimated, $maxQuality) : $maxQuality;

        return new self(
            quality:     max(1, min(100, $quality)),
            lossless:    $info->requiresLossless(),
            subsampling: $info->mime === ImageInfo::JPEG ? $info->detail('subsampling') : null,
        );
    }
}

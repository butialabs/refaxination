<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class CompressionProfile
{
    public function __construct(
        public readonly int $quality,
        public readonly bool $lossless,
        public readonly ?string $subsampling,
        public readonly ?int $width = null,
        public readonly ?int $height = null,
    ) {}

    public static function for(ImageInfo $info, int $maxQuality, ?int $maxWidth = null, ?int $maxHeight = null): self
    {
        $estimated = $info->mime === ImageInfo::JPEG ? $info->detail('quality') : null;
        $quality   = $estimated !== null ? min((int) $estimated, $maxQuality) : $maxQuality;

        [$width, $height] = self::targetSize($info, $maxWidth, $maxHeight);

        return new self(
            quality:     max(1, min(100, $quality)),
            lossless:    $info->requiresLossless(),
            subsampling: $info->mime === ImageInfo::JPEG ? $info->detail('subsampling') : null,
            width:       $width,
            height:      $height,
        );
    }

    public function resizes(): bool
    {
        return $this->width !== null && $this->height !== null;
    }

    /**
     * Fits the image inside the limits, keeping the aspect ratio. Never upscales.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private static function targetSize(ImageInfo $info, ?int $maxWidth, ?int $maxHeight): array
    {
        // Animated GIFs are only compressed: resizing every frame could change the timing and disposal.
        if ($info->isAnimated() || $info->width < 1 || $info->height < 1) {
            return [null, null];
        }

        $scale = 1.0;
        if ($maxWidth !== null && $maxWidth > 0) {
            $scale = min($scale, $maxWidth / $info->width);
        }
        if ($maxHeight !== null && $maxHeight > 0) {
            $scale = min($scale, $maxHeight / $info->height);
        }

        if ($scale >= 1.0) {
            return [null, null];
        }

        $width  = max(1, (int) round($info->width * $scale));
        $height = max(1, (int) round($info->height * $scale));

        if ($maxWidth !== null && $maxWidth > 0) {
            $width = min($width, $maxWidth);
        }
        if ($maxHeight !== null && $maxHeight > 0) {
            $height = min($height, $maxHeight);
        }

        if ($width === $info->width && $height === $info->height) {
            return [null, null];
        }

        return [$width, $height];
    }
}

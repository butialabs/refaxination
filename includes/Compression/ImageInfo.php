<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class ImageInfo
{
    public const JPEG = 'image/jpeg';
    public const PNG  = 'image/png';
    public const GIF  = 'image/gif';
    public const WEBP = 'image/webp';

    public const SUPPORTED = [self::JPEG, self::PNG, self::GIF, self::WEBP];

    public function __construct(
        public readonly string $path,
        public readonly string $mime,
        public readonly int $width,
        public readonly int $height,
        public readonly int $frames,
        public readonly bool $hasAlpha,
        public readonly array $details = [],
    ) {}

    public function detail(string $key, mixed $default = null): mixed
    {
        return $this->details[$key] ?? $default;
    }

    public function isAnimated(): bool
    {
        return $this->frames > 1;
    }

    public function requiresLossless(): bool
    {
        return match ($this->mime) {
            self::PNG, self::GIF => true,
            self::WEBP           => (bool) $this->detail('lossless', false),
            default              => false,
        };
    }

    public function unsupportedReason(): ?string
    {
        return match ($this->mime) {
            self::JPEG => match (true) {
                (int) $this->detail('components', 3) === 4 => 'CMYK JPEG',
                (bool) $this->detail('rgb_encoded', false) => 'RGB-encoded JPEG',
                (bool) $this->detail('arithmetic', false)  => 'arithmetic-coded JPEG',
                (int) $this->detail('precision', 8) !== 8  => '12-bit JPEG',
                default                                    => null,
            },
            self::PNG  => $this->detail('apng', false) ? 'animated PNG (APNG)' : null,
            self::WEBP => ($this->isAnimated() || $this->detail('animated', false)) ? 'animated WebP' : null,
            default    => null,
        };
    }
}

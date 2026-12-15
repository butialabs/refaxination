<?php

declare(strict_types=1);

namespace Refaxination\Compression\Engine;

use Refaxination\Compression\CompressionProfile;
use Refaxination\Compression\ImageInfo;

// Only when the site already loads php-vips (FFI). Never used for GIF: cgifsave re-quantises the palette.
final class VipsEngine implements EngineInterface
{
    private const KEEP_ALL = 31;

    private const PNG_FILTER_ALL = 0xF8;

    private ?bool $available = null;

    public function name(): string
    {
        return 'vips';
    }

    public function isAvailable(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }

        if (! extension_loaded('ffi') || ! class_exists('Jcupitt\\Vips\\Image')) {
            return $this->available = false;
        }

        try {
            $this->available = $this->version() !== '';
        } catch (\Throwable) {
            $this->available = false;
        }

        return $this->available;
    }

    public function version(): string
    {
        if (! class_exists('Jcupitt\\Vips\\Config')) {
            return '';
        }

        return (string) \Jcupitt\Vips\Config::version();
    }

    public function formats(): array
    {
        return $this->isAvailable() ? [ImageInfo::JPEG, ImageInfo::PNG, ImageInfo::WEBP] : [];
    }

    public function supports(ImageInfo $info): bool
    {
        if (! in_array($info->mime, $this->formats(), true)) {
            return false;
        }

        return match ($info->mime) {
            ImageInfo::JPEG => in_array($info->detail('subsampling'), ['444', '422', '420', 'gray'], true),
            // pngsave re-quantises palettes and turns tRNS into an alpha band.
            ImageInfo::PNG  => (int) $info->detail('color_type') !== 3 && ! $info->detail('has_trns', false),
            ImageInfo::WEBP => ! $info->isAnimated(),
            default         => false,
        };
    }

    public function compress(ImageInfo $info, string $dest, CompressionProfile $profile): void
    {
        if ($profile->resizes()) {
            $image = \Jcupitt\Vips\Image::newFromFile($info->path)->resize(
                $profile->width / $info->width,
                ['vscale' => $profile->height / $info->height, 'kernel' => 'lanczos3']
            );
        } else {
            $image = \Jcupitt\Vips\Image::newFromFile($info->path, ['access' => 'sequential']);
        }
        $keep  = $this->atLeast('8.15') ? ['keep' => self::KEEP_ALL] : ['strip' => false];

        switch ($info->mime) {
            case ImageInfo::JPEG:
                $base = ['Q' => $profile->quality, 'optimize_coding' => true, 'interlace' => true];
                $sub  = match ($profile->subsampling) {
                    '420'   => ['subsample_mode' => 'on'],
                    'gray'  => [],
                    // libvips cannot write 4:2:2, so it goes up to 4:4:4.
                    default => ['subsample_mode' => 'off'],
                };
                $this->save($image, 'jpegsave', $dest, $base + $sub + $keep, $base + $sub);
                break;

            case ImageInfo::PNG:
                $base = [
                    'compression' => 9,
                    'interlace'   => (int) $info->detail('interlace') === 1,
                    'bitdepth'    => (int) $info->detail('bit_depth', 8),
                ];
                $this->save($image, 'pngsave', $dest, $base + ['filter' => self::PNG_FILTER_ALL] + $keep, $base);
                break;

            case ImageInfo::WEBP:
                $base = $profile->lossless
                    ? ['lossless' => true, 'exact' => true]
                    : ['Q' => $profile->quality, 'smart_subsample' => true, 'alpha_q' => 100];
                $this->save($image, 'webpsave', $dest, $base + ['effort' => 6] + $keep, $base);
                break;

            default:
                throw new \RuntimeException('Unsupported format.');
        }
    }

    public function pixelsIdentical(string $original, string $compressed, ImageInfo $info): bool
    {
        $a = \Jcupitt\Vips\Image::newFromFile($original);
        $b = \Jcupitt\Vips\Image::newFromFile($compressed);

        if ($a->width !== $b->width || $a->height !== $b->height
            || $a->bands !== $b->bands || $a->format !== $b->format) {
            return false;
        }

        return (float) $a->subtract($b)->abs()->max() === 0.0;
    }

    private function save(object $image, string $saver, string $dest, array $options, array $fallback): void
    {
        try {
            $image->{$saver}($dest, $options);
        } catch (\Throwable) {
            $image->{$saver}($dest, $fallback);
        }
    }

    private function atLeast(string $version): bool
    {
        try {
            return version_compare($this->version(), $version, '>=');
        } catch (\Throwable) {
            return false;
        }
    }
}

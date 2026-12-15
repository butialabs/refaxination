<?php

declare(strict_types=1);

namespace Refaxination\Compression\Engine;

use Refaxination\Compression\CompressionProfile;
use Refaxination\Compression\ImageInfo;

final class ImagickEngine implements EngineInterface
{
    private const FORMAT_NAMES = [
        ImageInfo::JPEG => 'JPEG',
        ImageInfo::PNG  => 'PNG',
        ImageInfo::GIF  => 'GIF',
        ImageInfo::WEBP => 'WEBP',
    ];

    private ?array $formats = null;

    public function name(): string
    {
        return 'imagick';
    }

    public function isAvailable(): bool
    {
        return extension_loaded('imagick') && class_exists(\Imagick::class);
    }

    public function version(): string
    {
        if (! $this->isAvailable()) {
            return '';
        }

        $version = \Imagick::getVersion();

        return (string) ($version['versionString'] ?? '');
    }

    public function formats(): array
    {
        if ($this->formats !== null) {
            return $this->formats;
        }

        if (! $this->isAvailable()) {
            return $this->formats = [];
        }

        $available     = array_map('strtoupper', \Imagick::queryFormats());
        $this->formats = [];

        foreach (self::FORMAT_NAMES as $mime => $name) {
            if (in_array($name, $available, true)) {
                $this->formats[] = $mime;
            }
        }

        return $this->formats;
    }

    public function supports(ImageInfo $info): bool
    {
        if (! in_array($info->mime, $this->formats(), true)) {
            return false;
        }

        return match ($info->mime) {
            ImageInfo::JPEG => in_array($info->detail('subsampling'), ['444', '422', '420', 'gray'], true),
            ImageInfo::PNG  => true,
            ImageInfo::GIF  => true,
            ImageInfo::WEBP => ! $info->isAnimated(),
            default         => false,
        };
    }

    public function compress(ImageInfo $info, string $dest, CompressionProfile $profile): void
    {
        $image = new \Imagick();
        $image->readImage($info->path);

        if ($profile->resizes()) {
            $image->resizeImage((int) $profile->width, (int) $profile->height, \Imagick::FILTER_LANCZOS, 1);
        }

        switch ($info->mime) {
            case ImageInfo::JPEG:
                $image->setImageCompression(\Imagick::COMPRESSION_JPEG);
                $image->setImageCompressionQuality($profile->quality);
                $image->setOption('jpeg:optimize-coding', 'true');
                $image->setInterlaceScheme(\Imagick::INTERLACE_PLANE);
                $factors = match ($profile->subsampling) {
                    '444'   => ['1x1', '1x1', '1x1'],
                    '422'   => ['2x1', '1x1', '1x1'],
                    '420'   => ['2x2', '1x1', '1x1'],
                    default => null,
                };
                if ($factors !== null) {
                    $image->setSamplingFactors($factors);
                }
                $image->writeImage('jpeg:' . $dest);
                break;

            case ImageInfo::PNG:
                $image->setOption('png:compression-level', '9');
                $image->setOption('png:compression-filter', '5');
                $image->setOption('png:compression-strategy', '1');
                $image->setOption('png:bit-depth', (string) $info->detail('bit_depth', 8));
                $image->setOption('png:color-type', (string) $info->detail('color_type', 6));
                $image->setOption('png:exclude-chunk', 'date,time');
                $image->writeImage('png:' . $dest);
                break;

            case ImageInfo::GIF:
                // No quantizeImage(): the palette must not change.
                $coalesced = $image->coalesceImages();
                $optimized = $coalesced->optimizeImageLayers();
                $optimized->optimizeImageTransparency();
                $optimized->writeImages('gif:' . $dest, true);
                $coalesced->clear();
                $optimized->clear();
                break;

            case ImageInfo::WEBP:
                $image->setOption('webp:method', '6');
                if ($profile->lossless) {
                    $image->setOption('webp:lossless', 'true');
                    $image->setOption('webp:exact', 'true');
                } else {
                    $image->setOption('webp:lossless', 'false');
                    $image->setOption('webp:alpha-quality', '100');
                    $image->setImageCompressionQuality($profile->quality);
                }
                $image->writeImage('webp:' . $dest);
                break;

            default:
                throw new \RuntimeException('Unsupported format.');
        }

        $image->clear();
    }

    public function pixelsIdentical(string $original, string $compressed, ImageInfo $info): bool
    {
        $a = new \Imagick($original);
        $b = new \Imagick($compressed);

        if ($info->mime === ImageInfo::GIF) {
            $a = $a->coalesceImages();
            $b = $b->coalesceImages();
        }

        if ($a->getNumberImages() !== $b->getNumberImages()) {
            return false;
        }

        $count = $a->getNumberImages();

        for ($i = 0; $i < $count; $i++) {
            $a->setIteratorIndex($i);
            $b->setIteratorIndex($i);

            if ($a->getImageWidth() !== $b->getImageWidth() || $a->getImageHeight() !== $b->getImageHeight()) {
                return false;
            }

            if ($info->mime === ImageInfo::GIF && $a->getImageDelay() !== $b->getImageDelay()) {
                return false;
            }

            $result = $a->compareImages($b, \Imagick::METRIC_ABSOLUTEERRORMETRIC);
            $result[0]->clear();

            if ((float) $result[1] !== 0.0) {
                return false;
            }
        }

        return true;
    }
}

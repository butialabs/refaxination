<?php

declare(strict_types=1);

namespace Refaxination\Compression\Engine;

use Refaxination\Compression\CompressionProfile;
use Refaxination\Compression\ImageInfo;

// GD drops metadata and keeps alpha in 7 bits, so it refuses anything it cannot round-trip.
final class GdEngine implements EngineInterface
{
    public function name(): string
    {
        return 'gd';
    }

    public function isAvailable(): bool
    {
        return extension_loaded('gd') && function_exists('imagetypes');
    }

    public function version(): string
    {
        return $this->isAvailable() ? (string) (gd_info()['GD Version'] ?? '') : '';
    }

    public function formats(): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $types   = imagetypes();
        $formats = [];

        if ($types & IMG_JPG) {
            $formats[] = ImageInfo::JPEG;
        }
        if ($types & IMG_PNG) {
            $formats[] = ImageInfo::PNG;
        }
        if ($types & IMG_GIF) {
            $formats[] = ImageInfo::GIF;
        }
        if (defined('IMG_WEBP') && ($types & IMG_WEBP)) {
            $formats[] = ImageInfo::WEBP;
        }

        return $formats;
    }

    public function supports(ImageInfo $info): bool
    {
        if (! in_array($info->mime, $this->formats(), true)) {
            return false;
        }

        return match ($info->mime) {
            // GD always writes 4:2:0, so finer chroma would be lost.
            ImageInfo::JPEG => in_array($info->detail('subsampling'), ['420', 'gray'], true),
            ImageInfo::PNG  => (int) $info->detail('bit_depth') <= 8
                && in_array((int) $info->detail('color_type'), [0, 2, 3], true)
                && ! $info->detail('has_trns', false),
            ImageInfo::GIF  => ! $info->isAnimated(),
            ImageInfo::WEBP => ! $info->hasAlpha
                && ! $info->isAnimated()
                && (! $info->requiresLossless() || defined('IMG_WEBP_LOSSLESS')),
            default         => false,
        };
    }

    public function compress(ImageInfo $info, string $dest, CompressionProfile $profile): void
    {
        $image = $this->load($info->path, $info->mime);

        if ($profile->resizes()) {
            $image = $this->resize($image, (int) $profile->width, (int) $profile->height);
        }

        if ($info->mime === ImageInfo::JPEG) {
            // Progressive mode also makes libjpeg optimise the Huffman tables.
            imageinterlace($image, true);
        }

        $ok = match ($info->mime) {
            ImageInfo::JPEG => imagejpeg($image, $dest, $profile->quality),
            ImageInfo::PNG  => imagepng($image, $dest, 9, PNG_ALL_FILTERS),
            ImageInfo::GIF  => imagegif($image, $dest),
            ImageInfo::WEBP => imagewebp($image, $dest, $profile->lossless ? IMG_WEBP_LOSSLESS : $profile->quality),
            default         => false,
        };

        unset($image);

        if (! $ok) {
            throw new \RuntimeException('GD failed to encode the image.');
        }
    }

    public function pixelsIdentical(string $original, string $compressed, ImageInfo $info): bool
    {
        $a = $this->load($original, $info->mime);
        $b = $this->load($compressed, $info->mime);

        $width  = imagesx($a);
        $height = imagesy($a);

        if ($width !== imagesx($b) || $height !== imagesy($b)) {
            return false;
        }

        // The encoder may reorder the palette, so compare colours, not indexes.
        imagepalettetotruecolor($a);
        imagepalettetotruecolor($b);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function resize(\GdImage $source, int $width, int $height): \GdImage
    {
        $palette     = ! imageistruecolor($source);
        $transparent = imagecolortransparent($source);

        $resized = imagecreatetruecolor($width, $height);
        if (! $resized instanceof \GdImage) {
            throw new \RuntimeException('GD could not allocate the resized image.');
        }

        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 0, 0, 0, 127));

        if (! imagecopyresampled($resized, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source))) {
            throw new \RuntimeException('GD failed to resize the image.');
        }

        if ($palette) {
            // Back to a palette so PNG type 3 and GIF stay palette images.
            imagetruecolortopalette($resized, false, max(2, min(256, imagecolorstotal($source))));
            if ($transparent >= 0) {
                $index = imagecolorclosestalpha($resized, 0, 0, 0, 127);
                imagecolortransparent($resized, $index);
            }
        }

        return $resized;
    }

    private function load(string $path, string $mime): \GdImage
    {
        $image = match ($mime) {
            ImageInfo::JPEG => @imagecreatefromjpeg($path),
            ImageInfo::PNG  => @imagecreatefrompng($path),
            ImageInfo::GIF  => @imagecreatefromgif($path),
            ImageInfo::WEBP => @imagecreatefromwebp($path),
            default         => false,
        };

        if (! $image instanceof \GdImage) {
            throw new \RuntimeException('GD could not decode ' . basename($path)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        }

        return $image;
    }
}

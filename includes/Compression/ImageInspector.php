<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class ImageInspector
{
    public static function sniff(string $path): ?string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read.
        $head = @file_get_contents($path, false, null, 0, 16);

        return $head === false ? null : self::sniffBytes($head);
    }

    public static function sniffBytes(string $head): ?string
    {
        if (strlen($head) < 12) {
            return null;
        }

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF")                          => ImageInfo::JPEG,
            str_starts_with($head, "\x89PNG\r\n\x1A\n")                     => ImageInfo::PNG,
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => ImageInfo::GIF,
            substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP' => ImageInfo::WEBP,
            default                                                          => null,
        };
    }

    public static function inspect(string $path): ?ImageInfo
    {
        $mime = self::sniff($path);
        if ($mime === null) {
            return null;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read.
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        try {
            return match ($mime) {
                ImageInfo::JPEG => self::inspectJpeg($path, $bytes),
                ImageInfo::PNG  => self::inspectPng($path, $bytes),
                ImageInfo::GIF  => self::inspectGif($path, $bytes),
                ImageInfo::WEBP => self::inspectWebp($path, $bytes),
            };
        } catch (\Throwable) {
            return null;
        }
    }

    private static function inspectJpeg(string $path, string $bytes): ?ImageInfo
    {
        $details = [
            'components'  => 3,
            'precision'   => 8,
            'progressive' => false,
            'arithmetic'  => false,
            'rgb_encoded' => false,
            'subsampling' => null,
            'quality'     => JpegQualityEstimator::estimate($bytes),
        ];

        $width  = 0;
        $height = 0;
        $adobeTransform = null;

        foreach (JpegSegments::headerSegments($bytes) as [$marker, $data]) {
            if ($marker === 0xEE && str_starts_with($data, 'Adobe') && strlen($data) >= 12) {
                $adobeTransform = ord($data[11]);
                continue;
            }

            $isSof = $marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true);
            if (! $isSof || strlen($data) < 6) {
                continue;
            }

            $details['precision']   = ord($data[0]);
            $height                 = unpack('n', substr($data, 1, 2))[1];
            $width                  = unpack('n', substr($data, 3, 2))[1];
            $count                  = ord($data[5]);
            $details['components']  = $count;
            $details['progressive'] = in_array($marker, [0xC2, 0xC6, 0xCA, 0xCE], true);
            $details['arithmetic']  = $marker >= 0xC9;

            $components = [];
            for ($i = 0; $i < $count; $i++) {
                $offset = 6 + $i * 3;
                if (strlen($data) < $offset + 3) {
                    break;
                }
                $sampling     = ord($data[$offset + 1]);
                $components[] = [ord($data[$offset]), $sampling >> 4, $sampling & 0x0F];
            }

            $details['subsampling'] = self::jpegSubsampling($components);

            if ($count === 3 && array_column($components, 0) === [0x52, 0x47, 0x42]) {
                $details['rgb_encoded'] = true;
            }
        }

        if ($adobeTransform === 0 && $details['components'] === 3) {
            $details['rgb_encoded'] = true;
        }

        if ($width === 0 || $height === 0) {
            return null;
        }

        return new ImageInfo($path, ImageInfo::JPEG, $width, $height, 1, false, $details);
    }

    private static function jpegSubsampling(array $components): ?string
    {
        if (count($components) === 1) {
            return 'gray';
        }

        if (count($components) !== 3) {
            return null;
        }

        [, $h0, $v0] = $components[0];
        [, $h1, $v1] = $components[1];
        [, $h2, $v2] = $components[2];

        if ($h1 !== $h2 || $v1 !== $v2 || $h1 === 0 || $v1 === 0) {
            return 'other';
        }

        return match ([intdiv($h0, $h1), intdiv($v0, $v1)]) {
            [1, 1]  => '444',
            [2, 1]  => '422',
            [2, 2]  => '420',
            [1, 2]  => '440',
            [4, 1]  => '411',
            default => 'other',
        };
    }

    private static function inspectPng(string $path, string $bytes): ?ImageInfo
    {
        $chunks = PngChunks::parse($bytes);
        if ($chunks === [] || $chunks[0][0] !== 'IHDR' || strlen($chunks[0][1]) < 13) {
            return null;
        }

        $ihdr      = $chunks[0][1];
        $width     = unpack('N', substr($ihdr, 0, 4))[1];
        $height    = unpack('N', substr($ihdr, 4, 4))[1];
        $bitDepth  = ord($ihdr[8]);
        $colorType = ord($ihdr[9]);
        $types     = array_column($chunks, 0);
        $hasTrns   = in_array('tRNS', $types, true);

        return new ImageInfo(
            $path,
            ImageInfo::PNG,
            $width,
            $height,
            1,
            in_array($colorType, [4, 6], true) || $hasTrns,
            [
                'bit_depth'  => $bitDepth,
                'color_type' => $colorType,
                'interlace'  => ord($ihdr[12]),
                'has_trns'   => $hasTrns,
                'apng'       => in_array('acTL', $types, true),
            ]
        );
    }

    private static function inspectGif(string $path, string $bytes): ?ImageInfo
    {
        $gif = GifBlocks::parse($bytes);
        if ($gif === null) {
            return null;
        }

        return new ImageInfo(
            $path,
            ImageInfo::GIF,
            $gif['width'],
            $gif['height'],
            $gif['frames'],
            $gif['transparent'],
            ['frames' => $gif['frames']]
        );
    }

    private static function inspectWebp(string $path, string $bytes): ?ImageInfo
    {
        $chunks   = WebpChunks::parse($bytes);
        $width    = 0;
        $height   = 0;
        $lossless = false;
        $lossy    = false;
        $alpha    = false;
        $frames   = 0;
        $animated = false;

        foreach ($chunks as [$type, $data]) {
            switch ($type) {
                case 'VP8X':
                    $flags    = ord($data[0]);
                    $animated = ($flags & 0x02) !== 0;
                    $alpha    = $alpha || ($flags & 0x10) !== 0;
                    $width    = (unpack('V', substr($data, 4, 3) . "\0")[1]) + 1;
                    $height   = (unpack('V', substr($data, 7, 3) . "\0")[1]) + 1;
                    break;
                case 'VP8L':
                    $lossless = true;
                    $v        = unpack('V', substr($data, 1, 4))[1];
                    $width    = $width ?: ($v & 0x3FFF) + 1;
                    $height   = $height ?: (($v >> 14) & 0x3FFF) + 1;
                    $alpha    = $alpha || (($v >> 28) & 1) === 1;
                    break;
                case 'VP8 ':
                    $lossy = true;
                    if ($width === 0 && strlen($data) >= 10) {
                        $width  = unpack('v', substr($data, 6, 2))[1] & 0x3FFF;
                        $height = unpack('v', substr($data, 8, 2))[1] & 0x3FFF;
                    }
                    break;
                case 'ALPH':
                    $alpha = true;
                    break;
                case 'ANMF':
                    $frames++;
                    break;
            }
        }

        if ($width === 0 || $height === 0) {
            return null;
        }

        return new ImageInfo(
            $path,
            ImageInfo::WEBP,
            $width,
            $height,
            max(1, $frames),
            $alpha,
            [
                'lossless' => $lossless && ! $lossy,
                'animated' => $animated || $frames > 1,
            ]
        );
    }
}

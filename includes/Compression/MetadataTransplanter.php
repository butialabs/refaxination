<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class MetadataTransplanter
{
    public static function transplant(string $originalPath, string $newPath, ImageInfo $info, ?int $width = null, ?int $height = null): void
    {
        $width  ??= $info->width;
        $height ??= $info->height;

        $original = self::read($originalPath);
        $new      = self::read($newPath);

        $result = match ($info->mime) {
            ImageInfo::JPEG => self::transplantJpeg($original, $new),
            ImageInfo::PNG  => self::transplantPng($original, $new),
            ImageInfo::GIF  => self::transplantGif($original, $new),
            ImageInfo::WEBP => self::transplantWebp($original, $new, $width, $height),
            default         => throw new \RuntimeException('Unsupported format: ' . $info->mime), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        };

        if ($result === $new) {
            return;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temp file in the system temp dir.
        if (file_put_contents($newPath, $result) === false) {
            throw new \RuntimeException('Could not write metadata to the compressed file.');
        }
    }

    public static function sameMetadata(string $originalPath, string $newPath, string $mime): bool
    {
        return self::extract(self::read($originalPath), $mime) === self::extract(self::read($newPath), $mime);
    }

    public static function extract(string $bytes, string $mime): array
    {
        return match ($mime) {
            ImageInfo::JPEG => array_values(array_map(
                static fn(array $s): string => $s[2],
                array_filter(
                    JpegSegments::split($bytes)['segments'],
                    static fn(array $s): bool => JpegSegments::isMetadataMarker($s[0])
                )
            )),
            ImageInfo::PNG  => self::metaChunks(PngChunks::parse($bytes), PngChunks::METADATA),
            ImageInfo::WEBP => self::metaChunks(WebpChunks::parse($bytes), WebpChunks::METADATA),
            ImageInfo::GIF  => self::gifMeta($bytes),
            default         => [],
        };
    }

    private static function transplantJpeg(string $original, string $new): string
    {
        $origMeta = array_filter(
            JpegSegments::split($original)['segments'],
            static fn(array $s): bool => JpegSegments::isMetadataMarker($s[0])
        );

        $split   = JpegSegments::split($new);
        $newHead = array_filter(
            $split['segments'],
            static fn(array $s): bool => ! JpegSegments::isMetadataMarker($s[0])
        );

        $out = "\xFF\xD8";
        foreach ($origMeta as $segment) {
            $out .= $segment[2];
        }
        foreach ($newHead as $segment) {
            $out .= $segment[2];
        }

        return $out . $split['rest'];
    }

    private static function transplantPng(string $original, string $new): string
    {
        $origMeta  = array_values(array_filter(
            PngChunks::parse($original),
            static fn(array $c): bool => in_array($c[0], PngChunks::METADATA, true)
        ));
        $newChunks = array_values(array_filter(
            PngChunks::parse($new),
            static fn(array $c): bool => ! in_array($c[0], PngChunks::METADATA, true)
        ));

        if ($newChunks === [] || $newChunks[0][0] !== 'IHDR') {
            throw new \RuntimeException('Compressed PNG has no IHDR.');
        }

        // Right after IHDR is valid for every metadata chunk.
        array_splice($newChunks, 1, 0, $origMeta);

        return PngChunks::build($newChunks);
    }

    private static function transplantGif(string $original, string $new): string
    {
        $orig = GifBlocks::parse($original);
        $gif  = GifBlocks::parse($new);

        if ($orig === null || $gif === null) {
            throw new \RuntimeException('Could not parse GIF blocks.');
        }

        $meta = array_filter($orig['blocks'], static fn(array $b): bool => in_array($b[0], ['comment', 'app'], true));
        $out  = $gif['header'];
        $done = false;

        foreach ($gif['blocks'] as [$kind, $raw]) {
            if (in_array($kind, ['comment', 'app'], true)) {
                continue;
            }

            // Before the first frame, after the loop extension.
            if (! $done && in_array($kind, ['gce', 'image', 'ext', 'trailer'], true)) {
                foreach ($meta as $block) {
                    $out .= $block[1];
                }
                $done = true;
            }

            $out .= $raw;
        }

        return $out;
    }

    private static function transplantWebp(string $original, string $new, int $width, int $height): string
    {
        $origMeta = [];
        foreach (WebpChunks::parse($original) as $chunk) {
            if (in_array($chunk[0], WebpChunks::METADATA, true)) {
                $origMeta[$chunk[0]] = $chunk;
            }
        }

        $newChunks = WebpChunks::parse($new);
        $hadVp8x   = false;
        $alpha     = false;
        $image     = [];

        foreach ($newChunks as [$type, $data]) {
            if ($type === 'VP8X') {
                $hadVp8x = true;
                $alpha   = $alpha || (ord($data[0]) & 0x10) !== 0;
                continue;
            }
            if (in_array($type, WebpChunks::METADATA, true)) {
                continue;
            }
            if ($type === 'ALPH') {
                $alpha = true;
            }
            if ($type === 'VP8L' && strlen($data) >= 5) {
                $alpha = $alpha || ((unpack('V', substr($data, 1, 4))[1] >> 28) & 1) === 1;
            }
            $image[] = [$type, $data];
        }

        if ($origMeta === [] && ! $hadVp8x) {
            return $new;
        }

        $flags = (isset($origMeta['ICCP']) ? 0x20 : 0)
            | ($alpha ? 0x10 : 0)
            | (isset($origMeta['EXIF']) ? 0x08 : 0)
            | (isset($origMeta['XMP ']) ? 0x04 : 0);

        $vp8x = chr($flags) . "\0\0\0"
            . substr(pack('V', $width - 1), 0, 3)
            . substr(pack('V', $height - 1), 0, 3);

        $chunks = [['VP8X', $vp8x]];
        if (isset($origMeta['ICCP'])) {
            $chunks[] = $origMeta['ICCP'];
        }
        array_push($chunks, ...$image);
        if (isset($origMeta['EXIF'])) {
            $chunks[] = $origMeta['EXIF'];
        }
        if (isset($origMeta['XMP '])) {
            $chunks[] = $origMeta['XMP '];
        }

        return WebpChunks::build($chunks);
    }

    private static function metaChunks(array $chunks, array $types): array
    {
        $out = [];
        foreach ($chunks as [$type, $data]) {
            if (in_array($type, $types, true)) {
                $out[] = $type . ':' . $data;
            }
        }
        return $out;
    }

    private static function gifMeta(string $bytes): array
    {
        $gif = GifBlocks::parse($bytes);
        if ($gif === null) {
            throw new \RuntimeException('Could not parse GIF blocks.');
        }

        return array_values(array_map(
            static fn(array $b): string => $b[1],
            array_filter($gif['blocks'], static fn(array $b): bool => in_array($b[0], ['comment', 'app'], true))
        ));
    }

    private static function read(string $path): string
    {
        clearstatcache(true, $path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read.
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException('Could not read ' . basename($path)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
        }
        return $bytes;
    }
}

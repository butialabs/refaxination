<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class JpegSegments
{
    public static function split(string $bytes): array
    {
        $len = strlen($bytes);

        if ($len < 4 || ! str_starts_with($bytes, "\xFF\xD8")) {
            throw new \RuntimeException('Not a JPEG stream.');
        }

        $segments = [];
        $pos      = 2;

        while ($pos + 4 <= $len) {
            if ($bytes[$pos] !== "\xFF") {
                throw new \RuntimeException('Corrupt JPEG marker stream.');
            }

            while ($pos + 1 < $len && $bytes[$pos + 1] === "\xFF") {
                $pos++;
            }

            $marker = ord($bytes[$pos + 1]);

            if ($marker === 0xDA || $marker === 0xD9) {
                break;
            }

            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                $segments[] = [$marker, '', substr($bytes, $pos, 2)];
                $pos       += 2;
                continue;
            }

            $segLen = unpack('n', substr($bytes, $pos + 2, 2))[1];
            if ($segLen < 2 || $pos + 2 + $segLen > $len) {
                throw new \RuntimeException('Truncated JPEG segment.');
            }

            $raw        = substr($bytes, $pos, 2 + $segLen);
            $segments[] = [$marker, substr($raw, 4), $raw];
            $pos       += 2 + $segLen;
        }

        return ['segments' => $segments, 'rest' => substr($bytes, $pos)];
    }

    public static function headerSegments(string $bytes): array
    {
        return array_map(
            static fn(array $s): array => [$s[0], $s[1]],
            self::split($bytes)['segments']
        );
    }

    // APP14 (Adobe) describes the colour transform of the encoded data, so the encoder's copy stays.
    public static function isMetadataMarker(int $marker): bool
    {
        return ($marker >= 0xE0 && $marker <= 0xEF && $marker !== 0xEE) || $marker === 0xFE;
    }
}

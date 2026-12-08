<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class WebpChunks
{
    public const METADATA = ['ICCP', 'EXIF', 'XMP '];

    public static function parse(string $bytes): array
    {
        if (substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            throw new \RuntimeException('Not a WebP stream.');
        }

        $chunks = [];
        $pos    = 12;
        $len    = strlen($bytes);

        while ($pos + 8 <= $len) {
            $type = substr($bytes, $pos, 4);
            $size = unpack('V', substr($bytes, $pos + 4, 4))[1];

            if ($pos + 8 + $size > $len) {
                throw new \RuntimeException('Truncated WebP chunk.');
            }

            $chunks[] = [$type, substr($bytes, $pos + 8, $size)];
            $pos     += 8 + $size + ($size & 1);
        }

        return $chunks;
    }

    public static function build(array $chunks): string
    {
        $body = 'WEBP';

        foreach ($chunks as [$type, $data]) {
            $size  = strlen($data);
            $body .= $type . pack('V', $size) . $data . (($size & 1) ? "\0" : '');
        }

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }
}

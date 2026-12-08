<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class PngChunks
{
    public const SIGNATURE = "\x89PNG\r\n\x1A\n";

    public const METADATA = [
        'iCCP', 'sRGB', 'gAMA', 'cHRM', 'cICP', 'mDCV', 'cLLI',
        'eXIf', 'tEXt', 'zTXt', 'iTXt', 'pHYs', 'tIME',
    ];

    public static function parse(string $bytes): array
    {
        if (! str_starts_with($bytes, self::SIGNATURE)) {
            throw new \RuntimeException('Not a PNG stream.');
        }

        $chunks = [];
        $pos    = 8;
        $len    = strlen($bytes);

        while ($pos + 12 <= $len) {
            $size = unpack('N', substr($bytes, $pos, 4))[1];
            $type = substr($bytes, $pos + 4, 4);

            if ($pos + 12 + $size > $len) {
                throw new \RuntimeException('Truncated PNG chunk.');
            }

            $chunks[] = [$type, substr($bytes, $pos + 8, $size)];
            $pos     += 12 + $size;

            if ($type === 'IEND') {
                break;
            }
        }

        return $chunks;
    }

    public static function build(array $chunks): string
    {
        $out = self::SIGNATURE;

        foreach ($chunks as [$type, $data]) {
            $out .= pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        }

        return $out;
    }
}

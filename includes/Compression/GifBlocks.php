<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class GifBlocks
{
    private const LOOP_APPS = ['NETSCAPE2.0', 'ANIMEXTS1.0'];

    public static function parse(string $bytes): ?array
    {
        $len = strlen($bytes);

        if ($len < 13 || ! (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a'))) {
            return null;
        }

        $width  = unpack('v', substr($bytes, 6, 2))[1];
        $height = unpack('v', substr($bytes, 8, 2))[1];
        $packed = ord($bytes[10]);
        $pos    = 13;

        if ($packed & 0x80) {
            $pos += 3 * (1 << (($packed & 0x07) + 1));
        }

        $header      = substr($bytes, 0, $pos);
        $blocks      = [];
        $frames      = 0;
        $transparent = false;

        while ($pos < $len) {
            $start = $pos;
            $byte  = ord($bytes[$pos]);

            if ($byte === 0x3B) {
                $blocks[] = ['trailer', "\x3B"];
                break;
            }

            if ($byte === 0x21) {
                if ($pos + 2 >= $len) {
                    return null;
                }

                $label = ord($bytes[$pos + 1]);
                $pos  += 2;

                if ($label === 0xF9 && $pos + 1 < $len && (ord($bytes[$pos + 1]) & 0x01)) {
                    $transparent = true;
                }

                $appId = $label === 0xFF ? substr($bytes, $pos + 1, 11) : '';
                $pos   = self::skipSubBlocks($bytes, $pos);

                $kind = match ($label) {
                    0xF9    => 'gce',
                    0xFE    => 'comment',
                    0xFF    => in_array($appId, self::LOOP_APPS, true) ? 'loop' : 'app',
                    default => 'ext',
                };

                $blocks[] = [$kind, substr($bytes, $start, $pos - $start)];
                continue;
            }

            if ($byte === 0x2C) {
                if ($pos + 10 > $len) {
                    return null;
                }

                $localPacked = ord($bytes[$pos + 9]);
                $pos        += 10;

                if ($localPacked & 0x80) {
                    $pos += 3 * (1 << (($localPacked & 0x07) + 1));
                }

                $pos++;
                $pos = self::skipSubBlocks($bytes, $pos);
                $frames++;

                $blocks[] = ['image', substr($bytes, $start, $pos - $start)];
                continue;
            }

            return null;
        }

        return [
            'width'       => $width,
            'height'      => $height,
            'frames'      => $frames,
            'transparent' => $transparent,
            'header'      => $header,
            'blocks'      => $blocks,
        ];
    }

    private static function skipSubBlocks(string $bytes, int $pos): int
    {
        $len = strlen($bytes);

        while ($pos < $len) {
            $size = ord($bytes[$pos]);
            $pos++;

            if ($size === 0) {
                return $pos;
            }

            $pos += $size;
        }

        throw new \RuntimeException('Truncated GIF sub-blocks.');
    }
}

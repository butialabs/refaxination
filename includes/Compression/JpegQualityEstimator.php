<?php

declare(strict_types=1);

namespace Refaxination\Compression;

final class JpegQualityEstimator
{
    private const LUMA = [
        16, 11, 10, 16, 24, 40, 51, 61,
        12, 12, 14, 19, 26, 58, 60, 55,
        14, 13, 16, 24, 40, 57, 69, 56,
        14, 17, 22, 29, 51, 87, 80, 62,
        18, 22, 37, 56, 68, 109, 103, 77,
        24, 35, 55, 64, 81, 104, 113, 92,
        49, 64, 78, 87, 103, 121, 120, 101,
        72, 92, 95, 98, 112, 100, 103, 99,
    ];

    private const CHROMA = [
        17, 18, 24, 47, 99, 99, 99, 99,
        18, 21, 26, 66, 99, 99, 99, 99,
        24, 26, 56, 99, 99, 99, 99, 99,
        47, 66, 99, 99, 99, 99, 99, 99,
        99, 99, 99, 99, 99, 99, 99, 99,
        99, 99, 99, 99, 99, 99, 99, 99,
        99, 99, 99, 99, 99, 99, 99, 99,
        99, 99, 99, 99, 99, 99, 99, 99,
    ];

    // DQT stores values in zig-zag order.
    private const ZIGZAG = [
        0, 1, 8, 16, 9, 2, 3, 10, 17, 24, 32, 25, 18, 11, 4, 5,
        12, 19, 26, 33, 40, 48, 41, 34, 27, 20, 13, 6, 7, 14, 21, 28,
        35, 42, 49, 56, 57, 50, 43, 36, 29, 22, 15, 23, 30, 37, 44, 51,
        58, 59, 52, 45, 38, 31, 39, 46, 53, 60, 61, 54, 47, 55, 62, 63,
    ];

    public static function estimate(string $bytes): ?int
    {
        try {
            $tables = self::readTables($bytes);
        } catch (\Throwable) {
            return null;
        }

        if (! isset($tables[0])) {
            return null;
        }

        $bestQuality = null;
        $bestError   = PHP_INT_MAX;

        for ($q = 1; $q <= 100; $q++) {
            $error = self::tableError($tables[0], self::LUMA, $q);
            if (isset($tables[1])) {
                $error += self::tableError($tables[1], self::CHROMA, $q);
            }

            // On a tie, keep the higher quality.
            if ($error <= $bestError) {
                $bestError   = $error;
                $bestQuality = $q;
            }
        }

        return $bestQuality;
    }

    private static function readTables(string $bytes): array
    {
        $tables = [];

        foreach (JpegSegments::headerSegments($bytes) as [$marker, $data]) {
            if ($marker !== 0xDB) {
                continue;
            }

            $pos = 0;
            $len = strlen($data);

            while ($pos < $len) {
                $pqTq      = ord($data[$pos]);
                $precision = $pqTq >> 4;
                $id        = $pqTq & 0x0F;
                $pos++;

                $values = [];
                for ($i = 0; $i < 64; $i++) {
                    if ($precision === 0) {
                        $values[] = ord($data[$pos]);
                        $pos++;
                    } else {
                        $values[] = unpack('n', substr($data, $pos, 2))[1];
                        $pos     += 2;
                    }
                }

                $tables[$id] = $values;
            }
        }

        return $tables;
    }

    private static function tableError(array $actual, array $standard, int $quality): int
    {
        $scale = $quality < 50 ? intdiv(5000, $quality) : 200 - $quality * 2;
        $error = 0;

        foreach ($actual as $k => $value) {
            $expected = intdiv($standard[self::ZIGZAG[$k]] * $scale + 50, 100);
            $expected = max(1, min(255, $expected));
            $error   += abs($value - $expected);
        }

        return $error;
    }
}

<?php

declare(strict_types=1);

namespace Refaxination\Compression;

use Refaxination\Compression\Engine\EngineInterface;
use Refaxination\Compression\Engine\GdEngine;
use Refaxination\Compression\Engine\ImagickEngine;
use Refaxination\Compression\Engine\VipsEngine;

final class EngineResolver
{
    public const NAMES = ['vips', 'imagick', 'gd'];

    private array $engines;

    public function __construct(?string $forced = null)
    {
        $engines = array_values(array_filter(self::all(), static fn(EngineInterface $e): bool => $e->isAvailable()));

        if ($forced !== null) {
            $engines = array_values(array_filter($engines, static fn(EngineInterface $e): bool => $e->name() === $forced));

            if ($engines === []) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI only.
                throw new \InvalidArgumentException(sprintf('Engine "%s" is not available on this server.', $forced));
            }
        }

        $this->engines = $engines;
    }

    public static function all(): array
    {
        return [new VipsEngine(), new ImagickEngine(), new GdEngine()];
    }

    public function engines(): array
    {
        return $this->engines;
    }

    public function pick(ImageInfo $info): ?EngineInterface
    {
        foreach ($this->engines as $engine) {
            if ($engine->supports($info)) {
                return $engine;
            }
        }

        return null;
    }
}

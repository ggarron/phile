<?php

declare(strict_types=1);

namespace Phile;

/**
 * Immutable value object representing a single parsed source file.
 * Created during the collection pass; rendered during the render pass.
 */
class Page
{
    public function __construct(
        public readonly string $sourcePath,
        public readonly array  $frontMatter,
        public readonly string $body,
        public readonly string $outputPath,
        public readonly string $url,
    ) {}

    public function isPost(): bool
    {
        return isset($this->frontMatter['date']);
    }

    public function title(): string
    {
        return $this->frontMatter['title'] ?? 'Untitled';
    }

    public function date(): ?\DateTimeInterface
    {
        $value = $this->frontMatter['date'] ?? null;

        if ($value instanceof \DateTimeInterface) {
            return $value;
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Phile;

use Symfony\Component\Yaml\Yaml;

class FrontMatterParser
{
    /**
     * Splits a raw file string into its YAML front matter and body.
     *
     * Returns ['front_matter' => array, 'body' => string].
     * If no front matter block is present, front_matter is [] and body is the full input.
     */
    public function parse(string $raw): array
    {
        $raw = ltrim($raw);

        if (!str_starts_with($raw, '---')) {
            return ['front_matter' => [], 'body' => $raw];
        }

        // Matches: opening ---, YAML block, closing ---, remaining body.
        // The 's' flag makes '.' match newlines so YAML spans multiple lines.
        if (!preg_match('/^---\r?\n(.*?)\r?\n---\r?\n?(.*)/s', $raw, $matches)) {
            return ['front_matter' => [], 'body' => $raw];
        }

        return [
            'front_matter' => Yaml::parse($matches[1], Yaml::PARSE_DATETIME) ?? [],
            'body'         => $matches[2],
        ];
    }
}

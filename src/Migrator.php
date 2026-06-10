<?php

declare(strict_types=1);

namespace Phile;

use Symfony\Component\Yaml\Yaml;

/**
 * Normalizes Hugo/Middleman front matter to Phile conventions.
 *
 * Default: dry-run (prints what would change, writes nothing).
 * Pass write: true to apply changes to files on disk.
 */
class Migrator
{
    /**
     * Keys that are Hugo/Middleman-specific and have no meaning in Phile.
     * Removed unconditionally (except draft: true — see migrateFile).
     */
    private const REMOVE_KEYS = [
        'slug', 'aliases', 'weight', 'lastmod',
        'categories', 'tags', 'series',
        'type', 'kind', 'outputs', 'params',
        'markup', 'toc',
    ];

    public function __construct(
        private readonly string $configPath = '/app/config/sites.yaml',
        private readonly bool   $write = false,
    ) {}

    public function migrate(?string $onlyKey = null): void
    {
        if (!file_exists($this->configPath)) {
            $this->error("Config not found: {$this->configPath}");
            exit(1);
        }

        $config = Yaml::parseFile($this->configPath);
        $sites  = $config['sites'] ?? [];

        if ($onlyKey !== null && !isset($sites[$onlyKey])) {
            $known = implode(', ', array_keys($sites));
            $this->error("Unknown site key \"{$onlyKey}\". Known: {$known}");
            exit(1);
        }

        if (!$this->write) {
            echo "Dry-run mode — no files will be modified. Pass --write to apply.\n\n";
        }

        foreach ($sites as $key => $site) {
            if ($onlyKey !== null && $key !== $onlyKey) {
                continue;
            }
            $this->migrateSite($key, $site);
        }
    }

    private function migrateSite(string $key, array $site): void
    {
        $sourceDir = '/app/' . $site['source'];

        if (!is_dir($sourceDir)) {
            echo "[{$key}] Skipping: source not found ({$sourceDir})\n\n";
            return;
        }

        echo "[{$key}] Scanning {$site['source']}...\n";

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $scanned  = 0;
        $modified = 0;
        $warnings = 0;

        foreach ($it as $file) {
            if ($file->getExtension() !== 'md') {
                continue;
            }
            $scanned++;
            [$changed, $warned] = $this->migrateFile($file->getPathname(), $sourceDir);
            if ($changed) {
                $modified++;
            }
            if ($warned) {
                $warnings++;
            }
        }

        $action  = $this->write ? 'modified' : 'would be modified';
        $warnStr = $warnings > 0 ? ", {$warnings} warning(s)" : '';
        echo "[{$key}] {$scanned} file(s) scanned, {$modified} {$action}{$warnStr}.\n\n";
    }

    /**
     * Inspects one file, computes changes, prints them, and writes if enabled.
     *
     * @return array{0: bool, 1: bool} [changed, warned]
     */
    private function migrateFile(string $path, string $sourceDir): array
    {
        $raw = file_get_contents($path);

        if (!preg_match('/^---\r?\n(.*?)\r?\n---\r?\n?(.*)/s', $raw, $m)) {
            return [false, false];
        }

        $yamlBlock = $m[1];
        $body      = $m[2];

        // Parse without PARSE_DATETIME to get raw PHP values (dates come back as
        // integers from YAML 1.1 timestamp parsing).
        $fm = Yaml::parse($yamlBlock) ?? [];
        if (!is_array($fm)) {
            return [false, false];
        }

        $changes = [];

        // 1. Date normalization — strip time component when present.
        if (array_key_exists('date', $fm)) {
            $result = $this->normalizeDate($fm['date'], $yamlBlock);
            if ($result !== null) {
                $fm['date'] = $result['value'];
                if ($result['changed']) {
                    $changes[] = "~ date: {$result['from']} → {$result['value']}";
                }
            }
        }

        // 2. draft: true → warn and skip; draft: false → remove.
        if (array_key_exists('draft', $fm)) {
            if ($fm['draft'] === true) {
                $rel = substr($path, strlen('/app/'));
                echo "  WARNING {$rel}: draft: true — skipped (review manually)\n";
                return [false, true];
            }
            $changes[] = '- draft: false';
            unset($fm['draft']);
        }

        // 3. Remove Hugo/Middleman-only keys.
        foreach (self::REMOVE_KEYS as $k) {
            if (!array_key_exists($k, $fm)) {
                continue;
            }
            $val       = $fm[$k];
            $display   = is_array($val) ? json_encode($val) : (string) $val;
            $changes[] = "- {$k}: {$display}";
            unset($fm[$k]);
        }

        // 4. Add url: if missing — mirrors the implicit output-path logic in Builder.
        if (!array_key_exists('url', $fm)) {
            $relative  = substr($path, strlen($sourceDir) + 1);
            $url       = '/' . preg_replace('/\.md$/', '.html', $relative);
            $changes[] = "+ url: {$url}";
            $fm['url'] = $url;
        }

        // 5. Add layout: if missing.
        if (!array_key_exists('layout', $fm)) {
            $layout       = array_key_exists('date', $fm) ? 'post' : 'default';
            $changes[]    = "+ layout: {$layout}";
            $fm['layout'] = $layout;
        }

        if (empty($changes)) {
            return [false, false];
        }

        $rel = substr($path, strlen('/app/'));
        echo "  {$rel}\n";
        foreach ($changes as $line) {
            echo "    {$line}\n";
        }

        if ($this->write) {
            $newYaml = Yaml::dump($fm, 10, 2);
            // symfony/yaml quotes strings that look like YAML timestamps (e.g. '2020-03-15').
            // Unquote date-only values so FrontMatterParser's PARSE_DATETIME can read them
            // back as DateTime objects, which Page::date() requires.
            $newYaml = preg_replace(
                '/^(date): \'(\d{4}-\d{2}-\d{2})\'\s*$/m',
                '$1: $2',
                $newYaml,
            );
            file_put_contents($path, "---\n{$newYaml}---\n{$body}");
        }

        return [true, false];
    }

    /**
     * Normalizes a date front-matter value to a YYYY-MM-DD string.
     *
     * Symfony/yaml parses bare YAML 1.1 timestamps as Unix integers (without
     * PARSE_DATETIME). Datetime strings with a time component are also integers.
     * This method handles ints, DateTimeInterface, and raw strings uniformly.
     *
     * Returns null when the value cannot be interpreted as a date.
     *
     * @return array{value: string, from: string, changed: bool}|null
     */
    private function normalizeDate(mixed $raw, string $yamlBlock): ?array
    {
        $fromString = '';
        if (preg_match('/^date:\s*(.+)$/m', $yamlBlock, $m)) {
            $fromString = trim($m[1], " '\"\t");
        }

        if (is_int($raw)) {
            $normalized = date('Y-m-d', $raw);
            // Bare YYYY-MM-DD was already the correct date — no visible change.
            $changed = $fromString !== $normalized;
            return ['value' => $normalized, 'from' => $fromString, 'changed' => $changed];
        }

        if ($raw instanceof \DateTimeInterface) {
            $normalized = $raw->format('Y-m-d');
            return ['value' => $normalized, 'from' => $fromString, 'changed' => $fromString !== $normalized];
        }

        if (is_string($raw)) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
                return ['value' => $raw, 'from' => $fromString, 'changed' => false];
            }
            try {
                $normalized = (new \DateTime($raw))->format('Y-m-d');
                return ['value' => $normalized, 'from' => $fromString, 'changed' => $fromString !== $normalized];
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }

    private function error(string $message): void
    {
        fwrite(STDERR, "ERROR: {$message}\n");
    }
}

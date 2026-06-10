<?php

declare(strict_types=1);

namespace Phile;

use Symfony\Component\Yaml\Yaml;

/**
 * Imports Middleman source files into Phile content directories.
 *
 * Default: dry-run (prints what would be written, writes nothing).
 * Pass write: true to apply. Pass force: true to overwrite existing files.
 */
class MiddlemanImporter
{
    private const REMOVE_KEYS = [
        'robots', 'meta-tags', 'wordpress_id', 'wordpress_url',
        'category', 'markup', 'published', 'tags', 'section',
        'sitemap', 'gallery', 'blog', 'canonical',
    ];

    private const LAYOUT_MAP = [
        'post'      => 'post',
        'es_post'   => 'post',
        'pages'     => 'default',
        'es_blog'   => 'default',
        'articles'  => 'default',
        'articulos' => 'default',
        'es_pages'  => 'default',
    ];

    private int $imported = 0;
    private int $skipped  = 0;
    private int $warnings = 0;

    public function __construct(
        private readonly string $sourceDir,
        private readonly string $targetDir,
        private readonly bool   $write = false,
        private readonly bool   $force = false,
    ) {}

    public function import(): void
    {
        if (!is_dir($this->sourceDir)) {
            fwrite(STDERR, "ERROR: Source not found: {$this->sourceDir}\n");
            exit(1);
        }

        if (!$this->write) {
            echo "Dry-run mode — no files will be written. Pass --write to apply.\n\n";
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            $name = $file->getFilename();

            if (str_ends_with($name, '.html.md')) {
                $this->processFile($file->getPathname(), 'md');
            } elseif (str_ends_with($name, '.html.textile')) {
                $this->processFile($file->getPathname(), 'textile');
            }
            // skip .erb, .ico, .png, .xml.builder, etc.
        }

        $action = $this->write ? 'imported' : 'would import';
        echo "\nDone: {$this->imported} {$action}, {$this->skipped} skipped";
        if ($this->warnings > 0) {
            echo ", {$this->warnings} warning(s)";
        }
        echo ".\n";
    }

    private function processFile(string $sourcePath, string $format): void
    {
        $raw = file_get_contents($sourcePath);

        if (!preg_match('/^---\r?\n(.*?)\r?\n---\r?\n?(.*)/s', $raw, $m)) {
            echo "  SKIP (no front matter): " . $this->relSource($sourcePath) . "\n";
            $this->skipped++;
            return;
        }

        $yamlBlock = $m[1];
        $body      = $m[2];

        $fm = Yaml::parse($yamlBlock) ?? [];
        if (!is_array($fm)) {
            $this->skipped++;
            return;
        }

        // Derive category (subdir relative to source root) and filename
        $relPath  = substr($sourcePath, strlen($this->sourceDir) + 1);
        // e.g. "linux/2011-07-10-n9-and-meego.html.md"
        //   or "about.html.md"
        //   or "articles/bash-for-loop-examples.html.md"

        $parts    = explode('/', $relPath);
        $filename = array_pop($parts);
        $category = implode('/', $parts); // empty for top-level pages

        // Derive slug: strip YYYY-MM-DD- date prefix if present, then strip .html.md/.html.textile
        $slug = preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', $filename);
        $slug = preg_replace('/\.html\.(md|textile)$/', '', $slug);

        // Compute legacy-compatible URL
        $url = $category !== ''
            ? "/{$category}/{$slug}.html"
            : "/{$slug}.html";

        // Target filename keeps date prefix for ordering; normalise extension to .md
        $targetFilename = preg_replace('/\.html\.(md|textile)$/', '.md', $filename);

        $targetPath = $category !== ''
            ? "{$this->targetDir}/{$category}/{$targetFilename}"
            : "{$this->targetDir}/{$targetFilename}";

        // Skip if exists and not forcing
        if (!$this->force && file_exists($targetPath)) {
            echo "  SKIP (exists): " . $this->relTarget($targetPath) . "\n";
            $this->skipped++;
            return;
        }

        // --- Front matter transformations ---

        // 1. Date normalisation
        if (array_key_exists('date', $fm)) {
            $normalized = $this->normalizeDate($fm['date']);
            if ($normalized !== null) {
                $fm['date'] = $normalized;
            }
        }

        // 2. summary → description promotion
        if (!empty($fm['summary']) && empty($fm['description'])) {
            $fm['description'] = $fm['summary'];
        }

        // 3. Remove Middleman-only keys
        foreach (self::REMOVE_KEYS as $k) {
            unset($fm[$k]);
        }
        // summary always removed after possible promotion
        unset($fm['summary']);

        // 4. Layout mapping
        $layout = $fm['layout'] ?? null;
        if ($layout !== null && isset(self::LAYOUT_MAP[$layout])) {
            $fm['layout'] = self::LAYOUT_MAP[$layout];
        } elseif ($layout === null || !in_array($layout, ['post', 'default'], true)) {
            $fm['layout'] = array_key_exists('date', $fm) ? 'post' : 'default';
        }

        // 5. Set URL
        $fm['url'] = $url;

        // --- Body conversion ---
        if ($format === 'textile') {
            $body = $this->textileToMarkdown($body);
        }

        // --- Output ---
        $rel = $this->relTarget($targetPath);
        echo "  {$rel}  (url: {$url})\n";

        if ($this->write) {
            $dir = dirname($targetPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            $newYaml = Yaml::dump($fm, 10, 2);
            // Unquote date-only values so FrontMatterParser's PARSE_DATETIME can read them
            $newYaml = preg_replace(
                '/^(date): \'(\d{4}-\d{2}-\d{2})\'\s*$/m',
                '$1: $2',
                $newYaml,
            );

            file_put_contents($targetPath, "---\n{$newYaml}---\n{$body}");
        }

        $this->imported++;
    }

    /**
     * Regex-based Textile → Markdown converter covering the constructs used in
     * a Middleman source directory.
     */
    private function textileToMarkdown(string $text): string
    {
        // 1. ATX headers: h1. through h6.
        $text = preg_replace_callback(
            '/^h([1-6])\.\s*(.+)$/m',
            fn($m) => str_repeat('#', (int) $m[1]) . ' ' . trim($m[2]),
            $text,
        );

        // 2. Links: "text":url → [text](url)
        $text = preg_replace('/"([^"]+)":(\S+)/', '[$1]($2)', $text);

        // 3. Extended blockquote: bq.. (multi-paragraph) … p.
        //    Convert the whole block between bq.. and p. to > prefixed lines.
        $text = preg_replace_callback(
            '/^bq\.\.\s*\n(.*?)(?=^p\.)/ms',
            function ($m) {
                $block = trim($m[1]);
                $lines = explode("\n", $block);
                return implode("\n", array_map(fn($l) => '> ' . $l, $lines)) . "\n\n";
            },
            $text,
        );
        // Remove leftover p. paragraph terminators
        $text = preg_replace('/^p\.\s*\n/m', "\n", $text);

        // 4. Single-line blockquote: bq. text
        $text = preg_replace('/^bq\.\s+(.+)$/m', '> $1', $text);

        // 5. Definition lists: - *term* := definition  →  **term**: definition
        //    Also handles: - term := definition
        $text = preg_replace(
            '/^-\s+\*?([^*\n:=]+)\*?\s*:=\s*(.+)$/m',
            '**$1**: $2',
            $text,
        );

        // 6. Bold: *text* → **text**  (skip already-doubled **)
        $text = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '**$1**', $text);

        // 7. EM-dash attribution: standalone "-- Author" line
        $text = preg_replace('/^--\s+(.+)$/m', '— $1', $text);

        return $text;
    }

    private function normalizeDate(mixed $raw): ?string
    {
        if (is_int($raw)) {
            return date('Y-m-d', $raw);
        }
        if ($raw instanceof \DateTimeInterface) {
            return $raw->format('Y-m-d');
        }
        if (is_string($raw)) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
                return $raw;
            }
            // Middleman format: "2011-07-30 13:50:09 00:00" or "2011-8-02 07:35:00 00:00"
            if (preg_match('/^(\d{4}-\d{1,2}-\d{1,2})[ T]/', $raw, $m)) {
                return (new \DateTime($m[1]))->format('Y-m-d');
            }
            try {
                return (new \DateTime($raw))->format('Y-m-d');
            } catch (\Exception) {
                return null;
            }
        }
        return null;
    }

    private function relSource(string $path): string
    {
        return substr($path, strlen($this->sourceDir) + 1);
    }

    private function relTarget(string $path): string
    {
        return substr($path, strlen($this->targetDir) + 1);
    }
}

<?php

declare(strict_types=1);

namespace Phile;

use League\CommonMark\CommonMarkConverter;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class Builder
{
    private readonly FrontMatterParser $fmParser;
    private readonly CommonMarkConverter $markdown;
    private readonly LayoutRenderer $renderer;

    public function __construct(
        private readonly string $configPath = '/app/config/sites.yaml',
        private readonly string $layoutsDir = '/app/layouts',
        private readonly string $assetsDir  = '/app/assets',
    ) {
        $this->fmParser = new FrontMatterParser();
        $this->markdown = new CommonMarkConverter(['html_input' => 'allow']);
        $this->renderer = new LayoutRenderer(
            new Environment(new FilesystemLoader($this->layoutsDir)),
            $this->fmParser,
            $this->layoutsDir,
        );
    }

    /**
     * @param string|null $onlyKey When set, builds only the site with this key.
     *                             Prints an error to stderr and exits if the key is unknown.
     */
    public function build(?string $onlyKey = null): void
    {
        if (!file_exists($this->configPath)) {
            $this->error("Config file not found: {$this->configPath}");
            exit(1);
        }

        $config = Yaml::parseFile($this->configPath);
        $sites  = $config['sites'] ?? [];

        if (empty($sites)) {
            $this->error("No sites configured in {$this->configPath}.");
            exit(1);
        }

        if ($onlyKey !== null && !isset($sites[$onlyKey])) {
            $known = implode(', ', array_keys($sites));
            $this->error("Unknown site key \"{$onlyKey}\". Known keys: {$known}");
            exit(1);
        }

        $start = hrtime(true);

        foreach ($sites as $key => $site) {
            if ($onlyKey !== null && $key !== $onlyKey) {
                continue;
            }
            $this->buildSite($key, $site);
        }

        $ms = intdiv(hrtime(true) - $start, 1_000_000);
        echo "Build complete in {$ms} ms.\n";
    }

    /**
     * Removes the output directory and everything in it.
     * Reads sites.yaml to find all output directories, then removes each.
     */
    public function clean(): void
    {
        if (!file_exists($this->configPath)) {
            $this->error("Config file not found: {$this->configPath}");
            exit(1);
        }

        $config = Yaml::parseFile($this->configPath);
        $sites  = $config['sites'] ?? [];

        // Collect unique output roots to avoid double-deleting shared parents.
        $roots = [];
        foreach ($sites as $site) {
            if (!empty($site['output'])) {
                $roots[] = '/app/' . $site['output'];
            }
        }
        $roots = array_unique($roots);

        // Walk up to find the highest shared parent under /app/output/.
        // Simpler: just remove /app/output entirely if all outputs share that prefix.
        $allUnderOutput = array_filter($roots, fn($r) => str_starts_with($r, '/app/output'));
        if (count($allUnderOutput) === count($roots)) {
            $this->removeDir('/app/output');
            echo "Cleaned: output/\n";
        } else {
            foreach ($roots as $root) {
                $this->removeDir($root);
                echo "Cleaned: " . str_replace('/app/', '', $root) . "\n";
            }
        }

        echo "Clean complete.\n";
    }

    /**
     * Polls source files, layouts, and assets for mtime changes.
     * Triggers a full build whenever anything changes.
     * Runs until the process is killed (Ctrl+C).
     */
    public function watch(?string $onlyKey = null): void
    {
        echo "Phile watch mode — polling every 2 s (Ctrl+C to stop)\n";
        $this->build($onlyKey);
        $snapshot = $this->scanMtimes($onlyKey);

        while (true) {
            sleep(2);
            $current = $this->scanMtimes($onlyKey);
            if ($current !== $snapshot) {
                $changed = array_keys(array_diff_assoc($current, $snapshot))
                    + array_keys(array_diff_key($snapshot, $current));
                echo "\n[watch] " . count($changed) . " file(s) changed — rebuilding...\n";
                $this->build($onlyKey);
                $snapshot = $current;
            }
        }
    }

    /**
     * Returns a filename → mtime map for all watched paths:
     * config file, source content, layouts, and assets.
     */
    private function scanMtimes(?string $onlyKey): array
    {
        $mtimes = [];

        if (file_exists($this->configPath)) {
            $mtimes[$this->configPath] = filemtime($this->configPath) ?: 0;
        }

        $config = file_exists($this->configPath)
            ? (Yaml::parseFile($this->configPath)['sites'] ?? [])
            : [];

        $watchedAssetDirs = [$this->assetsDir];

        foreach ($config as $key => $site) {
            if ($onlyKey !== null && $key !== $onlyKey) {
                continue;
            }
            $sourceDir = '/app/' . $site['source'];
            if (is_dir($sourceDir)) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
                );
                foreach ($it as $file) {
                    $mtimes[$file->getPathname()] = $file->getMTime();
                }
            }
            if (!empty($site['assets_source'])) {
                $watchedAssetDirs[] = '/app/' . $site['assets_source'];
            }
        }

        foreach (array_merge([$this->layoutsDir], array_unique($watchedAssetDirs)) as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                $mtimes[$file->getPathname()] = $file->getMTime();
            }
        }

        return $mtimes;
    }

    // -------------------------------------------------------------------------
    // Site orchestration
    // -------------------------------------------------------------------------

    private function buildSite(string $key, array $site): void
    {
        $sourceDir = '/app/' . $site['source'];
        $outputDir = '/app/' . $site['output'];

        if (!is_dir($sourceDir)) {
            echo "[{$key}] Skipping: source not found ({$sourceDir})\n";
            return;
        }

        echo "[{$key}] Building...\n";

        // Pass 1 — parse every Markdown file, build the Page collection.
        $pages = $this->collectPages($sourceDir, $outputDir, $site);

        // Compute posts before the render pass so templates can read site.has_posts.
        $posts = array_values(array_filter($pages, fn(Page $p) => $p->isPost()));
        usort($posts, fn(Page $a, Page $b) => $b->date() <=> $a->date());
        $site['has_posts'] = !empty($posts);

        // Pass 2 — render each page to HTML and write it to disk.
        foreach ($pages as $page) {
            $this->renderPage($page, $site);
        }

        // Derived outputs — depend on the full page collection being known.
        if (!empty($posts)) {
            $this->generatePostsIndex($posts, $outputDir, $site);
            $this->generateRss($posts, $outputDir, $site);
        }

        $this->generateSitemap($pages, $outputDir, $site);
        $this->copyAssets($outputDir, $site);
        $this->copyRootFiles($site);

        echo "[{$key}] " . count($pages) . " page(s), " . count($posts) . " post(s) built.\n";
    }

    // -------------------------------------------------------------------------
    // Pass 1 — collect
    // -------------------------------------------------------------------------

    /** @return Page[] */
    private function collectPages(string $sourceDir, string $outputDir, array $site): array
    {
        $pages   = [];
        $baseUrl = rtrim($site['base_url'], '/');

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            if ($file->getExtension() !== 'md') {
                continue;
            }

            $raw    = file_get_contents($file->getPathname());
            $parsed = $this->fmParser->parse($raw);

            $outputPath = $this->resolveOutputPath(
                $file->getPathname(),
                $sourceDir,
                $outputDir,
                $parsed['front_matter']
            );

            $relative = substr($outputPath, strlen($outputDir) + 1);

            $pages[] = new Page(
                sourcePath:  $file->getPathname(),
                frontMatter: $parsed['front_matter'],
                body:        $parsed['body'],
                outputPath:  $outputPath,
                url:         $baseUrl . '/' . $relative,
            );
        }

        return $pages;
    }

    private function resolveOutputPath(
        string $sourcePath,
        string $sourceDir,
        string $outputDir,
        array $frontMatter,
    ): string {
        if (!empty($frontMatter['url'])) {
            return $outputDir . '/' . ltrim($frontMatter['url'], '/');
        }

        $relative = substr($sourcePath, strlen($sourceDir) + 1);
        $relative = preg_replace('/\.md$/', '.html', $relative);

        return $outputDir . '/' . $relative;
    }

    // -------------------------------------------------------------------------
    // Pass 2 — render
    // -------------------------------------------------------------------------

    private function renderPage(Page $page, array $site): void
    {
        $html   = $this->markdown->convert($page->body)->getContent();
        $output = $this->renderer->render($html, $page->frontMatter, $site);

        $this->writeFile($page->outputPath, $output);
        echo '  ' . str_replace('/app/', '', $page->outputPath) . "\n";
    }

    // -------------------------------------------------------------------------
    // Derived outputs
    // -------------------------------------------------------------------------

    /** @param Page[] $posts Already sorted newest-first. */
    private function generatePostsIndex(array $posts, string $outputDir, array $site): void
    {
        $perPage       = max(1, (int)($site['posts_per_page'] ?? 10));
        $chunks        = array_chunk($posts, $perPage);
        $totalPages    = max(1, count($chunks));
        $baseUrl       = rtrim($site['base_url'], '/');
        $postsHomepage = !empty($site['posts_homepage']);

        foreach ($chunks as $i => $chunk) {
            $page    = $i + 1;
            $outFile = $page === 1 ? 'posts.html' : "posts-{$page}.html";

            $prevUrl = match(true) {
                $page === 1 => null,
                // When posts_homepage is set, page 2's "← Newer" links to / not /posts.html.
                $page === 2 => $baseUrl . ($postsHomepage ? '/' : '/posts.html'),
                default     => $baseUrl . '/posts-' . ($page - 1) . '.html',
            };
            $nextUrl = $page < $totalPages
                ? $baseUrl . '/posts-' . ($page + 1) . '.html'
                : null;

            $postData = array_map(fn(Page $p) => [
                'title'       => $p->title(),
                'url'         => $p->url,
                'date'        => $p->date(),
                'description' => $p->frontMatter['description'] ?? $p->frontMatter['summary'] ?? '',
            ], $chunk);

            $extra = [
                'posts'        => $postData,
                'current_page' => $page,
                'total_pages'  => $totalPages,
                'prev_url'     => $prevUrl,
                'next_url'     => $nextUrl,
            ];

            $html    = $this->renderer->render('', ['title' => 'Posts', 'layout' => 'posts-index'], $site, $extra);
            $outPath = $outputDir . '/' . $outFile;

            $this->writeFile($outPath, $html);
            echo '  ' . str_replace('/app/', '', $outPath) . "\n";

            // When posts_homepage is set, also write page 1 to index.html so that
            // the site root (/) serves the posts index directly.
            if ($postsHomepage && $page === 1) {
                $indexPath = $outputDir . '/index.html';
                $this->writeFile($indexPath, $html);
                echo '  ' . str_replace('/app/', '', $indexPath) . " (homepage)\n";
            }
        }
    }

    /** @param Page[] $posts Already sorted newest-first. */
    private function generateRss(array $posts, string $outputDir, array $site): void
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $rss = $doc->createElement('rss');
        $rss->setAttribute('version', '2.0');
        $doc->appendChild($rss);

        $channel = $doc->createElement('channel');
        $rss->appendChild($channel);

        $channel->appendChild($this->xmlEl($doc, 'title',       $site['title']       ?? $site['base_url']));
        $channel->appendChild($this->xmlEl($doc, 'link',        $site['base_url']));
        $channel->appendChild($this->xmlEl($doc, 'description', $site['description'] ?? $site['title'] ?? $site['base_url']));
        $channel->appendChild($this->xmlEl($doc, 'language',    $site['language']    ?? 'en'));

        foreach ($posts as $post) {
            $item = $doc->createElement('item');
            $item->appendChild($this->xmlEl($doc, 'title', $post->title()));
            $item->appendChild($this->xmlEl($doc, 'link',  $post->url));
            $item->appendChild($this->xmlEl($doc, 'guid',  $post->url));

            if ($date = $post->date()) {
                $item->appendChild($this->xmlEl($doc, 'pubDate', $date->format('D, d M Y H:i:s O')));
            }

            if ($post->body !== '') {
                $item->appendChild($this->xmlEl($doc, 'description', $this->makeExcerpt($post->body)));
            }

            $channel->appendChild($item);
        }

        $outPath = $outputDir . '/feed.xml';
        $this->writeFile($outPath, $doc->saveXML());
        echo '  ' . str_replace('/app/', '', $outPath) . "\n";
    }

    /** @param Page[] $pages All pages for the site. */
    private function generateSitemap(array $pages, string $outputDir, array $site): void
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $urlset = $doc->createElement('urlset');
        $urlset->setAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $doc->appendChild($urlset);

        foreach ($pages as $page) {
            $urlEl = $doc->createElement('url');
            $urlEl->appendChild($this->xmlEl($doc, 'loc', $page->url));

            if ($date = $page->date()) {
                $urlEl->appendChild($this->xmlEl($doc, 'lastmod', $date->format('Y-m-d')));
            }

            $urlset->appendChild($urlEl);
        }

        $outPath = $outputDir . '/sitemap.xml';
        $this->writeFile($outPath, $doc->saveXML());
        echo '  ' . str_replace('/app/', '', $outPath) . "\n";
    }

    /**
     * Copies assets into the destination directory.
     *
     * Source: `assets_source` from site config (relative to project root); falls
     * back to the global $assetsDir when absent.
     *
     * Destination: `assets_output` from site config (domain-level shared dir);
     * falls back to $outputDir (site-level).
     *
     * Example: site-a/en and site-a/es both set
     *   assets_source: assets/site-a
     *   assets_output: output/site-a
     * so the CSS lives once at output/site-a/css/ instead of being duplicated,
     * and site-b assets are isolated in assets/site-b/.
     */
    private function copyAssets(string $outputDir, array $site): void
    {
        $sourceDir = isset($site['assets_source'])
            ? '/app/' . $site['assets_source']
            : $this->assetsDir;

        if (!is_dir($sourceDir)) {
            return;
        }

        $destDir = isset($site['assets_output'])
            ? '/app/' . $site['assets_output']
            : $outputDir;

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $count = 0;
        foreach ($it as $file) {
            $relative = substr($file->getPathname(), strlen($sourceDir) + 1);
            $dest     = $destDir . '/' . $relative;

            if (!is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0755, true);
            }

            copy($file->getPathname(), $dest);
            $count++;
        }

        if ($count > 0) {
            echo '  ' . $count . ' asset(s) → ' . str_replace('/app/', '', $destDir) . "\n";
        }
    }

    /**
     * Copies files from `root_source` directly into `assets_output` (or the
     * site output dir). Used for domain-level files that sit above the site's
     * own subdirectory — e.g. output/my-domain/index.html.
     */
    private function copyRootFiles(array $site): void
    {
        if (!isset($site['root_source'])) {
            return;
        }

        $sourceDir = '/app/' . $site['root_source'];
        if (!is_dir($sourceDir)) {
            return;
        }

        $destDir = isset($site['assets_output'])
            ? '/app/' . $site['assets_output']
            : '/app/' . $site['output'];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($it as $file) {
            $relative = substr($file->getPathname(), strlen($sourceDir) + 1);
            $dest     = $destDir . '/' . $relative;

            if (!is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0755, true);
            }

            copy($file->getPathname(), $dest);
        }

        echo '  root_source → ' . str_replace('/app/', '', $destDir) . "\n";
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function writeFile(string $path, string $content): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $content);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($it as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        // rmdir may fail silently on Docker volume mount points — that is expected.
        @rmdir($dir);
    }

    private function xmlEl(\DOMDocument $doc, string $name, string $value): \DOMElement
    {
        $el = $doc->createElement($name);
        $el->appendChild($doc->createTextNode($value));

        return $el;
    }

    /**
     * Renders Markdown to HTML, strips tags, normalises whitespace,
     * and returns a plain-text excerpt of at most 300 characters.
     */
    private function makeExcerpt(string $markdownBody): string
    {
        $html = $this->markdown->convert($markdownBody)->getContent();
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', trim($text));

        if (mb_strlen($text) <= 300) {
            return $text;
        }

        return mb_substr($text, 0, 300) . '…';
    }

    private function error(string $message): void
    {
        fwrite(STDERR, "ERROR: {$message}\n");
    }
}

<?php

declare(strict_types=1);

namespace Phile;

use Twig\Environment;

class LayoutRenderer
{
    public function __construct(
        private readonly Environment $twig,
        private readonly FrontMatterParser $parser,
        private readonly string $layoutsDir,
    ) {}

    /**
     * Renders $content through the layout chain declared in $frontMatter['layout'].
     *
     * Chain example:
     *   content front matter has layout: post
     *   post.html.twig front matter has layout: default
     *   default.html.twig has no layout key  →  chain terminates
     *
     * Returns the content unchanged when no layout is declared.
     */
    /**
     * @param array $extra Extra variables passed to every template in the chain.
     *                     Used by generated pages (e.g. posts index) that need
     *                     data beyond the standard content/page/site triple.
     */
    public function render(string $content, array $frontMatter, array $site, array $extra = []): string
    {
        $layoutName = $frontMatter['layout'] ?? null;

        if ($layoutName === null) {
            return $content;
        }

        return $this->renderChain($layoutName, $content, $frontMatter, $site, $extra);
    }

    private function renderChain(
        string $name,
        string $content,
        array  $pageFrontMatter,
        array  $site,
        array  $extra = [],
    ): string {
        $layoutPath = $this->layoutsDir . '/' . $name . '.html.twig';

        if (!file_exists($layoutPath)) {
            throw new \RuntimeException("Layout not found: {$name} (looked in {$layoutPath})");
        }

        $parsed            = $this->parser->parse(file_get_contents($layoutPath));
        $layoutFrontMatter = $parsed['front_matter'];
        $templateSource    = $parsed['body'];

        // createTemplate() compiles the stripped source as a Twig template.
        // The FilesystemLoader on the environment still resolves {% include %} etc.
        // $extra is spread last so callers cannot accidentally override core variables.
        $rendered = $this->twig->createTemplate($templateSource)->render([
            ...$extra,
            'content' => $content,
            'page'    => $pageFrontMatter,
            'site'    => $site,
        ]);

        if (!empty($layoutFrontMatter['layout'])) {
            return $this->renderChain($layoutFrontMatter['layout'], $rendered, $pageFrontMatter, $site, $extra);
        }

        return $rendered;
    }
}

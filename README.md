# Phile

A minimal PHP static site builder. Reads Markdown files with YAML front matter,
renders them through a Twig layout chain, and writes static HTML.

Everything runs inside Docker. No PHP or Composer needed on the host.

## Features

- Multiple sites from a single config
- Nestable Twig layouts (Jekyll-style)
- YAML front matter
- Posts index, RSS feed, and sitemap generated automatically
- Watch mode (rebuilds on file change)
- Paginated posts index
- Per-site asset directories
- Front matter migration tool for Hugo/Middleman content
- Styled with [Simple.css](https://simplecss.org) out of the box

## Requirements

- Docker
- Docker Compose

## Quick start

```bash
# Copy the example config and edit it
cp config/sites.yaml.example config/sites.yaml

# Build the Docker image
docker compose build

# Build all sites
docker compose run --rm builder build

# Preview locally at http://localhost:8080
docker compose --profile preview up
```

## Commands

| Command | Description |
|---------|-------------|
| `docker compose run --rm builder build` | Build all sites |
| `docker compose run --rm builder build <site-key>` | Build one site |
| `docker compose run --rm builder clean` | Remove all output files |
| `docker compose run --rm builder watch` | Watch for changes and rebuild |
| `docker compose run --rm builder watch <site-key>` | Watch one site |
| `docker compose run --rm builder migrate` | Dry-run: show front matter migrations |
| `docker compose run --rm builder migrate --write` | Apply front matter migrations |

## Configuration

Copy `config/sites.yaml.example` to `config/sites.yaml` and define your sites.

Each site entry supports:

| Key | Required | Description |
|-----|----------|-------------|
| `title` | yes | Site title (used in RSS) |
| `description` | no | Site description (used in RSS) |
| `source` | yes | Content directory (relative to project root) |
| `output` | yes | Output directory |
| `base_url` | yes | Full base URL including scheme |
| `assets_source` | no | Asset source dir; defaults to `assets/` |
| `assets_output` | no | Asset output dir; defaults to `output/` |
| `assets_url` | no | Base URL for assets; defaults to `base_url` |
| `language` | no | Site language for HTML `lang` attribute |
| `layout` | no | Default layout name; defaults to `default` |
| `posts_per_page` | no | Posts per index page; defaults to 10 |
| `posts_homepage` | no | If true, renders posts index as the homepage |

## Content

Add Markdown files to your site's `source` directory. Any file with a `date:` in
its front matter is treated as a post and included in the index, RSS, and sitemap.

```markdown
---
title: My Post
date: 2024-06-01
layout: post
url: /posts/my-post.html
description: A short description.
---

Post content here.
```

## Layouts

Layouts live in `layouts/`. A layout can declare its own parent layout in front matter:

```
layouts/
  default.html.twig   ← root layout (full HTML document)
  post.html.twig      ← declares layout: default
  posts-index.html.twig
```

Content declares `layout: post`; Phile resolves the full chain at build time.

## License

MIT

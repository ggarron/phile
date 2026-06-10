#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Phile\Builder;
use Phile\MiddlemanImporter;
use Phile\Migrator;
use Symfony\Component\Yaml\Yaml;

$command = $argv[1] ?? '--help';
$siteKey = $argv[2] ?? null;

match ($command) {
    'build'   => (new Builder())->build($siteKey),
    'clean'   => (new Builder())->clean(),
    'watch'   => (new Builder())->watch($siteKey),
    'migrate' => (static function () use ($argv): void {
        $args    = array_slice($argv, 2);
        $write   = in_array('--write', $args, true);
        $nonFlag = array_values(array_filter($args, fn($a) => $a !== '--write'));
        $siteKey = $nonFlag[0] ?? null;
        (new Migrator(write: $write))->migrate($siteKey);
    })(),
    'import' => (static function () use ($argv): void {
        $args       = array_slice($argv, 2);
        $write      = in_array('--write', $args, true);
        $force      = in_array('--force', $args, true);
        $nonFlag    = array_values(array_filter($args, fn($a) => !in_array($a, ['--write', '--force'], true)));
        $siteKey    = $nonFlag[0] ?? null;
        $sourcePath = $nonFlag[1] ?? null;

        if (!$siteKey || !$sourcePath) {
            fwrite(STDERR, "Usage: import <site-key> <source-path> [--write] [--force]\n");
            exit(1);
        }

        $config = Yaml::parseFile('/app/config/sites.yaml');
        $sites  = $config['sites'] ?? [];

        if (!isset($sites[$siteKey])) {
            $known = implode(', ', array_keys($sites));
            fwrite(STDERR, "ERROR: Unknown site key \"{$siteKey}\". Known: {$known}\n");
            exit(1);
        }

        $targetDir = '/app/' . $sites[$siteKey]['source'];
        echo "Importing {$siteKey}: {$sourcePath} → {$sites[$siteKey]['source']}\n\n";

        (new MiddlemanImporter($sourcePath, $targetDir, $write, $force))->import();
    })(),
    default => print implode("\n", [
        'Phile — Static Site Builder',
        '',
        'Usage:',
        '  docker compose run builder build                       Build all sites',
        '  docker compose run builder build <site-key>            Build one site',
        '  docker compose run builder clean                       Remove all output files',
        '  docker compose run builder watch                       Watch for changes and rebuild',
        '  docker compose run builder watch <site-key>            Watch one site',
        '  docker compose run builder migrate                     Dry-run: show what migrate would change',
        '  docker compose run builder migrate <site-key>          Dry-run for one site',
        '  docker compose run builder migrate --write             Apply migrations to all sites',
        '  docker compose run builder migrate <site-key> --write  Apply migrations to one site',
        '  docker compose run builder import <site-key> <src>    Dry-run: show what import would write',
        '  docker compose run builder import <site-key> <src> --write   Apply import',
        '  docker compose run builder import <site-key> <src> --write --force  Overwrite existing files',
        '',
        'Available site keys are defined in config/sites.yaml.',
        '',
    ]),
};

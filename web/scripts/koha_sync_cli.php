#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Next-Gen AI OPAC — Koha Auto-Sync CLI Runner
 *
 * Strictly CLI-only. Intended to be invoked by cron (`scripts/cron-koha-sync.sh`)
 * or manually by server administrators.
 *
 * Usage:
 *   php web/scripts/koha_sync_cli.php [--force] [--dry-run] [--mode=koha_rest|oai_pmh] [--since=YYYY-MM-DD]
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'success' => false,
        'error' => 'Forbidden: This script can only be executed from CLI.',
    ], JSON_UNESCAPED_UNICODE);
    exit(1);
}

$autoloadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (!is_file($autoloadPath)) {
    fwrite(STDERR, json_encode([
        'status' => 'failed',
        'error' => 'Composer autoloader not found at ' . $autoloadPath,
    ]) . PHP_EOL);
    exit(1);
}

require_once $autoloadPath;

use App\Config\Database;
use App\Config\Env;
use App\Repositories\KohaSyncRepository;
use App\Services\AiClientService;
use App\Services\KohaSyncService;

Env::load();
date_default_timezone_set(Env::getString('APP_TIMEZONE', 'Asia/Bangkok'));

$opts = getopt('', ['force', 'dry-run', 'mode:', 'since:']);
$force = is_array($opts) && array_key_exists('force', $opts);
$dryRun = is_array($opts) && array_key_exists('dry-run', $opts);
$modeOpt = is_array($opts) && is_string($opts['mode'] ?? null) ? trim($opts['mode']) : null;
$sinceOpt = is_array($opts) && is_string($opts['since'] ?? null) ? trim($opts['since']) : null;

if ($modeOpt !== null && !in_array(strtolower($modeOpt), ['koha_rest', 'oai_pmh'], true)) {
    echo json_encode([
        'status' => 'failed',
        'error' => 'Invalid --mode value. Expected "koha_rest" or "oai_pmh".',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(1);
}

try {
    $pdo = Database::getConnection();
    $repository = new KohaSyncRepository($pdo);
    $aiClient = new AiClientService();
    $service = new KohaSyncService($repository, $aiClient);

    $settings = $repository->getSettings();
    $syncEnabled = ($settings['sync_enabled'] ?? '0') === '1';

    if (!$syncEnabled && !$force) {
        echo json_encode([
            'status' => 'skipped',
            'reason' => 'Koha Auto-Sync is disabled in settings (pass --force to override).',
            'sync_enabled' => false,
            'timestamp' => date('c'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }

    $result = $service->runSync([
        'mode' => $modeOpt !== null ? strtolower($modeOpt) : null,
        'trigger_type' => 'scheduled',
        'triggered_by' => null,
        'since' => $sinceOpt,
        'dry_run' => $dryRun,
    ]);

    echo json_encode([
        'status' => $result['ok'] ? 'completed' : 'failed',
        'dry_run' => $dryRun,
        'forced' => $force,
        'run' => $result['run'],
        'error' => $result['error'],
        'timestamp' => date('c'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

    exit($result['ok'] ? 0 : 1);
} catch (Throwable $e) {
    echo json_encode([
        'status' => 'failed',
        'error' => $e->getMessage(),
        'timestamp' => date('c'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(1);
}

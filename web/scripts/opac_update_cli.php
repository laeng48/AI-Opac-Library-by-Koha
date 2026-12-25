#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Next-Gen AI OPAC — System Updater & DB Migration CLI
 *
 * Strictly CLI-only. Use on servers where web user (`www-data`) does not have
 * write permissions to the application directory.
 *
 * Usage:
 *   php web/scripts/opac_update_cli.php --check
 *   php web/scripts/opac_update_cli.php --migrate-only
 *   php web/scripts/opac_update_cli.php --apply [--allow-dirty]
 *   php web/scripts/opac_update_cli.php --rollback
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'CLI only.']);
    exit(1);
}

$autoloadPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (!is_file($autoloadPath)) {
    fwrite(STDERR, "Composer autoloader not found.\n");
    exit(1);
}
require_once $autoloadPath;

use App\Config\Database;
use App\Config\Env;
use App\Services\MigrationService;
use App\Services\SystemUpdateService;

Env::load();
date_default_timezone_set(Env::getString('APP_TIMEZONE', 'Asia/Bangkok'));

$opts = getopt('', ['check', 'migrate-only', 'apply', 'rollback', 'allow-dirty']);
$doApply = is_array($opts) && array_key_exists('apply', $opts);
$doMigrate = is_array($opts) && array_key_exists('migrate-only', $opts);
$doRollback = is_array($opts) && array_key_exists('rollback', $opts);
$allowDirty = is_array($opts) && array_key_exists('allow-dirty', $opts);

try {
    $pdo = Database::getConnection();
    $migrationService = new MigrationService($pdo);
    $updater = new SystemUpdateService($pdo, $migrationService);

    if ($doRollback) {
        $res = $updater->rollbackLastUpdate(null);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit($res['ok'] ? 0 : 1);
    }

    if ($doMigrate) {
        $ver = $updater->getCurrentVersionInfo()['version'];
        $res = $migrationService->runPending($ver);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit($res['ok'] ? 0 : 1);
    }

    if ($doApply) {
        $res = $updater->applyUpdate(null, $allowDirty);
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit($res['ok'] ? 0 : 1);
    }

    // Default: --check
    $status = $updater->checkForUpdates(true);
    echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE) . PHP_EOL);
    exit(1);
}

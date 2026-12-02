<?php
/**
 * Disables linked Chromebooks in Google when they're checked in, and re-enables them when
 * they're checked out.
 *
 * Run by the kiosk worker (scripts/kiosk_worker.sh) about a second after each check-in,
 * check-out or admin change, and every 5 minutes to retry anything that failed. It only
 * contacts Google when something needs changing, and only prints a line when it did something.
 *
 * Usage: php bin/sync_device_locks.php
 */

// This file sits inside the repo; never run it from a browser
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $pdo = Database::connect(DB_FILE);
    $sync = new DeviceLockSync(new DeviceRepository($pdo), new DeviceLockRepository($pdo), new SettingsRepository($pdo), SERVICE_ACCOUNT_KEY_FILE, PRIVATE_DIR);
    $result = $sync->run(time());
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Device lock error: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($result !== null) {
    echo '[' . date('Y-m-d H:i:s') . "] Device locks: $result\n";
}

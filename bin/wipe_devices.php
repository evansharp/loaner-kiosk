<?php
/**
 * Resets (wipes the user data of) linked Chromebooks 5 minutes after they're checked in.
 *
 * Run every minute by the kiosk worker (scripts/kiosk_worker.sh). It sends resets that are
 * due and checks on ones already sent. It only contacts Google when there are some, and only
 * prints a line when there's something to report.
 *
 * Usage: php bin/wipe_devices.php
 */

// This file sits inside the repo; never run it from a browser
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

try {
    $pdo = Database::connect(DB_FILE);
    $sync = new DeviceWipeSync(new DeviceRepository($pdo), new DeviceWipeRepository($pdo), new SettingsRepository($pdo), SERVICE_ACCOUNT_KEY_FILE, PRIVATE_DIR);
    $result = $sync->run(time());
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Device reset error: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($result !== null) {
    echo '[' . date('Y-m-d H:i:s') . "] Device resets: $result\n";
}

<?php

/**
 * Keeps linked Chromebooks disabled in Google unless they're checked out.
 *
 * Nothing waits for Google during a scan. Check-ins, check-outs and admin changes call
 * request(), and the kiosk worker then runs bin/sync_device_locks.php within about a second
 * (and every 5 minutes, to retry). run() compares how each Chromebook should be with what
 * Google last confirmed, and changes only those that differ, so it's safe to run at any time.
 *
 * When lockout is off or a Chromebook is unlinked, any lock the kiosk placed is removed.
 * Chromebooks the kiosk has never tried to lock are never re-enabled.
 */
class DeviceLockSync
{
    const REQUEST_FILE = 'device_lock_requested'; // Also in scripts/kiosk_worker.sh
    const MUTEX_FILE = 'device_lock.mutex';

    /** @var DeviceRepository */
    private $devices;

    /** @var DeviceLockRepository */
    private $locks;

    /** @var SettingsRepository */
    private $settings;

    /** @var string */
    private $keyFile;

    /** @var string */
    private $workDir;

    /** @var JobStatus */
    private $status;

    /**
     * @param string $workDir Private folder for the request and mutex files
     */
    public function __construct(DeviceRepository $devices, DeviceLockRepository $locks, SettingsRepository $settings, string $keyFile, string $workDir)
    {
        $this->devices = $devices;
        $this->locks = $locks;
        $this->settings = $settings;
        $this->keyFile = $keyFile;
        $this->workDir = $workDir;
        $this->status = new JobStatus($settings, 'lockout');
    }

    /**
     * Asks the kiosk worker to run this soon. Never fails: if the request can't be
     * written, the change is made by the next 5-minute run instead.
     */
    public function request(): void
    {
        @touch($this->workDir . '/' . self::REQUEST_FILE);
    }

    /**
     * Whether this device gets locked and unlocked by the kiosk.
     */
    public function controls(string $assetNumber): bool
    {
        if (!LockoutSettings::load($this->settings)->enabled) {
            return false;
        }
        $device = $this->devices->findKnown($assetNumber);
        return $device !== null && $device['google_device_id'] !== null;
    }

    /**
     * Every linked Chromebook, plus unlinked ones the kiosk may still need to unlock.
     *
     * @return array[] ['google_device_id', 'asset_number' (null if unlinked), 'state', 'wanted', 'error'];
     *                 state and wanted are DeviceLockRepository constants (wanted is never UNKNOWN)
     */
    public function statuses(): array
    {
        $enabled = LockoutSettings::load($this->settings)->enabled;

        $statuses = [];
        foreach ($this->devices->known() as $device) {
            if ($device['google_device_id'] !== null) {
                $statuses[$device['google_device_id']] = [
                    'google_device_id' => $device['google_device_id'],
                    'asset_number' => $device['asset_number'],
                    'state' => DeviceLockRepository::UNLOCKED,
                    'wanted' => $enabled && !$device['checked_out'] ? DeviceLockRepository::LOCKED : DeviceLockRepository::UNLOCKED,
                    'error' => null,
                ];
            }
        }

        foreach ($this->locks->all() as $lock) {
            $id = $lock['google_device_id'];
            if (!isset($statuses[$id])) {
                $statuses[$id] = ['google_device_id' => $id, 'asset_number' => null, 'wanted' => DeviceLockRepository::UNLOCKED];
            }
            $statuses[$id]['state'] = $lock['state'];
            $statuses[$id]['error'] = $lock['error'];
        }

        return array_values($statuses);
    }

    /**
     * Makes any changes needed. Runs one at a time (waiting for any other run to finish),
     * so an older change can't reach Google after a newer one.
     *
     * @return string|null What happened, or null if there was nothing to change
     */
    public function run(int $now): ?string
    {
        $mutex = @fopen($this->workDir . '/' . self::MUTEX_FILE, 'c');
        if (!$mutex || !flock($mutex, LOCK_EX)) {
            return $this->status->record($now, "Not updated: couldn't open " . self::MUTEX_FILE . ' in the private folder.', false);
        }

        try {
            return $this->applyChanges($now);
        } finally {
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    public function lastResult(): ?array
    {
        return $this->status->last();
    }

    private function applyChanges(int $now): ?string
    {
        $client = null;
        $attempted = []; // "wanted:id" => true; each change is tried once per run
        $changed = [DeviceLockRepository::LOCKED => 0, DeviceLockRepository::UNLOCKED => 0];
        $failures = [];
        $stopped = null;
        $batchSize = ChromeDeviceClient::MAX_BATCH;

        // Checked again before every request, in case of a check-in or check-out meanwhile
        while ($batch = $this->nextBatch($attempted, $batchSize)) {
            $wanted = $batch[0]['wanted'];
            try {
                if ($client === null) {
                    $client = ChromeDeviceClient::connect($this->keyFile, DirectorySettings::load($this->settings)->customerId);
                }
                $errors = $this->change($client, $batch);
            } catch (InvalidArgumentException | RuntimeException $e) {
                $badRequest = in_array($e->getCode(), [400, 404], true);
                if ($badRequest && $client !== null && count($batch) > 1) {
                    // One bad device ID may have failed the whole request: go one at a time
                    $batchSize = 1;
                    continue;
                }
                if (!$badRequest || $client === null) {
                    $stopped = rtrim($e->getMessage(), '.') . '.' . ChromeDeviceClient::hint($e->getCode());
                    break; // Would fail for every device
                }
                $errors = [$batch[0]['google_device_id'] => $e->getMessage()];
            }

            $changed[$wanted] += count($batch) - count($errors);
            foreach ($batch as $device) {
                $id = $device['google_device_id'];
                $attempted["$wanted:$id"] = true;
                if (isset($errors[$id])) {
                    $name = $device['asset_number'] !== null ? '#' . $device['asset_number'] : "unlinked device $id";
                    $failures[] = "$name (" . ($wanted === DeviceLockRepository::LOCKED ? 'lock' : 'unlock') . "): {$errors[$id]}";
                }
            }
        }

        $this->tidy();

        $parts = [];
        foreach ([DeviceLockRepository::UNLOCKED => 'Unlocked', DeviceLockRepository::LOCKED => 'Locked'] as $state => $verb) {
            if ($changed[$state] > 0) {
                $parts[] = "$verb {$changed[$state]} " . ($changed[$state] === 1 ? 'Chromebook.' : 'Chromebooks.');
            }
        }
        if ($failures) {
            $parts[] = 'Failed, will retry: ' . implode('; ', $failures);
        }
        if ($stopped !== null) {
            $parts[] = "Stopped, will retry: $stopped";
        }
        return $parts ? $this->status->record($now, implode(' ', $parts), !$failures && $stopped === null) : null;
    }

    /**
     * The next Chromebooks needing the same change. Unlocks go first: someone is waiting.
     *
     * @return array[] Entries from statuses(); empty when done
     */
    private function nextBatch(array $attempted, int $size): array
    {
        $pending = [DeviceLockRepository::UNLOCKED => [], DeviceLockRepository::LOCKED => []];
        foreach ($this->statuses() as $device) {
            if ($device['state'] !== $device['wanted'] && !isset($attempted["{$device['wanted']}:{$device['google_device_id']}"])) {
                $pending[$device['wanted']][] = $device;
            }
        }
        return array_slice($pending[DeviceLockRepository::UNLOCKED] ?: $pending[DeviceLockRepository::LOCKED], 0, $size);
    }

    /**
     * Makes one request and saves each Chromebook's outcome.
     *
     * @param array[] $batch Entries from statuses(), all wanting the same state
     * @return array<string, string> device ID => error, for those that failed
     * @throws RuntimeException if the whole request failed
     */
    private function change(ChromeDeviceClient $client, array $batch): array
    {
        $wanted = $batch[0]['wanted'];

        // Saved first: if this run is cut off, the change may still have been made
        foreach ($batch as $device) {
            $this->locks->save($device['google_device_id'], DeviceLockRepository::UNKNOWN, $device['error']);
        }

        try {
            $errors = $client->changeStatus(
                array_column($batch, 'google_device_id'),
                $wanted === DeviceLockRepository::LOCKED ? ChromeDeviceClient::DISABLE : ChromeDeviceClient::REENABLE
            );
        } catch (RuntimeException $e) {
            $rejected = in_array($e->getCode(), ChromeDeviceClient::REJECTED, true);
            foreach ($batch as $device) {
                $this->locks->save($device['google_device_id'], $rejected ? $device['state'] : DeviceLockRepository::UNKNOWN, $e->getMessage());
            }
            throw $e;
        }

        foreach ($batch as $device) {
            $id = $device['google_device_id'];
            if (isset($errors[$id]) && $this->isAlready($client, $id, $wanted, $errors[$id])) {
                unset($errors[$id]);
            }
            $this->locks->save($id, isset($errors[$id]) ? DeviceLockRepository::UNKNOWN : $wanted, $errors[$id] ?? null);
        }
        return $errors;
    }

    /**
     * Whether a Chromebook whose change failed is in the wanted state anyway (e.g. it was
     * already disabled in the Admin console, or an earlier request that timed out worked).
     *
     * @param string $error Google's status is added to this if it isn't
     */
    private function isAlready(ChromeDeviceClient $client, string $googleDeviceId, string $wanted, string &$error): bool
    {
        try {
            $status = $client->status($googleDeviceId);
        } catch (RuntimeException $e) {
            return false; // Report the original error
        }

        // A deprovisioned Chromebook has no lock left to remove
        $matches = $wanted === DeviceLockRepository::LOCKED ? ['DISABLED'] : ['ACTIVE', 'DEPROVISIONED'];
        if (in_array($status, $matches, true)) {
            return true;
        }
        $error = rtrim($error, '.') . ". Its status in Google is $status.";
        return false;
    }

    /**
     * Forgets unlinked Chromebooks once they're unlocked, and clears errors that no longer matter.
     */
    private function tidy(): void
    {
        foreach ($this->statuses() as $device) {
            if ($device['state'] !== $device['wanted']) {
                continue;
            }
            if ($device['asset_number'] === null) {
                $this->locks->delete($device['google_device_id']);
            } elseif ($device['error'] !== null) {
                $this->locks->save($device['google_device_id'], $device['state']);
            }
        }
    }
}

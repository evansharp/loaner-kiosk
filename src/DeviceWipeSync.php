<?php

/**
 * Resets linked Chromebooks (wipes their user data, keeping them enrolled) DELAY seconds
 * after they're checked in at the kiosk. The kiosk worker runs bin/wipe_devices.php every minute.
 *
 * A wipe can't be undone, and once sent it can't be taken back: if the Chromebook is offline,
 * Google may deliver it later, even during the next loan. So:
 * - Only kiosk check-ins schedule one, and checking the device out again cancels it.
 * - Just before sending, the device must still be checked in and linked to the same Chromebook.
 * - It's only retried if it definitely wasn't sent.
 */
class DeviceWipeSync
{
    const DELAY = 5 * 60;
    const RETRY_INTERVAL = 5 * 60;
    const MUTEX_FILE = 'device_wipe.mutex';

    /** @var DeviceRepository */
    private $devices;

    /** @var DeviceWipeRepository */
    private $wipes;

    /** @var SettingsRepository */
    private $settings;

    /** @var string */
    private $keyFile;

    /** @var string */
    private $workDir;

    /** @var JobStatus */
    private $status;

    /**
     * @param string $workDir Private folder for the mutex file
     */
    public function __construct(DeviceRepository $devices, DeviceWipeRepository $wipes, SettingsRepository $settings, string $keyFile, string $workDir)
    {
        $this->devices = $devices;
        $this->wipes = $wipes;
        $this->settings = $settings;
        $this->keyFile = $keyFile;
        $this->workDir = $workDir;
        $this->status = new JobStatus($settings, 'wipe');
    }

    /**
     * Call after a kiosk check-in.
     */
    public function checkedIn(string $assetNumber, int $now): void
    {
        if (!LockoutSettings::load($this->settings)->wipeEnabled) {
            return;
        }
        $device = $this->devices->findKnown($assetNumber);
        if ($device !== null && $device['google_device_id'] !== null) {
            $this->wipes->cancelScheduled($device['asset_number']);
            $this->wipes->schedule($device['asset_number'], $device['google_device_id'], $now + self::DELAY);
        }
    }

    /**
     * Call after a kiosk check-out. Cancels a reset that hasn't been sent.
     *
     * @return bool Whether an earlier reset may still happen during this loan
     */
    public function checkedOut(string $assetNumber): bool
    {
        $device = $this->devices->findKnown($assetNumber);
        if ($device === null) {
            return false;
        }
        $this->wipes->cancelScheduled($device['asset_number']);
        return $device['google_device_id'] !== null && $this->wipes->mayBeWaiting($device['google_device_id']);
    }

    /**
     * Cancels every reset that hasn't been sent (when resets are turned off).
     */
    public function cancelAll(): void
    {
        $this->wipes->cancelScheduled();
    }

    /**
     * Sends resets that are due, and checks on those already sent. Does nothing if another
     * run is in progress.
     *
     * @return string|null What happened, or null if there's nothing to report
     */
    public function run(int $now): ?string
    {
        $mutex = @fopen($this->workDir . '/' . self::MUTEX_FILE, 'c');
        if (!$mutex) {
            return $this->status->record($now, "Not run: couldn't open " . self::MUTEX_FILE . ' in the private folder.', false);
        }
        if (!flock($mutex, LOCK_EX | LOCK_NB)) {
            fclose($mutex);
            return null;
        }

        try {
            return $this->process($now);
        } finally {
            flock($mutex, LOCK_UN);
            fclose($mutex);
        }
    }

    public function lastResult(): ?array
    {
        return $this->status->last();
    }

    private function process(int $now): ?string
    {
        $messages = [];
        $ok = true;

        // No other run is in progress, so these are from one that was cut off while sending
        foreach ($this->wipes->inState(DeviceWipeRepository::SENDING) as $wipe) {
            $this->wipes->update((int)$wipe['id'], DeviceWipeRepository::UNKNOWN, 'Interrupted while sending, so it may have been sent. Not retried.');
            $messages[] = "#{$wipe['asset_number']}: interrupted while sending the reset. Not retried.";
            $ok = false;
        }

        if (!LockoutSettings::load($this->settings)->wipeEnabled) {
            $this->cancelAll();
        }
        $due = $this->wipes->due($now);
        $sent = $this->wipes->inState(DeviceWipeRepository::SENT);

        $client = null;
        if ($due || $sent) {
            try {
                $client = ChromeDeviceClient::connect($this->keyFile, DirectorySettings::load($this->settings)->customerId);
            } catch (InvalidArgumentException | RuntimeException $e) {
                foreach ($due as $wipe) {
                    $this->wipes->retryAt((int)$wipe['id'], $now + self::RETRY_INTERVAL, $e->getMessage());
                }
                if ($due) {
                    $messages[] = 'Resets not sent, will retry: ' . $e->getMessage();
                    $ok = false;
                }
            }
        }

        if ($client !== null) {
            foreach ($due as $wipe) {
                list($message, $succeeded) = $this->send($client, $wipe, $now);
                $messages[] = "#{$wipe['asset_number']}: $message";
                $ok = $ok && $succeeded;
            }
            foreach ($sent as $wipe) {
                $result = $this->checkResult($client, $wipe);
                if ($result !== null) {
                    $messages[] = "#{$wipe['asset_number']}: {$result[0]}";
                    $ok = $ok && $result[1];
                }
            }
        }

        return $messages ? $this->status->record($now, implode(' ', $messages), $ok) : null;
    }

    /**
     * @return array [message, whether it went as expected]
     */
    private function send(ChromeDeviceClient $client, array $wipe, int $now): array
    {
        $id = (int)$wipe['id'];

        // claim() checks this too, but this also catches older records whose tag has leading zeros
        $device = $this->devices->findKnown($wipe['asset_number']);
        if ($device === null || $device['checked_out'] || !$this->wipes->claim($id)) {
            $this->wipes->cancel($id); // Only this one: a newer check-in may have scheduled another
            return ['reset cancelled, because the device was checked out or its link changed.', true];
        }

        try {
            $commandId = $client->wipeUsers($wipe['google_device_id']);
        } catch (RuntimeException $e) {
            $error = rtrim($e->getMessage(), '.') . '.' . ChromeDeviceClient::hint($e->getCode());
            if (in_array($e->getCode(), ChromeDeviceClient::REJECTED, true)) {
                $this->wipes->retryAt($id, $now + self::RETRY_INTERVAL, $error);
                return ["reset not sent, will retry: $error", false];
            }
            $this->wipes->update($id, DeviceWipeRepository::UNKNOWN, "$error It may have been sent. Not retried.");
            return ["reset may not have been sent, and won't be retried: $error", false];
        }

        if ($commandId === '') {
            $this->wipes->update($id, DeviceWipeRepository::UNKNOWN, "Google didn't return a command ID, so the result can't be checked.");
            return ["reset sent, but Google didn't return a command ID.", false];
        }
        $this->wipes->update($id, DeviceWipeRepository::SENT, null, $commandId);
        return ['reset sent.', true];
    }

    /**
     * @return array|null [message, whether it worked], or null if it's still waiting
     */
    private function checkResult(ChromeDeviceClient $client, array $wipe): ?array
    {
        $id = (int)$wipe['id'];
        try {
            $command = $client->command($wipe['google_device_id'], $wipe['command_id']);
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                $this->wipes->update($id, DeviceWipeRepository::UNKNOWN, 'Google no longer has a record of this reset.');
                return ["Google no longer has a record of the reset, so its result isn't known.", false];
            }
            return null; // Checked again next time
        }

        $state = (string)($command['state'] ?? '');
        if ($state === 'EXECUTED_BY_CLIENT') {
            $result = (string)($command['commandResult']['result'] ?? 'no result');
            if ($result === 'SUCCESS') {
                $this->wipes->update($id, DeviceWipeRepository::DONE);
                return ['reset finished.', true];
            }
            $error = $command['commandResult']['errorMessage'] ?? '';
            $detail = "The Chromebook reported $result" . ($error !== '' ? ": $error" : '.');
        } elseif ($state === 'EXPIRED' || $state === 'CANCELLED') {
            $detail = "Google reports $state: the Chromebook didn't carry it out.";
        } else {
            $this->wipes->update($id, DeviceWipeRepository::SENT, $state !== '' ? "Google reports $state." : null);
            return null;
        }

        $this->wipes->update($id, DeviceWipeRepository::FAILED, $detail);
        return ["reset failed. $detail", false];
    }
}

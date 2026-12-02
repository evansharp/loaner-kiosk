<?php

/**
 * What the kiosk last did to each Chromebook in Google. Stored by Google device ID rather
 * than asset tag, so a Chromebook that gets unlinked while locked can still be unlocked.
 */
class DeviceLockRepository
{
    const LOCKED = 'locked';     // Google confirmed it's disabled
    const UNLOCKED = 'unlocked'; // Google confirmed it's enabled, or the kiosk never locked it
    const UNKNOWN = 'unknown';   // A change was started, but its outcome isn't known

    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array[] ['google_device_id', 'state', 'error' (null if none)]
     */
    public function all(): array
    {
        return $this->pdo->query("SELECT google_device_id, state, error FROM device_locks")->fetchAll();
    }

    public function save(string $googleDeviceId, string $state, ?string $error = null): void
    {
        $this->pdo->prepare("INSERT OR REPLACE INTO device_locks (google_device_id, state, error) VALUES (:id, :state, :error)")
            ->execute([':id' => $googleDeviceId, ':state' => $state, ':error' => $error]);
    }

    public function delete(string $googleDeviceId): void
    {
        $this->pdo->prepare("DELETE FROM device_locks WHERE google_device_id = :id")
            ->execute([':id' => $googleDeviceId]);
    }
}

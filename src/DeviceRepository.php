<?php

/**
 * Loaner devices and their links to Google Workspace. A device is identified by its asset
 * tag; it has a row in the devices table once it has been linked.
 */
class DeviceRepository
{
    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Every known device: those that have ever been checked out, plus any that are linked.
     * Tags that differ only by leading zeros (from older records) are the same device.
     *
     * @return array[] ['asset_number', 'google_device_id' (null if not linked), 'checked_out' => bool], by asset number
     */
    public function known(): array
    {
        $rows = $this->pdo->query(
            "SELECT asset_number, google_device_id, 0 AS checked_out FROM devices WHERE google_device_id IS NOT NULL
             UNION ALL
             SELECT asset_number, NULL, MAX(checkin_time IS NULL) FROM checkouts GROUP BY asset_number"
        )->fetchAll();

        $devices = [];
        foreach ($rows as $row) {
            $asset = self::normalizeAsset($row['asset_number']);
            if ($asset === '') {
                continue;
            }
            if (!isset($devices[$asset])) {
                $devices[$asset] = ['asset_number' => $asset, 'google_device_id' => null, 'checked_out' => false];
            }
            if ($row['google_device_id'] !== null) {
                $devices[$asset]['google_device_id'] = $row['google_device_id'];
            }
            if ($row['checked_out']) {
                $devices[$asset]['checked_out'] = true;
            }
        }

        $devices = array_values($devices);
        usort($devices, function (array $a, array $b): int {
            return strnatcasecmp($a['asset_number'], $b['asset_number']);
        });
        return $devices;
    }

    /**
     * The known device with this asset tag, or null.
     */
    public function findKnown(string $assetNumber): ?array
    {
        $assetNumber = self::normalizeAsset($assetNumber);
        foreach ($this->known() as $device) {
            if ($device['asset_number'] === $assetNumber) {
                return $device;
            }
        }
        return null;
    }

    public function findByGoogleDeviceId(string $googleDeviceId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM devices WHERE google_device_id = :id");
        $stmt->execute([':id' => $googleDeviceId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * @param string|null $googleDeviceId Must not be in use by another device; null removes the link
     */
    public function setGoogleDeviceId(string $assetNumber, ?string $googleDeviceId): void
    {
        $assetNumber = self::normalizeAsset($assetNumber);

        // Not INSERT OR REPLACE, which would delete another device already using this ID
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("INSERT OR IGNORE INTO devices (asset_number) VALUES (:asset)")
                ->execute([':asset' => $assetNumber]);
            $this->pdo->prepare("UPDATE devices SET google_device_id = :id WHERE asset_number = :asset")
                ->execute([':id' => $googleDeviceId, ':asset' => $assetNumber]);
            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The tag as the kiosk records it. Admins can edit a record's tag to anything, so ones
     * the kiosk wouldn't accept are kept as they are.
     */
    private static function normalizeAsset(string $assetNumber): string
    {
        return AssetTag::parse($assetNumber) ?? trim($assetNumber);
    }
}

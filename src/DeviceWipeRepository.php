<?php

/**
 * Resets (user data wipes) scheduled for and sent to Chromebooks, one row per check-in.
 */
class DeviceWipeRepository
{
    const SCHEDULED = 'scheduled'; // Not sent yet (or Google rejected it, and it will be retried)
    const SENDING = 'sending';     // Being sent right now
    const SENT = 'sent';           // Google accepted it; waiting for the Chromebook
    const UNKNOWN = 'unknown';     // May have been sent. Never retried, as it can't be taken back
    const DONE = 'done';           // The Chromebook reported success
    const FAILED = 'failed';       // It expired, was cancelled in Google, or didn't work
    const CANCELLED = 'cancelled'; // Cancelled before it was sent

    /** @var PDO */
    private $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function schedule(string $assetNumber, string $googleDeviceId, int $dueAt): void
    {
        $this->pdo->prepare("INSERT INTO device_wipes (asset_number, google_device_id, due_at, state) VALUES (:asset, :device, :due, :state)")
            ->execute([':asset' => $assetNumber, ':device' => $googleDeviceId, ':due' => $dueAt, ':state' => self::SCHEDULED]);
    }

    /**
     * Cancels resets that haven't been sent.
     *
     * @param string|null $assetNumber Null for every device
     */
    public function cancelScheduled(?string $assetNumber = null): void
    {
        $sql = "UPDATE device_wipes SET state = :cancelled WHERE state = :scheduled";
        $params = [':cancelled' => self::CANCELLED, ':scheduled' => self::SCHEDULED];
        if ($assetNumber !== null) {
            $sql .= " AND asset_number = :asset";
            $params[':asset'] = $assetNumber;
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    /**
     * Cancels one reset, if it hasn't been sent.
     */
    public function cancel(int $id): void
    {
        $this->pdo->prepare("UPDATE device_wipes SET state = :cancelled WHERE id = :id AND state = :scheduled")
            ->execute([':cancelled' => self::CANCELLED, ':id' => $id, ':scheduled' => self::SCHEDULED]);
    }

    /**
     * Marks a scheduled reset as being sent. This is one statement, so a check-out or link
     * change is either seen here or finds the reset already being sent.
     *
     * @return bool False if it must not be sent: it was cancelled, or the device has been
     *              checked out or is no longer linked to this Chromebook
     */
    public function claim(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE device_wipes SET state = :sending
             WHERE id = :id AND state = :scheduled
               AND NOT EXISTS (SELECT 1 FROM checkouts c
                               WHERE c.asset_number = device_wipes.asset_number AND c.checkin_time IS NULL)
               AND EXISTS (SELECT 1 FROM devices d
                           WHERE d.asset_number = device_wipes.asset_number
                             AND d.google_device_id = device_wipes.google_device_id)"
        );
        $stmt->execute([':sending' => self::SENDING, ':id' => $id, ':scheduled' => self::SCHEDULED]);
        return $stmt->rowCount() > 0;
    }

    public function update(int $id, string $state, ?string $detail = null, ?string $commandId = null): void
    {
        $this->pdo->prepare("UPDATE device_wipes SET state = :state, detail = :detail, command_id = COALESCE(:command, command_id) WHERE id = :id")
            ->execute([':state' => $state, ':detail' => $detail, ':command' => $commandId, ':id' => $id]);
    }

    /**
     * Puts a reset that definitely wasn't sent back in the schedule (unless it's been cancelled).
     */
    public function retryAt(int $id, int $dueAt, string $detail): void
    {
        $this->pdo->prepare("UPDATE device_wipes SET state = :scheduled, due_at = :due, detail = :detail WHERE id = :id AND state IN (:was_scheduled, :was_sending)")
            ->execute([
                ':scheduled' => self::SCHEDULED,
                ':due' => $dueAt,
                ':detail' => $detail,
                ':id' => $id,
                ':was_scheduled' => self::SCHEDULED,
                ':was_sending' => self::SENDING,
            ]);
    }

    public function due(int $now): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM device_wipes WHERE state = :state AND due_at <= :now ORDER BY due_at, id");
        $stmt->bindValue(':state', self::SCHEDULED);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function inState(string $state): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM device_wipes WHERE state = :state ORDER BY id");
        $stmt->execute([':state' => $state]);
        return $stmt->fetchAll();
    }

    /**
     * Whether a reset may have been sent that this Chromebook hasn't carried out yet.
     */
    public function mayBeWaiting(string $googleDeviceId): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT state FROM device_wipes WHERE google_device_id = :device AND state NOT IN (:scheduled, :cancelled)
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([':device' => $googleDeviceId, ':scheduled' => self::SCHEDULED, ':cancelled' => self::CANCELLED]);
        return in_array($stmt->fetchColumn(), [self::SENDING, self::SENT, self::UNKNOWN], true);
    }

    /**
     * @return array<string, array> google_device_id => its most recent reset
     */
    public function latest(): array
    {
        $rows = $this->pdo->query("SELECT * FROM device_wipes WHERE id IN (SELECT MAX(id) FROM device_wipes GROUP BY google_device_id)")->fetchAll();
        return array_column($rows, null, 'google_device_id');
    }
}

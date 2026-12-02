<?php

/**
 * Finds, disables, re-enables and wipes user data from managed Chromebooks with the Google Admin SDK Directory API.
 *
 * The service account needs a custom admin role with the "Manage ChromeOS Devices"
 * privilege (under Services > Chrome Management). Google doesn't document which privilege
 * these calls need; this is the closest match.
 * Deprovisioning and factory resets (which can remove enrollment) are deliberately not supported.
 */
class ChromeDeviceClient extends GoogleApiClient
{
    const SCOPE = 'https://www.googleapis.com/auth/admin.directory.device.chromeos';

    // Stop searching after this many pages of partial matches (300 per page)
    const MAX_SEARCH_PAGES = 10;

    // The most devices Google accepts in one request
    const MAX_BATCH = 50;

    const DISABLE = 'CHANGE_CHROME_OS_DEVICE_STATUS_ACTION_DISABLE';
    const REENABLE = 'CHANGE_CHROME_OS_DEVICE_STATUS_ACTION_REENABLE';

    // Responses that mean Google changed nothing (others, like timeouts, leave it unknown)
    const REJECTED = [400, 401, 403, 404, 429];

    /**
     * A signed-in client.
     *
     * @throws InvalidArgumentException|RuntimeException if the key is missing or doesn't work
     */
    public static function connect(string $keyFile, string $customerId): self
    {
        $key = ServiceAccountKey::fromFile($keyFile);
        if ($key === null) {
            throw new RuntimeException('No service account key has been uploaded.');
        }
        $client = new self($key, $customerId);
        $client->authenticate();
        return $client;
    }

    /**
     * A likely fix for an error, to add after its message.
     */
    public static function hint(int $code): string
    {
        return $code === 403
            ? ' Check that the service account has been assigned a custom admin role with Services → Chrome Management → Manage ChromeOS Devices.'
            : '';
    }

    /**
     * Each device succeeds or fails separately.
     *
     * @param string[] $deviceIds At most MAX_BATCH
     * @param string   $action    DISABLE or REENABLE
     * @return array<string, string> device ID => error, for each device that wasn't confirmed changed
     */
    public function changeStatus(array $deviceIds, string $action): array
    {
        $response = $this->api('POST', $this->devicesPath() . ':batchChangeStatus', [
            'deviceIds' => array_values($deviceIds),
            'changeChromeOsDeviceStatusAction' => $action,
        ]);

        $errors = array_fill_keys($deviceIds, 'Google did not confirm the change.');
        foreach ($response['changeChromeOsDeviceStatusResults'] ?? [] as $result) {
            $deviceId = $result['deviceId'] ?? '';
            if (!isset($errors[$deviceId])) {
                continue;
            }
            if (isset($result['error'])) {
                $errors[$deviceId] = (string)($result['error']['message'] ?? 'Google refused the change.');
            } elseif (isset($result['response'])) {
                unset($errors[$deviceId]);
            }
        }
        return $errors;
    }

    /**
     * Chromebooks whose Asset ID (annotatedAssetId, a custom field in the Admin console) is
     * this tag. Google's asset_id search matches part of the Asset ID (10 finds 100 and 210),
     * so only exact matches are kept, compared the way the kiosk reads scans: "0010" or an
     * asset URL ending in /10 match tag 10.
     *
     * @return array[] ['deviceId', 'annotatedAssetId', 'serialNumber', 'model', 'status',
     *                  'orgUnitPath', 'annotatedUser', 'lastSync'] (missing ones are '')
     */
    public function findByAssetId(string $assetNumber): array
    {
        $fields = ['deviceId', 'annotatedAssetId', 'serialNumber', 'model', 'status', 'orgUnitPath', 'annotatedUser', 'lastSync'];
        $matches = [];
        $pageToken = null;
        $pages = 0;

        do {
            $params = [
                'query' => 'asset_id:' . $assetNumber,
                'maxResults' => 300,
                'projection' => 'FULL',
                'fields' => 'nextPageToken,chromeosdevices(' . implode(',', $fields) . ')',
            ];
            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }
            $response = $this->api('GET', $this->devicesPath() . '?' . http_build_query($params));

            foreach ($response['chromeosdevices'] ?? [] as $device) {
                $assetId = (string)($device['annotatedAssetId'] ?? '');
                if ($assetId === '' || empty($device['deviceId']) || AssetTag::parse($assetId) !== $assetNumber) {
                    continue;
                }
                $match = [];
                foreach ($fields as $field) {
                    $match[$field] = (string)($device[$field] ?? '');
                }
                $matches[] = $match;
            }

            $pageToken = $response['nextPageToken'] ?? null;
        } while ($pageToken && ++$pages < self::MAX_SEARCH_PAGES);

        if ($pageToken) {
            throw new RuntimeException('Too many Chromebooks have an Asset ID containing ' . $assetNumber . ' to search them all.');
        }
        return $matches;
    }

    /**
     * The device's status in Google, e.g. ACTIVE, DISABLED or DEPROVISIONED.
     */
    public function status(string $deviceId): string
    {
        $device = $this->api('GET', $this->devicesPath() . '/' . rawurlencode($deviceId) . '?projection=BASIC&fields=status');
        return (string)($device['status'] ?? 'UNKNOWN');
    }

    /**
     * Tells a Chromebook to remove all its user profiles and their data. It stays enrolled.
     * This can't be undone, and the API has no way to cancel it or limit how long it waits
     * for a Chromebook that's offline.
     *
     * @return string The command's ID, for command() (empty if Google didn't return one)
     */
    public function wipeUsers(string $deviceId): string
    {
        $response = $this->api('POST', $this->devicesPath() . '/' . rawurlencode($deviceId) . ':issueCommand', [
            'commandType' => 'WIPE_USERS',
        ]);
        return (string)($response['commandId'] ?? '');
    }

    /**
     * A command's progress (customer.devices.chromeos.commands.get).
     *
     * @return array Including 'state' and, once it has run, 'commandResult'
     */
    public function command(string $deviceId, string $commandId): array
    {
        return $this->api('GET', $this->devicesPath() . '/' . rawurlencode($deviceId) . '/commands/' . rawurlencode($commandId));
    }

    private function devicesPath(): string
    {
        return '/customer/' . rawurlencode($this->customerId) . '/devices/chromeos';
    }
}

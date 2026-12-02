<?php

/**
 * Handles admin actions: record management (Delete / Edit), linking devices to Google,
 * usage report emails, and notification, Google directory and Chromebook lockout settings.
 */
class AdminController
{
    // Largest service account key file accepted (they are about 2.3 KB)
    const MAX_KEY_FILE_BYTES = 20000;

    /** @var CheckoutRepository */
    private $checkouts;

    /** @var DeviceRepository */
    private $devices;

    /** @var PeopleRepository */
    private $people;

    /** @var SettingsRepository */
    private $settings;

    /** @var OverdueNotifier */
    private $notifier;

    /** @var DirectorySync */
    private $directorySync;

    /** @var DeviceLockSync */
    private $locks;

    /** @var DeviceWipeSync */
    private $wipes;

    /** @var UsageReport */
    private $report;

    /** @var string */
    private $keyFile;

    /** @var NotificationSettings|null Submitted settings that failed validation, to redisplay unsaved */
    public $settingsDraft = null;

    /** @var DirectorySettings|null Submitted directory settings that failed validation, to redisplay unsaved */
    public $directoryDraft = null;

    /** @var array|null ['range', 'recipients'] submitted with a report that wasn't sent, to redisplay */
    public $reportDraft = null;

    public function __construct(CheckoutRepository $checkouts, DeviceRepository $devices, PeopleRepository $people, SettingsRepository $settings, OverdueNotifier $notifier, DirectorySync $directorySync, DeviceLockSync $locks, DeviceWipeSync $wipes, UsageReport $report, string $keyFile)
    {
        $this->checkouts = $checkouts;
        $this->devices = $devices;
        $this->people = $people;
        $this->settings = $settings;
        $this->notifier = $notifier;
        $this->directorySync = $directorySync;
        $this->locks = $locks;
        $this->wipes = $wipes;
        $this->report = $report;
        $this->keyFile = $keyFile;
    }

    /**
     * Returns an Alert describing the outcome, or null if nothing was done.
     *
     * @param array $files Uploaded files ($_FILES)
     */
    public function handlePost(array $post, array $files = []): ?Alert
    {
        $action = $post['action'] ?? '';
        $id = (int)($post['record_id'] ?? 0);

        if ($action === 'delete') {
            if ($id > 0) {
                $this->checkouts->delete($id);
                $this->locks->request();
                return new Alert("Record #$id successfully deleted.", "success");
            }
        } elseif ($action === 'edit') {
            $assetNumber = trim($post['asset_number'] ?? '');
            $userName = PersonName::clean($post['user_name'] ?? '');
            $checkoutTime = trim($post['checkout_time'] ?? '');
            $checkinTime = trim($post['checkin_time'] ?? '');
            $checkinTime = ($checkinTime === '') ? null : $checkinTime;

            if ($id > 0 && !empty($assetNumber) && !empty($userName) && !empty($checkoutTime)) {
                $original = $this->checkouts->find($id);
                list($userId, $userEmail) = $this->resolveEditedLink($original, trim((string)($post['user_id'] ?? '')));
                $this->checkouts->update($id, $assetNumber, $userName, $checkoutTime, $checkinTime, $userId, $userEmail);
                $this->locks->request();

                $message = "Record #$id successfully updated.";
                if (!empty($post['link_matching']) && $userId !== null && $original && $original['user_id'] !== $userId) {
                    // Other checkouts where the student typed their name the same way
                    $linked = $this->checkouts->linkUnlinkedByName($original['user_name'], $userName, $userId, $userEmail);
                    if ($linked > 0) {
                        $message .= " Also linked $linked other " . ($linked === 1 ? 'record' : 'records') . " named “{$original['user_name']}”.";
                    }
                }
                return new Alert($message, "success");
            }
            return new Alert("Error: Asset number, user name, and check-out time are required.", "danger");
        } elseif ($action === 'save_device') {
            return $this->saveDevice($post);
        } elseif ($action === 'send_report') {
            return $this->sendReport($post);
        } elseif ($action === 'save_settings' || $action === 'test_email') {
            return $this->saveSettings($post, $action === 'test_email');
        } elseif ($action === 'save_directory' || $action === 'sync_directory') {
            return $this->saveDirectory($post, $files['directory_key'] ?? null, $action === 'sync_directory');
        } elseif ($action === 'save_lockout' || $action === 'sync_lockout') {
            return $this->saveLockout($post, $action === 'sync_lockout');
        } elseif ($action === 'remove_directory_key') {
            if (is_file($this->keyFile)) {
                unlink($this->keyFile);
            }
            return new Alert('Service account key removed. People already synced are kept. Chromebooks can\'t be locked, unlocked or reset until another key is uploaded.', 'success', 'directory');
        }

        return null;
    }

    /**
     * The directory link to save with an edited record. The edit form submits the linked
     * person's ID: the record's existing link, someone picked from the directory search
     * (which also replaces the name), or empty when unlinked.
     *
     * @param array|null $record The record before this edit
     * @return array [user_id, user_email], both null when unlinked
     */
    private function resolveEditedLink(?array $record, string $userId): array
    {
        if ($userId === '') {
            return [null, null];
        }

        // Unchanged link: keep the email recorded at checkout
        if ($record && $record['user_id'] === $userId) {
            return [$record['user_id'], $record['user_email']];
        }

        // Re-linked to someone picked from the directory (active or former)
        $person = $this->people->find($userId);
        return $person ? [$person['google_id'], $person['email']] : [null, null];
    }

    /**
     * @param array|null $upload Uploaded service account key ($_FILES entry), if any
     */
    private function saveDirectory(array $post, ?array $upload, bool $syncNow): Alert
    {
        $config = DirectorySettings::load($this->settings);
        $config->applyPost($post);

        // Optional new service account key
        $newKeyJson = null;
        if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > self::MAX_KEY_FILE_BYTES) {
                $this->directoryDraft = $config;
                return new Alert('Settings not saved. The key file could not be uploaded; choose the .json key file downloaded from Google Cloud.', 'danger', 'directory');
            }
            $newKeyJson = (string)file_get_contents($upload['tmp_name']);
            try {
                ServiceAccountKey::fromJson($newKeyJson);
            } catch (InvalidArgumentException $e) {
                $this->directoryDraft = $config;
                return new Alert('Settings not saved. ' . $e->getMessage(), 'danger', 'directory');
            }
        }

        $errors = $config->validate($newKeyJson !== null || is_file($this->keyFile));
        if ($errors) {
            $this->directoryDraft = $config;
            return new Alert('Settings not saved. ' . implode(' ', $errors), 'danger', 'directory');
        }

        if ($newKeyJson !== null) {
            // Readable only by the kiosk's user
            $oldUmask = umask(0077);
            file_put_contents($this->keyFile, $newKeyJson);
            umask($oldUmask);
            chmod($this->keyFile, 0600);
        }
        $config->save($this->settings);

        $saved = 'Directory settings saved' . ($newKeyJson !== null ? ' and service account key uploaded' : '') . '.';
        if (!$syncNow) {
            return new Alert($saved, 'success', 'directory');
        }

        $result = $this->directorySync->run(time(), true);
        $ok = ($this->directorySync->lastResult()['ok'] ?? false);
        return new Alert("$saved $result", $ok ? 'success' : 'danger', 'directory');
    }

    /**
     * Links a known device to its Chromebook in Google Workspace, or unlinks it if the ID is blank.
     */
    private function saveDevice(array $post): Alert
    {
        $device = $this->devices->findKnown((string)($post['asset_number'] ?? ''));
        if (!$device) {
            return new Alert('Device not saved. It is no longer in the list of known devices.', 'danger', 'devices');
        }
        $asset = $device['asset_number'];

        $input = trim((string)($post['google_device_id'] ?? ''));
        if ($input === '') {
            $this->devices->setGoogleDeviceId($asset, null);
            $this->locks->request();
            return new Alert("Device #$asset is not linked to a Chromebook in Google Workspace.", 'success', 'devices');
        }

        $googleDeviceId = GoogleDeviceId::parse($input);
        if ($googleDeviceId === null) {
            return new Alert("Device #$asset not saved. Enter a Google device ID, or the address of the device's page in the Google Admin console.", 'danger', 'devices');
        }

        $existing = $this->devices->findByGoogleDeviceId($googleDeviceId);
        if ($existing && $existing['asset_number'] !== $asset) {
            return new Alert("Device #$asset not saved. That Google device ID is already linked to device #{$existing['asset_number']}.", 'danger', 'devices');
        }

        $this->devices->setGoogleDeviceId($asset, $googleDeviceId);
        $this->locks->request();
        return new Alert("Device #$asset linked to Google device ID $googleDeviceId.", 'success', 'devices');
    }

    /**
     * Looks up a known device's Chromebook in Google by its Asset ID, for the edit dialog.
     * Nothing is saved: the dialog fills in the ID for the admin to check and save.
     *
     * @return array ['ok' => bool, 'message' => string, 'matches' => array[] from
     *               ChromeDeviceClient::findByAssetId(), each with 'linkedTo' (another
     *               device's asset number, or null)]
     */
    public function findGoogleDevice(array $post): array
    {
        $result = ['ok' => false, 'message' => '', 'matches' => []];

        $device = $this->devices->findKnown((string)($post['asset_number'] ?? ''));
        if (!$device) {
            $result['message'] = 'This device is no longer in the list of known devices.';
            return $result;
        }
        $asset = $device['asset_number'];
        if (!preg_match('/^\d+$/', $asset)) {
            $result['message'] = "Only numeric asset tags can be looked up; #$asset isn't one.";
            return $result;
        }

        try {
            $client = ChromeDeviceClient::connect($this->keyFile, DirectorySettings::load($this->settings)->customerId);
            $matches = $client->findByAssetId($asset);
        } catch (InvalidArgumentException | RuntimeException $e) {
            $result['message'] = 'Couldn\'t search Google: ' . rtrim($e->getMessage(), '.') . '.' . ChromeDeviceClient::hint($e->getCode());
            return $result;
        }

        foreach ($matches as $i => $match) {
            $linked = $this->devices->findByGoogleDeviceId($match['deviceId']);
            $matches[$i]['linkedTo'] = ($linked && $linked['asset_number'] !== $asset) ? $linked['asset_number'] : null;
        }
        $result['matches'] = $matches;

        if (count($matches) === 0) {
            $result['message'] = "No Chromebook in Google has the Asset ID $asset.";
        } elseif (count($matches) > 1) {
            $result['message'] = count($matches) . " Chromebooks in Google have the Asset ID $asset, so none was filled in. Fix the duplicates in the Admin console, or paste the right one's ID.";
        } elseif ($matches[0]['linkedTo'] !== null) {
            $result['message'] = "Found it, but it's already linked to device #{$matches[0]['linkedTo']}. Fix that device's link (or the Asset ID in the Admin console) first.";
        } else {
            $result['ok'] = true;
            $result['message'] = $matches[0]['deviceId'] === $device['google_device_id']
                ? 'Found it. It\'s already linked to this device.'
                : 'Found it. Check the details, then click Save Device.';
        }
        return $result;
    }

    private function saveLockout(array $post, bool $applyNow): Alert
    {
        $config = LockoutSettings::load($this->settings);
        $config->applyPost($post);

        $errors = $config->validate(is_file($this->keyFile), DirectorySettings::load($this->settings)->customerId);
        if ($errors) {
            return new Alert('Settings not saved. ' . implode(' ', $errors), 'danger', 'lockout');
        }
        $config->save($this->settings);
        if (!$config->wipeEnabled) {
            $this->wipes->cancelAll();
        }

        $saved = 'Chromebook lockout is ' . ($config->enabled ? 'on' : 'off') . ', and reset after check-in is ' . ($config->wipeEnabled ? 'on.' : 'off.');
        if (!$applyNow) {
            $this->locks->request();
            return new Alert("$saved Any changes to Chromebook locks will be made shortly.", 'success', 'lockout');
        }

        $result = $this->locks->run(time());
        if ($result === null) {
            return new Alert("$saved No Chromebook locks needed changing.", 'success', 'lockout');
        }
        return new Alert("$saved $result", $this->locks->lastResult()['ok'] ? 'success' : 'danger', 'lockout');
    }

    private function sendReport(array $post): Alert
    {
        $range = (string)($post['report_range'] ?? '');
        $recipientText = trim(str_replace(["\r", "\n"], '', (string)($post['report_recipients'] ?? '')));
        $recipients = UsageReport::parseRecipients($recipientText);
        $this->reportDraft = ['range' => $range, 'recipients' => implode(', ', $recipients)];

        $errors = [];
        if (!isset(UsageReport::RANGES[$range])) {
            $errors[] = 'Choose a time range.';
        }
        if (empty($recipients)) {
            $errors[] = 'Enter at least one email address to send the report to.';
        }
        foreach ($recipients as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $errors[] = "\"$address\" is not a valid email address.";
            }
        }
        $config = NotificationSettings::load($this->settings);
        if ($config->smtpHost === '' || $config->fromAddress === '') {
            $errors[] = 'Set up the SMTP relay and From address under Overdue Email Notifications first.';
        }
        if ($errors) {
            return new Alert('Report not sent. ' . implode(' ', $errors), 'danger', 'report');
        }

        $this->settings->setMany([UsageReport::RECIPIENTS => $this->reportDraft['recipients']]);
        try {
            $message = $this->report->send($range, $recipients, $config, time());
        } catch (RuntimeException $e) {
            return new Alert('Report not sent: ' . $e->getMessage(), 'danger', 'report');
        }
        return new Alert($message, 'success', 'report');
    }

    private function saveSettings(array $post, bool $sendTest): Alert
    {
        $config = NotificationSettings::load($this->settings);
        $config->applyPost($post);

        $errors = $config->validate($config->enabled || $sendTest);
        if ($errors) {
            $this->settingsDraft = $config;
            return new Alert('Settings not saved. ' . implode(' ', $errors), 'danger', 'settings');
        }

        $config->save($this->settings);

        if (!$sendTest) {
            return new Alert('Notification settings saved.', 'success', 'settings');
        }

        try {
            $this->notifier->sendTest($config);
        } catch (RuntimeException $e) {
            return new Alert('Settings saved, but the test email failed: ' . $e->getMessage(), 'danger', 'settings');
        }
        return new Alert('Settings saved. Test email sent to ' . implode(', ', $config->recipientList()) . '.', 'success', 'settings');
    }
}

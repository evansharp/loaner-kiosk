<?php

/**
 * Chromebook lockout and reset settings, as configured on the admin page.
 * (The customer ID and service account key are shared with the Google directory.)
 */
class LockoutSettings extends SettingsGroup
{
    const KEYS = [
        'enabled' => 'lockout_enabled',
        'wipeEnabled' => 'wipe_enabled',
    ];

    public $enabled = false;     // Disable linked Chromebooks unless they're checked out
    public $wipeEnabled = false; // Wipe their user data after each kiosk check-in

    public function applyPost(array $post): void
    {
        $this->enabled = !empty($post['lockout_enabled']);
        $this->wipeEnabled = !empty($post['wipe_enabled']);
    }

    /**
     * @param bool $hasKey Whether a service account key has been uploaded
     */
    public function validate(bool $hasKey, string $customerId): array
    {
        $errors = [];
        $inUse = $this->enabled || $this->wipeEnabled;
        if ($inUse && !$hasKey) {
            $errors[] = 'Upload a service account key under Google Directory first.';
        }
        if ($inUse && $customerId === '') {
            $errors[] = 'Enter your customer ID under Google Directory first.';
        }
        return $errors;
    }
}

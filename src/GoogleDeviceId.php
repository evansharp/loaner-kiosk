<?php

/**
 * The Admin SDK's ID for a managed Chromebook (chromeosdevices.deviceId).
 * This is not the serial number or the asset ID shown in the Admin console.
 */
class GoogleDeviceId
{
    /**
     * Accepts a device ID, or the address of the device's page in the Google Admin console
     * (e.g. "https://admin.google.com/ac/chrome/devices/<deviceId>").
     *
     * Google doesn't document the ID's format, so it's treated as opaque and case-sensitive:
     * only characters that can't be part of an ID are rejected.
     *
     * Returns the device ID, or null if invalid.
     */
    public static function parse(string $input): ?string
    {
        $input = trim($input);

        if (preg_match('~^https://admin\.google\.com/(?:[^?#\s]*/)?chrome/devices/([^/?#\s]+)/?(?:[?#]\S*)?$~i', $input, $matches)) {
            $input = $matches[1];
        }

        return preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $input) ? $input : null;
    }
}

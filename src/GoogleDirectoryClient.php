<?php

/**
 * Reads users from the Google Admin SDK Directory API.
 *
 * The service account needs an admin role with the "Users > Read" privilege
 * (Admin console > Account > Admin roles > assign to the service account),
 * and the Admin SDK API enabled in its Google Cloud project.
 */
class GoogleDirectoryClient extends GoogleApiClient
{
    const SCOPE = 'https://www.googleapis.com/auth/admin.directory.user.readonly';

    /**
     * All users in an org unit, including its sub-units.
     *
     * @return array[] ['google_id', 'email', 'name', 'org_unit', 'active' => bool]
     */
    public function listUsers(string $orgUnitPath): array
    {
        $people = [];
        $pageToken = null;

        do {
            $params = [
                'customer' => $this->customerId,
                'query' => "orgUnitPath='$orgUnitPath'",
                'maxResults' => 500,
                'projection' => 'basic',
                'fields' => 'nextPageToken,users(id,primaryEmail,name/fullName,orgUnitPath,suspended,archived)',
            ];
            if ($pageToken) {
                $params['pageToken'] = $pageToken;
            }

            $response = $this->api('GET', '/users?' . http_build_query($params));

            foreach ($response['users'] ?? [] as $user) {
                $people[] = [
                    'google_id' => (string)$user['id'],
                    'email' => (string)$user['primaryEmail'],
                    'name' => (string)($user['name']['fullName'] ?? $user['primaryEmail']),
                    'org_unit' => (string)($user['orgUnitPath'] ?? ''),
                    'active' => empty($user['suspended']) && empty($user['archived']),
                ];
            }

            $pageToken = $response['nextPageToken'] ?? null;
        } while ($pageToken);

        return $people;
    }
}

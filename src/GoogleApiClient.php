<?php

/**
 * Base for Google Admin SDK clients, authenticated as a service account with only the
 * OAuth scope that client needs (SCOPE).
 *
 * Throws RuntimeException when a request fails, with Google's error message and the HTTP
 * status as its code (0 if there was no response, so the request may still have worked).
 */
abstract class GoogleApiClient
{
    /** @var string OAuth scope; defined by each subclass */
    const SCOPE = '';
    const API_BASE = 'https://admin.googleapis.com/admin/directory/v1';

    /** @var ServiceAccountKey */
    private $key;

    /** @var string */
    protected $apiBase;

    /** @var string|null */
    private $accessToken = null;

    /** @var int Seconds to wait for each request */
    private $timeout = 20;

    /** @var string */
    protected $customerId;

    /**
     * @param string      $customerId The Workspace customer ID. A service account isn't a user in
     *                                the domain, so Google may reject the 'my_customer' alias for it
     *                                with "Invalid Input"
     * @param string|null $apiBase    Override the API URL (the GOOGLE_DIRECTORY_API_BASE
     *                                environment variable does the same; used for testing)
     */
    public function __construct(ServiceAccountKey $key, string $customerId = '', ?string $apiBase = null)
    {
        $this->key = $key;
        $this->customerId = $customerId !== '' ? $customerId : 'my_customer';
        $this->apiBase = rtrim($apiBase ?: (getenv('GOOGLE_DIRECTORY_API_BASE') ?: self::API_BASE), '/');
    }

    /**
     * Gets an access token now, so a sign-in problem can't be mistaken for a failed API call.
     */
    public function authenticate(): void
    {
        $this->accessToken();
    }

    /**
     * @param string     $path Path (and query string) below the API base
     * @param array|null $body Sent as JSON
     * @return array Decoded JSON response
     */
    protected function api(string $method, string $path, ?array $body = null): array
    {
        $headers = ['Authorization: Bearer ' . $this->accessToken()];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        return $this->request($method, $this->apiBase . $path, $headers, $body === null ? null : json_encode($body));
    }

    /**
     * Exchanges a signed JWT for an access token (OAuth 2.0 service account flow).
     */
    private function accessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $now = time();
        $header = self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::base64Url(json_encode([
            'iss' => $this->key->clientEmail,
            'scope' => static::SCOPE,
            'aud' => $this->key->tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ], JSON_UNESCAPED_SLASHES));

        if (!openssl_sign("$header.$claims", $signature, $this->key->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException("Couldn't sign the token request with the service account key.");
        }

        $response = $this->request('POST', $this->key->tokenUri, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => "$header.$claims." . self::base64Url($signature),
        ]));

        if (empty($response['access_token'])) {
            throw new RuntimeException('Google did not return an access token.');
        }
        return $this->accessToken = $response['access_token'];
    }

    /**
     * @return array Decoded JSON response
     */
    private function request(string $method, string $url, array $headers, ?string $body = null): array
    {
        $options = [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'timeout' => $this->timeout,
            'ignore_errors' => true, // Read error responses too, for Google's error message
        ];
        if ($body !== null) {
            $options['content'] = $body;
        }

        $raw = @file_get_contents($url, false, stream_context_create(['http' => $options]));
        $host = parse_url($url, PHP_URL_HOST);
        if ($raw === false) {
            throw new RuntimeException("Couldn't reach $host (check the kiosk's internet connection).");
        }

        // The last status line wins if there were redirects
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
                $status = (int)$matches[1];
            }
        }

        $data = json_decode($raw, true);
        if ($status >= 400 || !is_array($data)) {
            $message = $data['error']['message'] ?? $data['error_description'] ?? (is_string($data['error'] ?? null) ? $data['error'] : null) ?? "unexpected response from $host";
            throw new RuntimeException("Google API error ($status): $message", $status);
        }
        return $data;
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

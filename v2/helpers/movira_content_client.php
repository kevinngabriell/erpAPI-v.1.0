<?php
/**
 * Server-to-server client for Movira Core's "pushed content" API
 * (survey / banner / announcement campaigns).
 *
 * Reuses the exact same app-client credentials and request shape this
 * project already uses to call Movira Core (see exchangeSsoCode() in
 * auth/sso-callback.php and docs/SHARED_AUTH_MOVIRA_CORE_GUIDE.md):
 * SSO_MOVIRA_API_URL as the base, X-Client-Id / X-Client-Secret headers
 * from SSO_CLIENT_ID / SSO_CLIENT_SECRET, and the { success, data, error }
 * response envelope.
 */

require_once __DIR__ . '/error_handler.php';

/**
 * @param string $method 'GET' or 'POST'
 * @param string $path   Path under Movira's /api/v2/ base, e.g. 'app/content/pending'
 * @param array  $query  Query string params (GET)
 * @param array|null $body JSON body (POST)
 * @return array Decoded 'data' from Movira's response
 */
function moviraContentRequest(string $method, string $path, array $query = [], ?array $body = null): array {
    $movira_api_url = $_ENV['SSO_MOVIRA_API_URL'] ?? '';
    $client_id      = $_ENV['SSO_CLIENT_ID'] ?? '';
    $client_secret  = $_ENV['SSO_CLIENT_SECRET'] ?? '';

    if ($movira_api_url === '' || $client_id === '' || $client_secret === '') {
        errorResponse(500, 'Movira integration is not configured. Contact your administrator.', [
            'missing_config' => array_filter([
                !$movira_api_url ? 'SSO_MOVIRA_API_URL' : null,
                !$client_id ? 'SSO_CLIENT_ID' : null,
                !$client_secret ? 'SSO_CLIENT_SECRET' : null,
            ]),
        ]);
    }

    $url = rtrim($movira_api_url, '/') . '/api/v2/' . ltrim($path, '/');
    if (!empty($query)) {
        $url .= '?' . http_build_query($query);
    }

    $headers = [
        'Content-Type: application/json',
        'X-Client-Id: ' . $client_id,
        'X-Client-Secret: ' . $client_secret,
        'X-Request-ID: ' . requestId(),
    ];

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => APP_ENV === 'production',
    ];

    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? []);
    }

    curl_setopt_array($ch, $opts);

    $response_body = curl_exec($ch);
    $http_code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curl_error    = curl_error($ch);
    curl_close($ch);

    if ($response_body === false) {
        $exception = new Exception("Movira content API cURL error ($path): $curl_error");
        setRequestException($exception);
        errorResponse(502, 'Unable to reach Movira. Please try again.', [
            'curl_error' => $curl_error,
        ]);
    }

    $decoded = json_decode($response_body, true);
    if (!is_array($decoded)) {
        $exception = new Exception("Movira content API ($path) returned invalid JSON: " . substr($response_body, 0, 500));
        setRequestException($exception);
        errorResponse(502, 'Movira returned an invalid response. Please try again.', [
            'raw_response' => APP_ENV === 'development' ? substr($response_body, 0, 500) : null,
        ]);
    }

    if ($http_code < 200 || $http_code >= 300 || !isset($decoded['success']) || $decoded['success'] !== true) {
        $error_code    = $decoded['error']['code'] ?? 'ERR_MOVIRA_CONTENT_UNKNOWN';
        $error_message = $decoded['error']['message'] ?? 'Movira content request failed';
        $error_details = $decoded['error']['details'] ?? [];

        setRequestOutcome($http_code >= 400 && $http_code < 600 ? $http_code : 502, $error_code, $error_message);

        errorResponse($http_code >= 400 && $http_code < 600 ? $http_code : 502, $error_message, [
            'movira_error_code'    => $error_code,
            'movira_error_message' => $error_message,
            'details'              => $error_details,
        ]);
    }

    return $decoded['data'] ?? [];
}

function moviraContentGetPending(array $query): array {
    return moviraContentRequest('GET', 'app/content/pending', $query);
}

function moviraContentPostImpression(string $campaign_id, array $body): array {
    return moviraContentRequest('POST', 'app/content/' . rawurlencode($campaign_id) . '/impression', [], $body);
}

function moviraContentPostSurveyResponse(string $campaign_id, array $body): array {
    return moviraContentRequest('POST', 'app/content/' . rawurlencode($campaign_id) . '/survey-response', [], $body);
}

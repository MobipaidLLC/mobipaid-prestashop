<?php

/**
 * Copyright © Mobipaid.
 *
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 *
 * @author    Mobipaid <info@mobipaid.com>
 * @copyright Mobipaid
 * @license   https://www.gnu.org/licenses/gpl-3.0.html GPL-3.0-or-later
 */

namespace Mobipaid\PrestaShop;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Static client for the Mobipaid REST API.
 *
 * Calls only the fixed Mobipaid hosts over verified TLS 1.2+, never follows redirects,
 * and retries only idempotent GET requests; every call returns the same array shape.
 *
 * @since 1.1.0
 */
class Api
{
    /**
     * Module version, sent in the User-Agent header and shown in the admin.
     */
    public const VERSION = '1.1.1';

    /**
     * Hosts this client is allowed to call; any other host is refused (SSRF protection).
     */
    public const ALLOWED_HOSTS = ['live.mobipaid.io', 'test.mobipaid.io'];

    /**
     * Total request timeout in seconds, kept below the usual PHP max_execution_time
     * so a slow upstream cannot tie up PHP workers.
     */
    public const TIMEOUT = 30;

    /**
     * Connection timeout in seconds.
     */
    public const CONNECT_TIMEOUT = 10;

    /**
     * Maximum attempts for idempotent GET requests; POST is sent once.
     */
    public const MAX_GET_ATTEMPTS = 3;

    /**
     * Base URL of the live (production) API.
     */
    public const LIVE_URL = 'https://live.mobipaid.io/v2';

    /**
     * Base URL of the sandbox API, used for mp_test_ access keys.
     */
    public const TEST_URL = 'https://test.mobipaid.io/v2';

    /**
     * Bearer access key used by the next requests, set by configure().
     *
     * @var string
     */
    public static $access_key = '';

    /**
     * Whether requests go to the sandbox host instead of the live host.
     *
     * @var bool
     */
    public static $is_test_mode = false;

    /**
     * Function that sends one HTTP request; null uses cURL.
     * Tests replace it to answer without network access.
     *
     * @var callable|null
     */
    public static $transport;

    /**
     * First retry delay in microseconds; doubled on every further retry.
     *
     * @var int
     */
    public static $backoff_us = 250000;

    /**
     * Set the access key used by the next requests.
     *
     * Non-string keys are stored as an empty string, which sendRequest()
     * then refuses; mp_test_ keys switch to the sandbox host.
     *
     * @param mixed $accessKey access key from the module settings
     *
     * @return void
     */
    public static function configure($accessKey): void
    {
        self::$access_key = is_string($accessKey) ? trim($accessKey) : '';
        self::$is_test_mode = Security::isTestKey(self::$access_key);
    }

    /**
     * Get the API base URL for the configured environment.
     *
     * Returns the sandbox URL for test keys and the live URL otherwise;
     * endpoint paths are appended by the caller.
     *
     * @return string API base URL without a trailing slash
     */
    public static function getApiUrl(): string
    {
        return self::$is_test_mode ? self::TEST_URL : self::LIVE_URL;
    }

    /**
     * Send an HTTP request to the Mobipaid API.
     *
     * Refuses non-Mobipaid URLs, unknown methods and invalid keys, and retries
     * GET requests on network errors, 429 and 5xx with exponential backoff.
     *
     * @param string $url API endpoint URL on an allowed Mobipaid host
     * @param array $body request body, sent as JSON for POST
     * @param string $method GET or POST
     *
     * @return array status code (0 when the request did not complete) and decoded JSON body
     */
    public static function sendRequest(string $url, array $body = [], string $method = 'GET'): array
    {
        $method = strtoupper($method);

        if (!self::isAllowedUrl($url) || !in_array($method, ['GET', 'POST', 'PUT'], true)) {
            return self::errorResponse('Refused to call a non-Mobipaid URL or method.');
        }

        if (!Security::isValidAccessKey(self::$access_key)) {
            return self::errorResponse('Mobipaid access key is missing or invalid.');
        }

        $headers = [
            'Authorization: Bearer ' . self::$access_key,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: Mobipaid-PrestaShop/' . self::VERSION,
        ];

        $payload = 'GET' !== $method ? self::encode($body) : '';
        $transport = self::$transport ?? [self::class, 'curlTransport'];
        $attempts = 'GET' === $method ? self::MAX_GET_ATTEMPTS : 1;
        $result = null;

        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            $result = $transport($url, $method, $headers, $payload);
            $retry = null === $result || 429 === $result['status'] || $result['status'] >= 500;

            if (!$retry || $attempt === $attempts) {
                break;
            }

            usleep(self::$backoff_us * (2 ** ($attempt - 1)));
        }

        if (null === $result) {
            return self::errorResponse('The Mobipaid API could not be reached.');
        }

        $decoded = json_decode($result['body'], true);

        return ['response' => ['code' => $result['status']], 'body' => is_array($decoded) ? $decoded : []];
    }

    /**
     * Encode a request body as JSON.
     *
     * Servers with serialize_precision 17 would send
     * 8.9 as 8.9000000000000004.
     *
     * @param array $body request body
     *
     * @return string JSON text
     */
    private static function encode(array $body): string
    {
        $precision = (string) ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');

        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        ini_set('serialize_precision', $precision);

        return $json;
    }

    /**
     * Send one HTTP request with cURL.
     *
     * Verified TLS 1.2+, https only, no redirects and fixed timeouts;
     * network errors return null so the caller can decide whether to retry.
     *
     * @param string $url absolute URL
     * @param string $method GET, POST or PUT
     * @param array $headers raw header lines
     * @param string $payload JSON body, empty for GET
     *
     * @return array|null status and body, or null on a network error
     */
    public static function curlTransport(string $url, string $method, array $headers, string $payload): ?array
    {
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => 'GET' !== $method ? $payload : null,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
        ]);

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $failed = false === $body || 0 !== curl_errno($curl);

        return $failed ? null : ['status' => $status, 'body' => (string) $body];
    }

    /**
     * Get the merchant's POS link.
     *
     * Used to check an access key before the settings are saved;
     * the API answers 200 only for a key it accepts.
     *
     * @return array normalised response
     */
    public static function getPosLink(): array
    {
        return self::sendRequest(self::getApiUrl() . '/pos');
    }

    /**
     * Create the default POS link for the merchant account.
     *
     * Called when no POS link exists yet; accepts the given currencies
     * with tips, MOTO and the share button turned off.
     *
     * @param string[] $currencies currencies the POS link accepts
     *
     * @return array normalised response
     */
    public static function createDefaultPosLink(array $currencies = ['ZAR', 'USD', 'EUR']): array
    {
        $body = [
            'currency' => array_values($currencies),
            'auto_generate_ref_number' => 0,
            'ref_number_suffix' => 1,
            'ref_number_prefix' => 'MP',
            'tip_enabled' => false,
            'moto_enabled' => false,
            'share_button_enabled' => false,
        ];

        return self::sendRequest(self::getApiUrl() . '/pos', $body, 'POST');
    }

    /**
     * Replace the merchant's POS link settings.
     *
     * Sent once (PUT is never retried); PUT /pos resets every setting left
     * out of the body, so build it with PosLink::updateBody().
     *
     * @param array $body complete POS link settings
     *
     * @return array normalised response
     */
    public static function updatePosLink(array $body): array
    {
        return self::sendRequest(self::getApiUrl() . '/pos', $body, 'PUT');
    }

    /**
     * Create a hosted payment link for an order.
     *
     * Sent once (POST is never retried), so a slow response can never
     * create a second payment link for the same order.
     *
     * @param array $body payment link request body
     *
     * @return array normalised response
     */
    public static function generatePosLink(array $body): array
    {
        return self::sendRequest(self::getApiUrl() . '/pos/generate-link', $body, 'POST');
    }

    /**
     * Refund all or part of a payment.
     *
     * Sent once (POST is never retried), so a timeout can never refund twice;
     * an invalid payment ID is refused without calling the API.
     *
     * @param mixed $paymentId mobipaid payment ID
     * @param array $body refund request body (email and amount)
     *
     * @return array normalised response
     */
    public static function doRefund($paymentId, array $body): array
    {
        if (!Security::isValidPaymentId($paymentId)) {
            return self::errorResponse('Invalid payment ID.');
        }

        return self::sendRequest(self::getApiUrl() . '/refunds/' . rawurlencode((string) $paymentId), $body, 'POST');
    }

    /**
     * Get the details of one payment.
     *
     * The payment ID is validated and URL-encoded before it is placed in the path;
     * an invalid ID is refused without calling the API.
     *
     * @param mixed $paymentId mobipaid payment ID
     *
     * @return array normalised response
     */
    public static function getPayment($paymentId): array
    {
        if (!Security::isValidPaymentId($paymentId)) {
            return self::errorResponse('Invalid payment ID.');
        }

        return self::sendRequest(self::getApiUrl() . '/payments/' . rawurlencode((string) $paymentId));
    }

    /**
     * Tell whether a URL is an https URL on an allowed Mobipaid host.
     *
     * URLs with user info or an explicit port are refused too,
     * so the bearer token can only ever be sent to Mobipaid.
     *
     * @param string $url URL to check
     *
     * @return bool true when the URL may be called
     */
    public static function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && 'https' === strtolower($parts['scheme'] ?? '')
            && in_array(strtolower($parts['host'] ?? ''), self::ALLOWED_HOSTS, true)
            && !isset($parts['port'])
            && !isset($parts['user']);
    }

    /**
     * Read the error message from an API response, escaped for HTML.
     *
     * The API uses "message" or "error_message"; a request that never
     * completed (code 0) has no message from Mobipaid.
     *
     * @param array $response normalised response
     *
     * @return string escaped plain text, or an empty string
     */
    public static function errorMessage(array $response): string
    {
        if (0 === $response['response']['code']) {
            return '';
        }

        foreach (['message', 'error_message'] as $field) {
            $message = Security::plainText($response['body'][$field] ?? '');
            if ('' !== $message) {
                return htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
            }
        }

        return '';
    }

    /**
     * Build a normalised error response.
     *
     * Uses status code 0, so callers can tell a request that never
     * completed from an HTTP error returned by Mobipaid.
     *
     * @param string $message error message
     *
     * @return array normalised response with the message in the body
     */
    private static function errorResponse(string $message): array
    {
        return ['response' => ['code' => 0], 'body' => ['message' => $message]];
    }
}

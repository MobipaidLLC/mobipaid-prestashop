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
 * Authenticates payment webhooks and hands the result to the processor.
 *
 * Rate limited per IP and size limited; a payment is trusted only
 * after the HMAC token in the URL matches.
 *
 * @since 1.1.0
 */
class Webhook
{
    /**
     * Largest webhook body accepted, in bytes.
     */
    public const MAX_BODY_BYTES = 65536;

    /**
     * Failed webhook attempts allowed per IP within the window.
     */
    public const MAX_FAILURES = 20;

    /**
     * Length of the failure window in seconds.
     */
    public const FAILURE_WINDOW = 900;

    /**
     * Reason phrases of the HTTP statuses the webhook answers with.
     */
    public const STATUS_TEXT = [
        200 => 'OK',
        400 => 'Bad Request',
        403 => 'Forbidden',
        413 => 'Payload Too Large',
        422 => 'Unprocessable Entity',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
    ];

    /**
     * Payment records.
     *
     * @var PaymentRepository
     */
    private $repository;

    /**
     * Applies results to orders.
     *
     * @var PaymentProcessor
     */
    private $processor;

    /**
     * Writes redacted messages to the PrestaShop logs.
     *
     * @var Logger
     */
    private $logger;

    /**
     * Create the webhook handler.
     *
     * Built by the module for the
     * paymentResponse front controller.
     *
     * @param PaymentRepository $repository payment records
     * @param PaymentProcessor $processor applies results to orders
     * @param Logger $logger logger
     *
     * @return void
     */
    public function __construct(PaymentRepository $repository, PaymentProcessor $processor, Logger $logger)
    {
        $this->repository = $repository;
        $this->processor = $processor;
        $this->logger = $logger;
    }

    /**
     * Handle one webhook request.
     *
     * Mobipaid sends the webhook again after a 500;
     * every other answer is final.
     *
     * @param array $query URL parameters (id_cart and mp_token)
     * @param array $post form fields
     * @param string $body raw request body
     * @param string $clientIp client IP address
     *
     * @return int HTTP status: 200, 400, 403, 413, 422, 429 or 500
     */
    public function handle(array $query, array $post, string $body, string $clientIp): int
    {
        if ($this->repository->isRateLimited($clientIp, self::MAX_FAILURES)) {
            $this->logger->warning('Mobipaid webhook rejected: too many failed attempts from ' . $clientIp);

            return 429;
        }

        if (strlen($body) > self::MAX_BODY_BYTES) {
            $this->logger->warning('Mobipaid webhook rejected: body larger than ' . self::MAX_BODY_BYTES . ' bytes');

            return 413;
        }

        $cartId = $this->authenticate($query);
        if (null === $cartId) {
            $this->repository->recordFailure($clientIp, self::FAILURE_WINDOW);
            $this->logger->warning('Mobipaid webhook rejected from ' . $clientIp . ': unknown payment or invalid token');

            return 403;
        }

        $payload = $this->parsePayload($post, $body);
        if (null === $payload) {
            $this->logger->warning('Mobipaid webhook rejected for cart #' . $cartId . ': payload is not valid JSON');

            return 400;
        }

        $this->logger->info('Mobipaid webhook received for cart #' . $cartId, $payload);

        return $this->processor->apply($cartId, $this->normalisePayload($payload));
    }

    /**
     * Check the cart ID and token of a webhook URL.
     *
     * The token is compared in constant time; payments copied from
     * version 1.0.x have no secret and are always refused.
     *
     * @param array $query URL parameters
     *
     * @return int|null cart ID, or null when it is unknown or the token is wrong
     */
    private function authenticate(array $query): ?int
    {
        $cartId = $query['id_cart'] ?? '';
        $payment = Security::isValidId($cartId) ? $this->repository->findByCart((int) $cartId) : null;
        if (null === $payment || '' === $payment['secret_key']) {
            return null;
        }

        $expected = Security::webhookToken(
            (string) (int) $cartId,
            $payment['currency'],
            $payment['reference'],
            $payment['secret_key']
        );

        return Security::verifyWebhookToken($query['mp_token'] ?? null, $expected) ? (int) $cartId : null;
    }

    /**
     * Read the payment result from the request.
     *
     * Mobipaid posts {"response": "<JSON string>"} as form data or JSON;
     * a body that is the result object itself is accepted too.
     *
     * @param array $post form fields
     * @param string $body raw request body
     *
     * @return array|null decoded payload, or null when it is not a JSON object
     */
    private function parsePayload(array $post, string $body): ?array
    {
        $response = $post['response'] ?? null;

        if (null === $response && '' !== $body) {
            $decoded = json_decode($body, true, 32);
            $response = is_array($decoded) && array_key_exists('response', $decoded) && !isset($decoded['status'])
                ? $decoded['response']
                : $decoded;
        }

        if (is_string($response)) {
            $response = json_decode($response, true, 32);
        }

        return is_array($response) ? $response : null;
    }

    /**
     * Pick the payment fields out of the webhook payload.
     *
     * Top-level fields win over the nested `response` object; non-scalar values are dropped,
     * status and currency are upper-cased and the message is reduced to plain text.
     *
     * @param array $payload decoded payload
     *
     * @return array normalised result with status, payment_id, currency, amount and message
     */
    private function normalisePayload(array $payload): array
    {
        $nested = is_array($payload['response'] ?? null) ? $payload['response'] : [];

        return [
            'status' => strtoupper($this->scalar($payload['status'] ?? $payload['result'] ?? '')),
            'payment_id' => $this->scalar($payload['payment_id'] ?? $nested['id'] ?? ''),
            'currency' => strtoupper($this->scalar($payload['currency'] ?? $nested['currency'] ?? '')),
            'amount' => $this->scalar($payload['amount'] ?? $nested['amount'] ?? ''),
            'message' => Security::plainText($payload['message'] ?? $payload['result_description'] ?? ''),
        ];
    }

    /**
     * Turn a payload value into a trimmed string.
     *
     * Arrays and objects become an empty string, so they
     * can never reach the order as data.
     *
     * @param mixed $value payload value
     *
     * @return string trimmed string
     */
    private function scalar($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}

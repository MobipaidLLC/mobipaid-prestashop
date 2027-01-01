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
 * Validation, webhook token and log redaction helpers.
 *
 * Pure functions with no PrestaShop dependencies, shared by the controllers,
 * the models and the API client so every input is checked the same way.
 *
 * @since 1.1.0
 */
class Security
{
    /**
     * Text that replaces a redacted value.
     */
    public const REDACTED = '[REDACTED]';

    /**
     * Normalised key names whose values are always redacted.
     * Keys are lower-cased and stripped of non-alphanumerics before matching.
     */
    private const SENSITIVE_KEYS_EXACT = [
        'pan',
        'pin',
        'accesskey',
        'apikey',
        'expiry',
        'expirydate',
        'expmonth',
        'expyear',
        'trackdata',
        'telephone',
        'fax',
    ];

    /**
     * Key fragments that mark a key as sensitive wherever they appear in it.
     */
    private const SENSITIVE_KEY_FRAGMENTS = [
        'token',
        'secret',
        'password',
        'authorization',
        'cookie',
        'cardnumber',
        'cvv',
        'cvc',
        'email',
        'phone',
        'address',
        'firstname',
        'lastname',
    ];

    /**
     * Build the webhook token sent to Mobipaid in the response URL.
     *
     * HMAC-SHA256 keyed with the per-order secret, so the token cannot be forged
     * without the secret and is not open to length-extension attacks.
     *
     * @param string $subject what the token is for: the cart ID, or "return-" and the cart ID
     * @param string $currency order currency (ISO 4217)
     * @param string $reference mobipaid reference stored for the payment
     * @param string $secretKey per-order random secret
     *
     * @return string 64 character lowercase hex digest
     */
    public static function webhookToken(string $subject, string $currency, string $reference, string $secretKey): string
    {
        return hash_hmac('sha256', $subject . '|' . strtoupper($currency) . '|' . $reference, $secretKey);
    }

    /**
     * Compare a received token with the expected token in constant time.
     *
     * Empty or malformed values never match, so a missing secret
     * cannot be bypassed with an empty token.
     *
     * @param mixed $provided token received in the request
     * @param string $expected expected token
     *
     * @return bool true when both tokens are well formed and equal
     */
    public static function verifyWebhookToken($provided, string $expected): bool
    {
        return self::isWellFormedToken($provided)
            && self::isWellFormedToken($expected)
            && hash_equals($expected, $provided);
    }

    /**
     * Check the shape of a webhook token.
     *
     * Only 64 character lowercase hex (HMAC-SHA256) is accepted;
     * anything else is rejected before any comparison is made.
     *
     * @param mixed $token value to check
     *
     * @return bool true when the value is a well formed token
     */
    public static function isWellFormedToken($token): bool
    {
        return is_string($token) && 1 === preg_match('/^[a-f0-9]{64}$/D', $token);
    }

    /**
     * Create a random per-order webhook secret.
     *
     * 16 bytes from the CSPRNG, hex encoded, so nobody can guess
     * the webhook token of an order.
     *
     * @return string 32 character lowercase hex secret
     */
    public static function generateSecret(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Check a Mobipaid payment ID.
     *
     * IDs are placed in API URL paths and SQL, so only letters, digits, dot,
     * underscore and dash are allowed (1 to 64 characters).
     *
     * @param mixed $paymentId value to check
     *
     * @return bool true when the value is a safe ID
     */
    public static function isValidPaymentId($paymentId): bool
    {
        if (is_int($paymentId)) {
            $paymentId = (string) $paymentId;
        }

        return is_string($paymentId) && 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $paymentId);
    }

    /**
     * Check a PrestaShop ID received in a URL.
     *
     * IDs are positive integers; leading zeros, signs
     * and anything longer than 10 digits are refused.
     *
     * @param mixed $id value to check
     *
     * @return bool true when the value is a safe ID
     */
    public static function isValidId($id): bool
    {
        if (is_int($id)) {
            $id = (string) $id;
        }

        return is_string($id) && 1 === preg_match('/^[1-9][0-9]{0,9}$/D', $id);
    }

    /**
     * Compare two money amounts at the given precision.
     *
     * Both values are rounded to minor units first, so float noise
     * such as 10.1 + 0.2 never causes a false mismatch.
     *
     * @param mixed $amountA first amount
     * @param mixed $amountB second amount
     * @param int $decimals number of decimals of the currency
     *
     * @return bool true when both are numeric and equal
     */
    public static function amountsMatch($amountA, $amountB, int $decimals = 2): bool
    {
        if (!is_numeric($amountA) || !is_numeric($amountB)) {
            return false;
        }

        $factor = 10 ** max(0, $decimals);

        return (int) round((float) $amountA * $factor) === (int) round((float) $amountB * $factor);
    }

    /**
     * Check the format of a Mobipaid access key.
     *
     * Keys are sent in the Authorization header, so only token-safe
     * characters are allowed (8 to 512 characters).
     *
     * @param mixed $accessKey value to check
     *
     * @return bool true when the value looks like an access key
     */
    public static function isValidAccessKey($accessKey): bool
    {
        return is_string($accessKey) && 1 === preg_match('/^[A-Za-z0-9._-]{8,512}$/D', $accessKey);
    }

    /**
     * Tell whether an access key belongs to the Mobipaid sandbox.
     *
     * Sandbox keys start with mp_test_; every other key is sent
     * to the live API.
     *
     * @param string $accessKey access key
     *
     * @return bool true for a sandbox key
     */
    public static function isTestKey(string $accessKey): bool
    {
        return 0 === strpos($accessKey, 'mp_test_');
    }

    /**
     * Check that a URL is an absolute https URL.
     *
     * Used for the payment page URL returned by the API before the
     * customer is redirected to it.
     *
     * @param mixed $url value to check
     *
     * @return bool true for an https URL with a host
     */
    public static function isHttpsUrl($url): bool
    {
        if (!is_string($url) || strlen($url) > 2048) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && 'https' === strtolower($parts['scheme'] ?? '')
            && '' !== ($parts['host'] ?? '')
            && !isset($parts['user']);
    }

    /**
     * Turn a gateway message into short plain text.
     *
     * Tags and control characters are removed and the result is cut
     * to 255 characters, so it is safe to store in order comments.
     *
     * @param mixed $message message from the gateway
     *
     * @return string plain text message, or an empty string
     */
    public static function plainText($message): string
    {
        if (!is_scalar($message)) {
            return '';
        }

        $text = strip_tags((string) $message);
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return mb_substr(trim($text), 0, 255);
    }

    /**
     * Remove secrets, card data and personal data before logging.
     *
     * Arrays and JSON strings are walked recursively; sensitive keys are
     * replaced and free text has card numbers and keys masked.
     *
     * @param mixed $data value to redact
     *
     * @return mixed redacted copy of the value
     */
    public static function redact($data)
    {
        if (is_object($data)) {
            $data = get_object_vars($data);
        }

        if (is_array($data)) {
            $clean = [];
            foreach ($data as $key => $value) {
                $clean[$key] = (is_string($key) && self::isSensitiveKey($key)) ? self::REDACTED : self::redact($value);
            }

            return $clean;
        }

        if (!is_string($data)) {
            return $data;
        }

        $trimmed = ltrim($data);
        if ('' !== $trimmed && ('{' === $trimmed[0] || '[' === $trimmed[0])) {
            $decoded = json_decode($data, true);
            if (is_array($decoded)) {
                return self::redact($decoded);
            }
        }

        return self::redactText($data);
    }

    /**
     * Tell whether an array key names a sensitive value.
     *
     * The key is lower-cased and stripped of non-alphanumerics, so
     * access_key, Access-Key and accessKey are all matched.
     *
     * @param string $key array key
     *
     * @return bool true when the value must be redacted
     */
    private static function isSensitiveKey(string $key): bool
    {
        $normalised = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));

        if (in_array($normalised, self::SENSITIVE_KEYS_EXACT, true)) {
            return true;
        }

        foreach (self::SENSITIVE_KEY_FRAGMENTS as $fragment) {
            if (false !== strpos($normalised, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redact secrets and card numbers inside free text.
     *
     * Card numbers (13 to 19 digits) keep their last 4 digits; webhook tokens,
     * Mobipaid access keys and bearer tokens are replaced completely.
     *
     * @param string $text text to redact
     *
     * @return string redacted text
     */
    private static function redactText(string $text): string
    {
        $text = (string) preg_replace_callback(
            '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/',
            static function (array $match): string {
                $digits = (string) preg_replace('/\D/', '', $match[0]);

                return '[PAN ****' . substr($digits, -4) . ']';
            },
            $text
        );

        $patterns = [
            '#(mp_token[=/])[^&/\s"\'<>]+#i' => '$1' . self::REDACTED,
            '/\bmp_(live|test)_[A-Za-z0-9._-]+/' => 'mp_$1_' . self::REDACTED,
            '#(Bearer\s+)[A-Za-z0-9._~+/=-]+#i' => '$1' . self::REDACTED,
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }
}

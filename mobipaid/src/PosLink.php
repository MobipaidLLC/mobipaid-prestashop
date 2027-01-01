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
 * Pure helpers for the POS link settings returned by GET /pos.
 *
 * PUT /pos replaces every setting and resets the ones left out,
 * so the update body always repeats the current settings.
 *
 * @since 1.1.0
 */
class PosLink
{
    /**
     * Settings copied from GET /pos into the PUT /pos body, as the API names them.
     */
    public const KEPT_FIELDS = [
        'redirect_url',
        'response_url',
        'cancel_url',
        'tax_id',
        'payment_methods',
        'tip_enabled',
        'moto_enabled',
        'share_button_enabled',
        'auto_generate_ref_number',
        'ref_number_prefix',
        'ref_number_suffix',
        'repeat_payment',
    ];

    /**
     * Custom checkout fields; GET /pos returns them in a shape PUT cannot take back.
     */
    public const CUSTOM_FIELDS = ['additional_info', 'additional_info_text', 'additional_info_dropdown'];

    /**
     * Turn a currency list into unique ISO 4217 codes.
     *
     * Accepts arrays and comma-separated strings ("ZAR,EUR"); anything that
     * is not a three-letter code is dropped.
     *
     * @param mixed $currencies currency codes
     *
     * @return string[] upper-case codes in their original order
     */
    public static function normalizeCurrencies($currencies): array
    {
        $codes = [];

        foreach ((array) $currencies as $item) {
            if (!is_string($item)) {
                continue;
            }

            foreach (explode(',', $item) as $code) {
                $code = strtoupper(trim($code));
                if (1 === preg_match('/^[A-Z]{3}$/D', $code)) {
                    $codes[$code] = $code;
                }
            }
        }

        return array_values($codes);
    }

    /**
     * List the store currencies the POS link does not accept yet.
     *
     * Both lists are normalised first, so "ZAR,EUR" and ["ZAR", "EUR"]
     * count as the same currencies.
     *
     * @param array $posLink GET /pos response body
     * @param array $currencies store currencies
     *
     * @return string[] missing codes, empty when the POS link accepts them all
     */
    public static function missingCurrencies(array $posLink, array $currencies): array
    {
        $accepted = self::normalizeCurrencies($posLink['currency'] ?? []);

        return array_values(array_diff(self::normalizeCurrencies($currencies), $accepted));
    }

    /**
     * Tell whether the POS link has custom checkout fields.
     *
     * Updating such a link could drop the fields' "required" flag, so the
     * merchant has to add the currency in Mobipaid instead.
     *
     * @param array $posLink GET /pos response body
     *
     * @return bool true when any custom field is set
     */
    public static function hasCustomFields(array $posLink): bool
    {
        foreach (self::CUSTOM_FIELDS as $field) {
            if (!empty($posLink[$field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the PUT /pos body: the current settings plus the missing currencies.
     *
     * Settings that GET /pos returned as null are left out; the API then
     * stores its default for them.
     *
     * @param array $posLink GET /pos response body
     * @param array $missing currencies to add
     *
     * @return array request body
     */
    public static function updateBody(array $posLink, array $missing): array
    {
        $body = [];

        foreach (self::KEPT_FIELDS as $field) {
            if (isset($posLink[$field])) {
                $body[$field] = $posLink[$field];
            }
        }

        $accepted = self::normalizeCurrencies($posLink['currency'] ?? []);
        $body['currency'] = self::normalizeCurrencies(array_merge($accepted, $missing));

        return $body;
    }
}

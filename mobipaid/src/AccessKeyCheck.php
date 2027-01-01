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
 * Checks an access key with Mobipaid before the settings are saved.
 *
 * Also makes sure the merchant's POS link exists and
 * accepts every currency the store sells in.
 *
 * @since 1.1.0
 */
class AccessKeyCheck
{
    /**
     * GET /pos codes that end the check: no response, bad key or suspended account.
     */
    private const FINAL_CODES = [0, 401, 403];

    /**
     * Mobipaid module, used for texts.
     *
     * @var \Mobipaid
     */
    private $module;

    /**
     * Create the check.
     *
     * Built by the module when an employee
     * saves the settings.
     *
     * @param \Mobipaid $module mobipaid module
     *
     * @return void
     */
    public function __construct(\Mobipaid $module)
    {
        $this->module = $module;
    }

    /**
     * Check a key and prepare the POS link of its account.
     *
     * Creates the POS link when none exists and adds the store
     * currencies it does not accept yet.
     *
     * @param string $accessKey access key about to be saved
     * @param string[] $currencies store currencies (ISO 4217)
     *
     * @return string translated error, or an empty string when the key may be saved
     */
    public function run(string $accessKey, array $currencies): string
    {
        if (!Security::isValidAccessKey($accessKey)) {
            return $this->module->text('error_access_key');
        }

        Api::configure($accessKey);
        $check = Api::getPosLink();
        if (200 === $check['response']['code']) {
            return $this->addMissingCurrencies($check['body'], $currencies);
        }

        // No point creating a POS link for a key the API refused or could not check.
        if (in_array($check['response']['code'], self::FINAL_CODES, true)) {
            return $this->keyError($check);
        }

        $result = Api::createDefaultPosLink(PosLink::normalizeCurrencies($currencies) ?: ['ZAR', 'USD', 'EUR']);

        return 200 === $result['response']['code'] ? '' : $this->keyError($result);
    }

    /**
     * Add store currencies that the merchant's POS link does not accept yet.
     *
     * A POS link with custom checkout fields is left alone, because PUT /pos
     * could drop their settings; the merchant adds the currency in Mobipaid.
     *
     * @param array $posLink GET /pos response body
     * @param string[] $currencies store currencies
     *
     * @return string translated error, or an empty string
     */
    private function addMissingCurrencies(array $posLink, array $currencies): string
    {
        $missing = PosLink::missingCurrencies($posLink, $currencies);
        if (!$missing) {
            return '';
        }

        $list = implode(', ', $missing);
        if (PosLink::hasCustomFields($posLink)) {
            return sprintf($this->module->text('error_pos_currency'), $list);
        }

        $result = Api::updatePosLink(PosLink::updateBody($posLink, $missing));
        if (200 === $result['response']['code']) {
            return '';
        }

        $message = Api::errorMessage($result);

        return '' === $message
            ? sprintf($this->module->text('error_pos_currency'), $list)
            : sprintf($this->module->text('error_pos_update'), $list, $message);
    }

    /**
     * Build the error for a failed Mobipaid API response.
     *
     * Shows the API's own message when there is one; a network error
     * or an empty message gets the generic "could not be checked" text.
     *
     * @param array $result normalised API response
     *
     * @return string translated error
     */
    private function keyError(array $result): string
    {
        $message = Api::errorMessage($result);

        return '' === $message
            ? $this->module->text('error_access_key_check')
            : sprintf($this->module->text('error_access_key_rejected'), $message);
    }
}

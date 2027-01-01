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
 * A refund that did not happen.
 *
 * The message is translated and safe to show
 * to the employee who asked for the refund.
 *
 * @since 1.1.0
 */
class RefundException extends \RuntimeException {}

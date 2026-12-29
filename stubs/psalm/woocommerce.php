<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

/*
 * For Psalm alone, over php-stubs/woocommerce-stubs: WooCommerce gives these properties no first value, so they are null
 * until a gateway or a filter sets them.
 */

abstract class WC_Payment_Gateway extends WC_Settings_API
{
    /** @var string|null */
    public $order_button_text = null;
    /** @var string|null */
    public $description = null;
    /** @var bool|null */
    public $chosen = null;
    /** @var array<array-key, mixed>|null */
    public $countries = null;
    /** @var string|null */
    public $availability = null;
    /** @var string|null */
    public $icon = null;
}

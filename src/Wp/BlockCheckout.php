<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use WC_Order;
use WP_REST_Request;

/**
 * The block checkout, which has its own ways for what Shop and TermsGateway do in the classic one: a company buyer picks
 * the location to ship to in an additional checkout field, the order records the company from the checkout's request, and
 * paying on account is registered with the blocks.
 */
final class BlockCheckout
{
    /** The additional checkout field's ID. */
    private const FIELD = 'wp-woo-b2b-companies/location';

    public static function register(): void
    {
        add_action('woocommerce_init', self::field(...));
        add_action('woocommerce_store_api_checkout_update_order_from_request', self::mark(...), 10, 2);
        add_action('woocommerce_blocks_payment_method_type_registration', static function (mixed $registry): void {
            if ($registry instanceof PaymentMethodRegistry) {
                $registry->register(new TermsBlock());
            }
        });
    }

    /** Only for a buyer whose company has locations: nobody else has anything to choose. */
    public static function field(): void
    {
        [, $company] = Buyer::of(get_current_user_id());
        if ($company === null || $company->locations === []) {
            return;
        }
        $options = [];
        foreach (Shop::locations($company) as $key => $label) {
            $options[] = ['value' => $key, 'label' => $label];
        }
        woocommerce_register_additional_checkout_field([
            'id' => self::FIELD,
            'label' => Shop::locationLabel($company),
            'location' => 'order',
            'type' => 'select',
            'required' => true,
            'options' => $options,
        ]);
    }

    public static function mark(mixed $order, mixed $request): void
    {
        $fields = $request instanceof WP_REST_Request ? $request->get_param('additional_fields') : null;
        $location = is_array($fields) && is_string($fields[self::FIELD] ?? null) ? $fields[self::FIELD] : '';
        if ($order instanceof WC_Order) {
            Shop::mark($order, $location);
        }
    }
}

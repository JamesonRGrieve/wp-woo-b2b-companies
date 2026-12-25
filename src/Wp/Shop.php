<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use WC_Order;
use WC_Product;
use WooB2bCompanies\Company;

/**
 * Enforcement on the shop, for the signed-in buyer: their price list prices every product (cached prices vary
 * by list); products outside their catalog are hidden, can't be bought, and their pages are not found; a
 * tax-exempt company or group pays no tax; a company buyer picks which of its locations to ship to; and the order
 * records the company and location.
 */
final class Shop
{
    /** Order meta: the company and location an order was placed for. */
    public const ORDER_COMPANY = '_wcb2b_company';
    public const ORDER_LOCATION = '_wcb2b_location';
    private const FIELD = 'wcb2b_location';
    /** Session: this plugin made the visitor tax-exempt. */
    private const EXEMPTED = 'wcb2b_exempted';
    private const DOMAIN = 'wp-woo-b2b-companies';

    public static function register(): void
    {
        foreach (['woocommerce_product_get_price', 'woocommerce_product_variation_get_price', 'woocommerce_product_get_regular_price', 'woocommerce_product_variation_get_regular_price', 'woocommerce_variation_prices_price', 'woocommerce_variation_prices_regular_price'] as $hook) {
            add_filter($hook, self::price(...), 30, 2);
        }
        foreach (['woocommerce_product_get_sale_price', 'woocommerce_product_variation_get_sale_price', 'woocommerce_variation_prices_sale_price'] as $hook) {
            add_filter($hook, self::salePrice(...), 30, 2);
        }
        add_filter('woocommerce_get_variation_prices_hash', self::priceHash(...));
        add_filter('woocommerce_product_is_visible', self::visible(...), 30, 2);
        add_filter('woocommerce_is_purchasable', self::purchasable(...), 30, 2);
        add_action('template_redirect', self::hidePage(...));
        add_action('woocommerce_before_calculate_totals', self::taxExempt(...), 5);
        add_action('woocommerce_after_checkout_billing_form', self::locationField(...));
        add_action('woocommerce_after_checkout_validation', self::validateLocation(...), 10, 2);
        add_action('woocommerce_checkout_create_order', self::markOrder(...));
    }

    /** The price list's price, from the product's own (unfiltered) price. */
    public static function price(mixed $price, mixed $product): mixed
    {
        $list = Buyer::priceList();
        if ($list === null || !$product instanceof WC_Product || !is_numeric($price)) {
            return $price;
        }
        $base = $product->get_regular_price('edit');

        return (string) $list->price($product->get_id(), $product->get_parent_id(), is_numeric($base) ? (float) $base : (float) $price, Same::products($product->get_id(), $product->get_parent_id()));
    }

    /** A buyer with a price list pays the list price, not the public sale price. */
    public static function salePrice(mixed $price, mixed $product): mixed
    {
        return Buyer::priceList() !== null && $product instanceof WC_Product ? '' : $price;
    }

    /** @return array<array-key, mixed>|mixed */
    public static function priceHash(mixed $hash): mixed
    {
        if (is_array($hash)) {
            $terms = Buyer::terms();
            $hash[] = 'wcb2b:' . $terms->priceListId;
        }

        return $hash;
    }

    public static function visible(mixed $visible, mixed $productId): mixed
    {
        $product = is_numeric($productId) ? wc_get_product((int) $productId) : null;

        return $visible === true && $product instanceof WC_Product ? Buyer::allows($product) : $visible;
    }

    public static function purchasable(mixed $purchasable, mixed $product): mixed
    {
        return $purchasable === true && $product instanceof WC_Product ? Buyer::allows($product) : $purchasable;
    }

    /** A product outside the buyer's catalog has no page for them. */
    public static function hidePage(): void
    {
        if (!is_singular('product')) {
            return;
        }
        $product = wc_get_product((int) get_queried_object_id());
        if ($product instanceof WC_Product && !Buyer::allows($product)) {
            global $wp_query;
            if ($wp_query instanceof \WP_Query) {
                $wp_query->set_404();
            }
            status_header(404);
            nocache_headers();
        }
    }

    public static function taxExempt(): void
    {
        $customer = WC()->customer;
        $session = WC()->session;
        $exempt = Buyer::terms()->taxExempt;
        if ($exempt && !$customer->get_is_vat_exempt()) {
            $customer->set_is_vat_exempt(true);
            $session->set(self::EXEMPTED, true);
        } elseif (!$exempt && $session->get(self::EXEMPTED) === true) {
            // The terms changed while the buyer was shopping; an exemption from elsewhere is left alone.
            $customer->set_is_vat_exempt(false);
            $session->set(self::EXEMPTED, null);
        }
    }

    /** A company buyer's choice of the company's locations to ship to. */
    public static function locationField(): void
    {
        [, $company] = Buyer::of(get_current_user_id());
        if ($company === null || $company->locations === []) {
            return;
        }
        woocommerce_form_field(self::FIELD, [
            'type' => 'select',
            'label' => self::locationLabel($company),
            'required' => true,
            'options' => self::locations($company),
        ]);
    }

    /** @return array<string, string> each location's name and address, by its key */
    public static function locations(Company $company): array
    {
        $options = [];
        foreach ($company->locations as $location) {
            $options[$location->key] = $location->name . ($location->address === [] ? '' : ' — ' . implode(', ', array_filter([$location->address['address_1'] ?? '', $location->address['city'] ?? ''])));
        }

        return $options;
    }

    public static function locationLabel(Company $company): string
    {
        /* translators: %s: company name */
        return sprintf(__('Ship to a location of %s', self::DOMAIN), $company->name);
    }

    public static function validateLocation(mixed $data, mixed $errors): void
    {
        [, $company] = Buyer::of(get_current_user_id());
        if ($company === null || $company->locations === [] || !$errors instanceof \WP_Error) {
            return;
        }
        if ($company->location(self::postedLocation()) === null) {
            $errors->add('wcb2b_location', __('Choose one of your company\'s locations.', self::DOMAIN));
        }
    }

    public static function markOrder(mixed $order): void
    {
        if ($order instanceof WC_Order) {
            self::mark($order, self::postedLocation());
        }
    }

    /** The order records its company and location; the location's address becomes the shipping address. */
    public static function mark(WC_Order $order, string $key): void
    {
        [$companyId, $company] = Buyer::of(get_current_user_id());
        if ($company === null) {
            return;
        }
        $order->update_meta_data(self::ORDER_COMPANY, (string) $companyId);
        $location = $company->location($key);
        if ($location !== null) {
            $order->update_meta_data(self::ORDER_LOCATION, $location->key);
            if ($location->address !== []) {
                $order->set_address(['company' => $company->name] + $location->address, 'shipping');
            }
        }
        if ($company->taxId !== '') {
            $order->update_meta_data('_wcb2b_tax_id', $company->taxId);
        }
    }

    private static function postedLocation(): string
    {
        // WooCommerce verified the checkout nonce.
        return isset($_POST[self::FIELD]) && is_string($_POST[self::FIELD]) ? sanitize_key($_POST[self::FIELD]) : '';
    }
}

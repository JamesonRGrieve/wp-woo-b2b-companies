<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use InvalidArgumentException;
use WC_Product;
use WooB2bCompanies\Catalog;
use WooB2bCompanies\Company;
use WooB2bCompanies\Group;
use WooB2bCompanies\Lines;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;
use WP_Post;
use WP_User;

/**
 * The admin under WooCommerce: an editor for each record type (companies with buyers, locations, group, tax ID
 * and terms; groups with terms; price lists with a discount and fixed prices; catalogs with products and
 * categories), and each user's company and group on their profile. A record that can't be saved keeps its old
 * values and says why.
 */
final class Admin
{
    private const NONCE = 'wcb2b_admin';
    private const NOTICE = 'wcb2b_admin_notice_';
    private const DOMAIN = 'wp-woo-b2b-companies';

    public static function register(): void
    {
        foreach ([Store::COMPANY, Store::GROUP, Store::PRICE_LIST, Store::CATALOG] as $type) {
            add_action('add_meta_boxes_' . $type, static fn(WP_Post $post) => add_meta_box('wcb2b-' . $type, __('Settings', self::DOMAIN), self::box(...), null, 'normal', 'high'));
            add_action('save_post_' . $type, self::save(...), 10, 2);
        }
        add_action('admin_notices', self::notice(...));
        add_action('show_user_profile', self::userFields(...));
        add_action('edit_user_profile', self::userFields(...));
        add_action('personal_options_update', self::saveUser(...));
        add_action('edit_user_profile_update', self::saveUser(...));
    }

    public static function box(WP_Post $post): void
    {
        wp_nonce_field(self::NONCE, '_wcb2b_nonce');
        $record = Store::get($post->post_type, $post->ID);
        echo '<table class="form-table"><tbody>';
        match ($post->post_type) {
            Store::COMPANY => self::companyFields($record instanceof Company ? $record : null),
            Store::GROUP => self::termsFields($record instanceof Group ? $record->terms : new Terms(), true),
            Store::PRICE_LIST => self::priceListFields($record instanceof PriceList ? $record : null),
            default => self::catalogFields($record instanceof Catalog ? $record : null),
        };
        if ($record !== null && $record->externalId !== null) {
            self::row('', __('Mirrored from', self::DOMAIN), '<code>' . esc_html($record->externalId) . '</code>');
        }
        echo '</tbody></table>';
    }

    public static function save(mixed $id, mixed $post): void
    {
        if (!is_int($id) || !$post instanceof WP_Post || !isset($_POST['_wcb2b_nonce']) || !is_string($_POST['_wcb2b_nonce'])
            || wp_verify_nonce(sanitize_key($_POST['_wcb2b_nonce']), self::NONCE) === false || !current_user_can('edit_post', $id)
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }
        $form = isset($_POST['wcb2b']) && is_array($_POST['wcb2b']) ? wp_unslash($_POST['wcb2b']) : [];
        $text = static fn(string $key): string => is_string($form[$key] ?? null) ? sanitize_textarea_field($form[$key]) : '';
        $ids = static fn(string $key): array => is_array($form[$key] ?? null) ? array_values(array_filter(array_map(static fn(mixed $v): int => is_numeric($v) ? (int) $v : 0, $form[$key]))) : [];
        $current = Store::get($post->post_type, $id);
        $external = $current?->externalId;
        $name = $post->post_title === '' ? __('Untitled', self::DOMAIN) : $post->post_title;
        try {
            $record = match ($post->post_type) {
                Store::COMPANY => new Company($name, $ids('buyers'), Lines::locations($text('locations')), (int) $text('group'), self::terms($form), $text('tax_id'), $external),
                Store::GROUP => new Group($name, self::terms($form), $external),
                Store::PRICE_LIST => new PriceList($name, is_numeric($text('discount')) ? (float) $text('discount') : 0.0, Lines::prices($text('prices')), $external),
                default => new Catalog($name, $ids('products'), $ids('categories'), $external),
            };
            remove_action('save_post_' . $post->post_type, self::save(...));
            Store::save($record, $id);
        } catch (InvalidArgumentException $e) {
            set_transient(self::NOTICE . get_current_user_id(), $e->getMessage(), 60);
        }
    }

    public static function userFields(mixed $user): void
    {
        if (!$user instanceof WP_User || !current_user_can('edit_users')) {
            return;
        }
        wp_nonce_field(self::NONCE . $user->ID, '_wcb2b_user_nonce');
        $company = Store::userInt($user->ID, Store::USER_COMPANY);
        echo '<h2>' . esc_html__('Business customer', self::DOMAIN) . '</h2><table class="form-table"><tbody>';
        self::row('', __('Company', self::DOMAIN), $company > 0 ? '<a href="' . esc_url((string) get_edit_post_link($company)) . '">' . esc_html(get_the_title($company)) . '</a> ' . esc_html__('(set on the company)', self::DOMAIN) : esc_html__('None (add the user as a buyer on a company)', self::DOMAIN));
        self::row('wcb2b-user-group', __('Customer group', self::DOMAIN), self::select('wcb2b-user-group', 'wcb2b_group', Store::GROUP, Store::userInt($user->ID, Store::USER_GROUP)));
        echo '</tbody></table>';
    }

    public static function saveUser(mixed $userId): void
    {
        if (!is_int($userId) || !current_user_can('edit_users') || !isset($_POST['_wcb2b_user_nonce']) || !is_string($_POST['_wcb2b_user_nonce'])
            || wp_verify_nonce(sanitize_key($_POST['_wcb2b_user_nonce']), self::NONCE . $userId) === false) {
            return;
        }
        $group = isset($_POST['wcb2b_group']) && is_numeric($_POST['wcb2b_group']) ? (int) $_POST['wcb2b_group'] : 0;
        Store::setGroup($userId, $group > 0 && Store::group($group) !== null ? $group : 0);
    }

    public static function notice(): void
    {
        $key = self::NOTICE . get_current_user_id();
        $message = get_transient($key);
        if (is_string($message) && $message !== '') {
            delete_transient($key);
            echo '<div class="notice notice-error"><p>' . esc_html(sprintf(
                /* translators: %s: what is wrong */
                __('Not saved: %s', self::DOMAIN),
                $message,
            )) . '</p></div>';
        }
    }

    private static function companyFields(?Company $company): void
    {
        $buyers = '';
        foreach ($company === null ? [] : $company->buyers as $id) {
            $user = get_userdata($id);
            if ($user !== false) {
                $buyers .= '<option value="' . esc_attr((string) $id) . '" selected>' . esc_html($user->display_name . ' (' . $user->user_email . ')') . '</option>';
            }
        }
        self::row('wcb2b-buyers', __('Buyers', self::DOMAIN), '<select id="wcb2b-buyers" multiple class="wc-customer-search" style="min-width:20em" name="wcb2b[buyers][]" data-placeholder="' . esc_attr__('Customers', self::DOMAIN) . '">' . $buyers . '</select>');
        self::row('wcb2b-locations', __('Locations', self::DOMAIN), '<textarea id="wcb2b-locations" name="wcb2b[locations]" rows="4" class="large-text code">' . esc_textarea(Lines::formatLocations($company === null ? [] : $company->locations)) . '</textarea>'
            . '<p class="description">' . esc_html__('One per line: key | Name | street | city | state | postcode | country. For example: hq | Head office | 1 Main St | Toronto | ON | M5V 1A1 | CA', self::DOMAIN) . '</p>');
        self::row('wcb2b-group', __('Customer group', self::DOMAIN), self::select('wcb2b-group', 'wcb2b[group]', Store::GROUP, $company === null ? 0 : $company->groupId));
        self::row('wcb2b-tax-id', __('Tax ID', self::DOMAIN), '<input id="wcb2b-tax-id" type="text" name="wcb2b[tax_id]" value="' . esc_attr($company === null ? '' : $company->taxId) . '">');
        self::termsFields($company === null ? new Terms() : $company->terms, false);
    }

    private static function termsFields(Terms $terms, bool $isGroup): void
    {
        $inherit = $isGroup ? '' : ' ' . esc_html__('Empty: the group\'s.', self::DOMAIN);
        self::row('wcb2b-net', __('Payment terms (net days)', self::DOMAIN), '<input id="wcb2b-net" type="number" min="0" max="365" name="wcb2b[net_days]" value="' . esc_attr($terms->netDays === null ? '' : (string) $terms->netDays) . '" style="width:6em"> <span class="description">' . esc_html__('0: due on receipt. Empty: no terms, pays at checkout.', self::DOMAIN) . $inherit . '</span>');
        self::row('wcb2b-tax', __('Tax exempt', self::DOMAIN), '<label><input id="wcb2b-tax" type="checkbox" name="wcb2b[tax_exempt]" value="1"' . checked($terms->taxExempt, true, false) . '> ' . esc_html__('Orders are placed without tax', self::DOMAIN) . '</label>');
        self::row('wcb2b-list', __('Price list', self::DOMAIN), self::select('wcb2b-list', 'wcb2b[price_list]', Store::PRICE_LIST, $terms->priceListId));
        self::row('wcb2b-catalog', __('Catalog', self::DOMAIN), self::select('wcb2b-catalog', 'wcb2b[catalog]', Store::CATALOG, $terms->catalogId) . ' <span class="description">' . esc_html__('Only these products can be seen and bought. None: all.', self::DOMAIN) . '</span>');
    }

    private static function priceListFields(?PriceList $list): void
    {
        self::row('wcb2b-discount', __('Discount on everything else (%)', self::DOMAIN), '<input id="wcb2b-discount" type="number" min="0" max="100" step="0.01" name="wcb2b[discount]" value="' . esc_attr((string) ($list === null ? 0 : $list->discount)) . '" style="width:6em">');
        self::row('wcb2b-prices', __('Fixed prices', self::DOMAIN), '<textarea id="wcb2b-prices" name="wcb2b[prices]" rows="6" class="large-text code">' . esc_textarea(Lines::formatPrices($list === null ? [] : $list->prices)) . '</textarea>'
            . '<p class="description">' . esc_html__('One per line: product or variation ID: price. A variation without one takes its product\'s.', self::DOMAIN) . '</p>');
    }

    private static function catalogFields(?Catalog $catalog): void
    {
        $products = '';
        foreach ($catalog === null ? [] : $catalog->productIds as $id) {
            $product = wc_get_product($id);
            if ($product instanceof WC_Product) {
                $products .= '<option value="' . esc_attr((string) $id) . '" selected>' . esc_html(wp_strip_all_tags($product->get_formatted_name())) . '</option>';
            }
        }
        self::row('wcb2b-products', __('Products', self::DOMAIN), '<select id="wcb2b-products" multiple class="wc-product-search" style="min-width:20em" name="wcb2b[products][]" data-action="woocommerce_json_search_products" data-placeholder="' . esc_attr__('Products', self::DOMAIN) . '">' . $products . '</select>');
        $categories = '';
        $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
        foreach (is_array($terms) ? $terms : [] as $term) {
            $categories .= '<option value="' . esc_attr((string) $term->term_id) . '"' . (in_array($term->term_id, $catalog === null ? [] : $catalog->categoryIds, true) ? ' selected' : '') . '>' . esc_html($term->name) . '</option>';
        }
        self::row('wcb2b-categories', __('Categories', self::DOMAIN), '<select id="wcb2b-categories" multiple class="wc-enhanced-select" style="min-width:20em" name="wcb2b[categories][]">' . $categories . '</select>');
    }

    /** @param array<array-key, mixed> $form */
    private static function terms(array $form): Terms
    {
        $int = static fn(string $key): ?int => is_string($form[$key] ?? null) && is_numeric($form[$key]) ? (int) $form[$key] : null;

        return new Terms($int('net_days'), ($form['tax_exempt'] ?? '') === '1', $int('price_list') ?? 0, $int('catalog') ?? 0);
    }

    private static function select(string $id, string $name, string $type, int $current): string
    {
        $html = '<select id="' . esc_attr($id) . '" name="' . esc_attr($name) . '"><option value="0">' . esc_html__('None', self::DOMAIN) . '</option>';
        foreach (get_posts(['post_type' => $type, 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC']) as $post) {
            if ($post instanceof WP_Post) {
                $html .= '<option value="' . esc_attr((string) $post->ID) . '"' . selected($current, $post->ID, false) . '>' . esc_html($post->post_title) . '</option>';
            }
        }

        return $html . '</select>';
    }

    private static function row(string $for, string $label, string $field): void
    {
        echo '<tr><th scope="row">' . ($for === '' ? esc_html($label) : '<label for="' . esc_attr($for) . '">' . esc_html($label) . '</label>') . '</th><td>' . $field . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fields are escaped where built.
    }
}

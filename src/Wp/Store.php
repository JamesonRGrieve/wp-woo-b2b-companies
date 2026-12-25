<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use InvalidArgumentException;
use WooB2bCompanies\Catalog;
use WooB2bCompanies\Company;
use WooB2bCompanies\Group;
use WooB2bCompanies\PriceList;
use WP_Post;

/**
 * The plugin's PHP API. Companies, customer groups, price lists and catalogs are posts of their own types, each
 * holding its record as JSON; the post title is the record's name. Buyers point at their company and members at
 * their group through user meta. Every write is idempotent: saving what a post already holds writes nothing.
 *
 * ```php
 * $list = Store::upsert(Store::PRICE_LIST, 'shopify:gid://shopify/PriceList/3', new PriceList('Trade', 15.0, [41 => 9.0], 'shopify:gid://shopify/PriceList/3'));
 * $group = Store::upsert(Store::GROUP, 'bigcommerce:group:2', new Group('Wholesale', new Terms(30, priceListId: $list), 'bigcommerce:group:2'));
 * $acme = Store::upsert(Store::COMPANY, 'shopify:gid://shopify/Company/1', new Company('Acme', [$userId], groupId: $group, externalId: 'shopify:gid://shopify/Company/1'));
 * Store::setGroup($otherUserId, $group);
 * ```
 */
final class Store
{
    public const COMPANY = 'wcb2b_company';
    public const GROUP = 'wcb2b_group';
    public const PRICE_LIST = 'wcb2b_price_list';
    public const CATALOG = 'wcb2b_catalog';
    public const DATA = '_wcb2b_data';
    public const EXTERNAL = '_wcb2b_external';
    /** User meta: the company a buyer buys for, and the group a customer is in. */
    public const USER_COMPANY = 'wcb2b_company';
    public const USER_GROUP = 'wcb2b_group';
    private const DOMAIN = 'wp-woo-b2b-companies';

    /** @var array<string, class-string<Company|Group|PriceList|Catalog>> */
    private const TYPES = [self::COMPANY => Company::class, self::GROUP => Group::class, self::PRICE_LIST => PriceList::class, self::CATALOG => Catalog::class];

    public static function register(): void
    {
        $labels = [
            self::COMPANY => [__('Companies', self::DOMAIN), __('Company', self::DOMAIN)],
            self::GROUP => [__('Customer groups', self::DOMAIN), __('Customer group', self::DOMAIN)],
            self::PRICE_LIST => [__('Price lists', self::DOMAIN), __('Price list', self::DOMAIN)],
            self::CATALOG => [__('Catalogs', self::DOMAIN), __('Catalog', self::DOMAIN)],
        ];
        foreach ($labels as $type => [$plural, $singular]) {
            register_post_type($type, [
                'labels' => ['name' => $plural, 'singular_name' => $singular, 'add_new_item' => $singular, 'edit_item' => $singular],
                'public' => false,
                'show_ui' => true,
                'show_in_menu' => 'woocommerce',
                'supports' => ['title'],
                'capability_type' => 'shop_order',
                'map_meta_cap' => true,
            ]);
        }
    }

    public static function company(int $id): ?Company
    {
        $record = self::get(self::COMPANY, $id);

        return $record instanceof Company ? $record : null;
    }

    public static function group(int $id): ?Group
    {
        $record = self::get(self::GROUP, $id);

        return $record instanceof Group ? $record : null;
    }

    public static function priceList(int $id): ?PriceList
    {
        $record = self::get(self::PRICE_LIST, $id);

        return $record instanceof PriceList ? $record : null;
    }

    public static function catalog(int $id): ?Catalog
    {
        $record = self::get(self::CATALOG, $id);

        return $record instanceof Catalog ? $record : null;
    }

    public static function get(string $type, int $id): Company|Group|PriceList|Catalog|null
    {
        $class = self::TYPES[$type] ?? null;
        $post = $id > 0 ? get_post($id) : null;
        if ($class === null || !$post instanceof WP_Post || $post->post_type !== $type || $post->post_status !== 'publish') {
            return null;
        }

        return $class::fromJson(get_post_meta($id, self::DATA, true));
    }

    public static function find(string $type, string $externalId): ?int
    {
        $ids = get_posts(['post_type' => $type, 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 1, 'meta_key' => self::EXTERNAL, 'meta_value' => $externalId]);
        $id = $ids[0] ?? null;

        return is_int($id) ? $id : null;
    }

    /** Saves a record into a post of its type (a new one when `$id` is null) and returns its ID. */
    public static function save(Company|Group|PriceList|Catalog $record, ?int $id = null): int
    {
        $type = (string) array_search($record::class, self::TYPES, true);
        $current = $id === null ? null : self::get($type, $id);
        if ($id !== null && $current !== null && $current->toJson() === $record->toJson() && get_the_title($id) === $record->name) {
            return $id;
        }
        $post = ['post_type' => $type, 'post_status' => 'publish', 'post_title' => $record->name];
        $saved = $id === null ? wp_insert_post($post, true) : wp_update_post(['ID' => $id] + $post, true);
        if (!is_int($saved)) {
            throw new InvalidArgumentException('The record could not be saved.');
        }
        update_post_meta($saved, self::DATA, wp_slash($record->toJson()));
        if ($record->externalId === null) {
            delete_post_meta($saved, self::EXTERNAL);
        } else {
            update_post_meta($saved, self::EXTERNAL, $record->externalId);
        }
        if ($record instanceof Company) {
            self::linkBuyers($saved, $record, $current instanceof Company ? $current : null);
        }

        return $saved;
    }

    /**
     * Saves the record mirrored from `$externalId`, creating it the first time.
     *
     * @api
     */
    public static function upsert(string $type, string $externalId, Company|Group|PriceList|Catalog $record): int
    {
        if ($record->externalId !== $externalId || (self::TYPES[$type] ?? null) !== $record::class) {
            throw new InvalidArgumentException('The record carries a different external ID, or is not of that type.');
        }

        return self::save($record, self::find($type, $externalId));
    }

    /** Puts a customer in a group (0: none); writes nothing when they're in it already. */
    public static function setGroup(int $userId, int $groupId): void
    {
        if ($userId < 1 || self::userInt($userId, self::USER_GROUP) === $groupId) {
            return;
        }
        if ($groupId > 0) {
            update_user_meta($userId, self::USER_GROUP, (string) $groupId);
        } else {
            delete_user_meta($userId, self::USER_GROUP);
        }
    }

    public static function userInt(int $userId, string $key): int
    {
        $value = get_user_meta($userId, $key, true);

        return is_numeric($value) ? (int) $value : 0;
    }

    /** Buyers point at their company: the company's buyers list is kept, and users dropped from it let go. */
    private static function linkBuyers(int $id, Company $company, ?Company $before): void
    {
        foreach ($company->buyers as $userId) {
            if (self::userInt($userId, self::USER_COMPANY) !== $id) {
                update_user_meta($userId, self::USER_COMPANY, (string) $id);
            }
        }
        foreach (array_diff($before === null ? [] : $before->buyers, $company->buyers) as $userId) {
            if ($userId > 0 && self::userInt($userId, self::USER_COMPANY) === $id) {
                delete_user_meta($userId, self::USER_COMPANY);
            }
        }
    }
}

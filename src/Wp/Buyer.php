<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use WC_Product;
use WooB2bCompanies\Catalog;
use WooB2bCompanies\Company;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;

/**
 * Who is shopping: the signed-in user's company (if they buy for one) and group (the company's, else their own),
 * and the terms that apply, the company's over the group's. Read once per request.
 */
final class Buyer
{
    /** @var array<int, array{int, ?Company, Terms}> */
    private static array $cache = [];

    /** @return array{int, ?Company, Terms} company ID, company, effective terms */
    public static function of(int $userId): array
    {
        if ($userId < 1) {
            return [0, null, new Terms()];
        }
        if (!isset(self::$cache[$userId])) {
            $companyId = Store::userInt($userId, Store::USER_COMPANY);
            $company = Store::company($companyId);
            if ($company !== null && !in_array($userId, $company->buyers, true)) {
                $company = null;
            }
            $groupId = $company !== null && $company->groupId > 0 ? $company->groupId : Store::userInt($userId, Store::USER_GROUP);
            $group = Store::group($groupId);
            $terms = ($company === null ? new Terms() : $company->terms)->over($group === null ? new Terms() : $group->terms);
            self::$cache[$userId] = [$company === null ? 0 : $companyId, $company, $terms];
        }

        return self::$cache[$userId];
    }

    public static function terms(): Terms
    {
        return self::of(get_current_user_id())[2];
    }

    public static function priceList(): ?PriceList
    {
        $id = self::terms()->priceListId;

        return $id > 0 ? Store::priceList($id) : null;
    }

    public static function catalog(): ?Catalog
    {
        $id = self::terms()->catalogId;

        return $id > 0 ? Store::catalog($id) : null;
    }

    /** Whether the current buyer's catalog (if they have one) includes the product. */
    public static function allows(WC_Product $product): bool
    {
        $catalog = self::catalog();
        if ($catalog === null) {
            return true;
        }
        $parent = $product->get_parent_id();
        $categories = array_values(array_map(static fn(mixed $id): int => is_numeric($id) ? (int) $id : 0, wc_get_product_cat_ids($parent > 0 ? $parent : $product->get_id())));

        return $catalog->allows($product->get_id(), $parent, Same::categories($categories), Same::products($product->get_id(), $parent));
    }

    public static function forget(): void
    {
        self::$cache = [];
    }
}

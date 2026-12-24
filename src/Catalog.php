<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;

/**
 * A restricted catalog: the only products a group or company may see and buy, listed directly or by category.
 * Shopify catalogs, Magento shared catalogs, BigCommerce customer group category access.
 */
final readonly class Catalog
{
    /** @var list<int> */
    public array $productIds;
    /** @var list<int> */
    public array $categoryIds;

    /**
     * @param list<int> $productIds
     * @param list<int> $categoryIds
     */
    public function __construct(
        public string $name,
        array $productIds = [],
        array $categoryIds = [],
        public ?string $externalId = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A catalog needs a name.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        $this->productIds = Records::ids($productIds);
        $this->categoryIds = Records::ids($categoryIds);
    }

    /**
     * @param list<int> $categoryIds the product's (its parent's, for a variation)
     * @param list<int> $same other IDs of the same goods (translations)
     */
    public function allows(int $productId, int $parentId, array $categoryIds, array $same = []): bool
    {
        return array_intersect([$productId, $parentId, ...$same], $this->productIds) !== []
            || array_intersect($categoryIds, $this->categoryIds) !== [];
    }

    public function toJson(): string
    {
        return Records::encode(['name' => $this->name, 'productIds' => $this->productIds, 'categoryIds' => $this->categoryIds, 'externalId' => $this->externalId]);
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public static function fromJson(mixed $json): ?self
    {
        $data = Records::decode($json);
        try {
            return $data === null ? null : new self(Records::string($data, 'name'), Records::ints($data, 'productIds'), Records::ints($data, 'categoryIds'), Records::optionalString($data, 'externalId'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

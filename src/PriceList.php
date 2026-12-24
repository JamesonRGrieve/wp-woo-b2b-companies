<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;

/**
 * Prices for a group or company: a fixed price per product or variation (a variation without one takes its
 * product's), and a percentage off everything else. Shopify price lists, BigCommerce price lists and customer
 * group discounts, Magento shared catalog prices.
 */
final readonly class PriceList
{
    /** @var array<int, float> */
    public array $prices;

    /** @param array<int, float> $prices product or variation ID → price */
    public function __construct(
        public string $name,
        public float $discount = 0.0,
        array $prices = [],
        public ?string $externalId = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A price list needs a name.');
        }
        if ($discount < 0 || $discount > 100) {
            throw new InvalidArgumentException('A discount is a percentage from 0 to 100.');
        }
        foreach ($prices as $id => $price) {
            if ($id < 1 || $price < 0) {
                throw new InvalidArgumentException('A listed price is for a product and is not negative.');
            }
        }
        ksort($prices);
        $this->prices = $prices;
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
    }

    /** @param list<int> $same other IDs of the same goods (translations), a variation's before its product's */
    public function price(int $productId, int $parentId, float $base, array $same = []): float
    {
        foreach ([$productId, ...$same, $parentId] as $id) {
            if (isset($this->prices[$id])) {
                return $this->prices[$id];
            }
        }

        return round($base * (100.0 - $this->discount) / 100.0, 6);
    }

    public function toJson(): string
    {
        $prices = [];
        foreach ($this->prices as $id => $price) {
            $prices[] = [$id, $price];
        }

        return Records::encode(['name' => $this->name, 'discount' => $this->discount, 'prices' => $prices, 'externalId' => $this->externalId]);
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public static function fromJson(mixed $json): ?self
    {
        $data = Records::decode($json);
        if ($data === null) {
            return null;
        }
        $prices = [];
        foreach (is_array($data['prices'] ?? null) ? $data['prices'] : [] as $pair) {
            $id = is_array($pair) ? $pair[0] ?? null : null;
            $price = is_array($pair) ? $pair[1] ?? null : null;
            if (is_int($id) && (is_int($price) || is_float($price))) {
                $prices[$id] = (float) $price;
            }
        }
        try {
            return new self(Records::string($data, 'name'), Records::optionalFloat($data, 'discount') ?? 0.0, $prices, Records::optionalString($data, 'externalId'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;

/**
 * A business customer: its buyers (WordPress users), its locations (where it orders to, each an address), the
 * group it belongs to, its tax ID and its own terms, which win over its group's. Shopify companies and company
 * locations, Magento B2B companies.
 */
final readonly class Company
{
    /** @var list<int> */
    public array $buyers;
    /** @var list<Location> */
    public array $locations;

    /**
     * @param list<int> $buyers user IDs
     * @param list<Location> $locations
     */
    public function __construct(
        public string $name,
        array $buyers = [],
        array $locations = [],
        public int $groupId = 0,
        public Terms $terms = new Terms(),
        public string $taxId = '',
        public ?string $externalId = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A company needs a name.');
        }
        if ($groupId < 0) {
            throw new InvalidArgumentException('A group ID is not negative.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
        $keys = array_map(static fn(Location $location): string => $location->key, $locations);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new InvalidArgumentException('Two locations share a key.');
        }
        $this->buyers = Records::ids($buyers);
        $this->locations = $locations;
    }

    public function location(string $key): ?Location
    {
        foreach ($this->locations as $location) {
            if ($location->key === $key) {
                return $location;
            }
        }

        return null;
    }

    public function toJson(): string
    {
        return Records::encode([
            'name' => $this->name,
            'buyers' => $this->buyers,
            'locations' => array_map(static fn(Location $location): array => $location->toArray(), $this->locations),
            'groupId' => $this->groupId,
            'terms' => $this->terms->toArray(),
            'taxId' => $this->taxId,
            'externalId' => $this->externalId,
        ]);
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
        $locations = [];
        $read = static fn(mixed $raw): ?Location => is_array($raw) ? Location::fromJson(Records::encode($raw)) : null;
        foreach (array_map($read, Read::array($data['locations'] ?? null)) as $location) {
            if ($location === null) {
                return null;
            }
            $locations[] = $location;
        }
        $terms = is_array($data['terms'] ?? null) ? Records::decode(Records::encode($data['terms'])) : null;
        try {
            return new self(Records::string($data, 'name'), Records::ints($data, 'buyers'), $locations, Records::optionalInt($data, 'groupId') ?? 0, Terms::fromArray($terms ?? []), Records::string($data, 'taxId'), Records::optionalString($data, 'externalId'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

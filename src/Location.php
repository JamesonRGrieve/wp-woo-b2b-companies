<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;

/**
 * One of a company's locations: a key, a name and a WooCommerce address (the keys of WC_Customer::get_shipping():
 * first_name, last_name, company, address_1, address_2, city, state, postcode, country, phone).
 */
final readonly class Location
{
    public const FIELDS = ['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone'];

    /** @var array<string, string> */
    public array $address;

    /** @param array<string, string> $address */
    public function __construct(
        public string $key,
        public string $name,
        array $address = [],
    ) {
        if (preg_match('/^[a-z0-9_-]{1,64}$/', $key) !== 1) {
            throw new InvalidArgumentException("A location key is 1–64 lowercase letters, digits, - or _, got \"{$key}\".");
        }
        if (trim($name) === '') {
            throw new InvalidArgumentException('A location needs a name.');
        }
        $clean = [];
        foreach (self::FIELDS as $field) {
            $value = trim($address[$field] ?? '');
            if ($value !== '') {
                $clean[$field] = $value;
            }
        }
        $this->address = $clean;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['key' => $this->key, 'name' => $this->name, 'address' => $this->address];
    }

    public static function fromJson(mixed $json): ?self
    {
        $data = Records::decode($json);
        $raw = $data === null ? null : $data['address'] ?? [];
        $address = [];
        foreach (is_array($raw) ? $raw : [] as $field => $value) {
            if (is_string($value)) {
                $address[(string) $field] = $value;
            }
        }
        try {
            return $data === null ? null : new self(Records::string($data, 'key'), Records::string($data, 'name'), $address);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

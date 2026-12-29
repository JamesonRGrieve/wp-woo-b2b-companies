<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;

/**
 * The admin's text formats, one item a line:
 * - prices: `<product or variation ID>: <price>`, e.g. `41: 12.50`;
 * - locations: `key | Name | address_1 | city | state | postcode | country`, e.g.
 *   `hq | Head office | 1 Main St | Toronto | ON | M5V 1A1 | CA`.
 */
final class Lines
{
    /**
     * @return array<int, float>
     * @throws InvalidArgumentException naming the line that can't be read
     */
    public static function prices(string $text): array
    {
        $prices = [];
        foreach (self::lines($text) as $number => $line) {
            if (preg_match('/^(\d+)\s*:\s*(\d+(?:\.\d+)?)$/', $line, $m) !== 1) {
                throw new InvalidArgumentException(sprintf('line %d: expected "product ID: price".', $number));
            }
            $prices[(int) $m[1]] = (float) $m[2];
        }

        return $prices;
    }

    /** @param array<int, float> $prices */
    public static function formatPrices(array $prices): string
    {
        $lines = [];
        foreach ($prices as $id => $price) {
            $lines[] = $id . ': ' . (string) $price;
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<Location>
     * @throws InvalidArgumentException naming the line that can't be read
     */
    public static function locations(string $text): array
    {
        $locations = [];
        foreach (self::lines($text) as $number => $line) {
            $parts = array_map(trim(...), explode('|', $line));
            if (count($parts) < 2 || count($parts) > 7) {
                throw new InvalidArgumentException(sprintf('line %d: expected "key | Name | street | city | state | postcode | country".', $number));
            }
            try {
                $locations[] = new Location($parts[0], $parts[1], [
                    'address_1' => $parts[2] ?? '',
                    'city' => $parts[3] ?? '',
                    'state' => $parts[4] ?? '',
                    'postcode' => $parts[5] ?? '',
                    'country' => strtoupper($parts[6] ?? ''),
                ]);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(sprintf('line %d: %s', $number, $e->getMessage()), 0, $e);
            }
        }

        return $locations;
    }

    /** @param list<Location> $locations */
    public static function formatLocations(array $locations): string
    {
        return implode("\n", array_map(static fn(Location $location): string => rtrim(implode(' | ', [
            $location->key,
            $location->name,
            $location->address['address_1'] ?? '',
            $location->address['city'] ?? '',
            $location->address['state'] ?? '',
            $location->address['postcode'] ?? '',
            $location->address['country'] ?? '',
        ]), ' |'), $locations));
    }

    /** @return array<int, string> non-empty lines by line number (from 1) */
    private static function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $text) ?: [] as $index => $line) {
            if (trim($line) !== '') {
                $lines[$index + 1] = trim($line);
            }
        }

        return $lines;
    }
}

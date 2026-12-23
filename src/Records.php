<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;
use JsonException;

/** Reading typed fields out of decoded JSON, for the records' fromJson(). */
final class Records
{
    /** @return array<string, mixed>|null */
    public static function decode(mixed $json): ?array
    {
        try {
            $data = is_string($json) && $json !== '' ? json_decode($json, true, 16, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }
        $typed = [];
        foreach ($data as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $typed;
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param array<string, mixed> $data */
    public static function string(array $data, string $key, string $default = ''): string
    {
        $value = $data[$key] ?? $default;
        if (!is_string($value)) {
            throw new InvalidArgumentException("{$key} is not text.");
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    public static function optionalString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** @param array<string, mixed> $data */
    public static function optionalInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /** @param array<string, mixed> $data */
    public static function optionalFloat(array $data, string $key): ?float
    {
        $value = $data[$key] ?? null;

        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<int>
     */
    public static function ints(array $data, string $key): array
    {
        $value = $data[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_int(...))) : [];
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    public static function ids(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        if ($ids !== [] && min($ids) < 1) {
            throw new InvalidArgumentException('IDs are positive.');
        }

        return $ids;
    }
}

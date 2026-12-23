<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use InvalidArgumentException;

/** A customer group (wholesale, trade…): its terms apply to its members, and to companies in it. */
final readonly class Group
{
    public function __construct(
        public string $name,
        public Terms $terms = new Terms(),
        public ?string $externalId = null,
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('A group needs a name.');
        }
        if ($externalId === '') {
            throw new InvalidArgumentException('An external ID is null or not empty.');
        }
    }

    public function toJson(): string
    {
        return Records::encode(['name' => $this->name, 'terms' => $this->terms->toArray(), 'externalId' => $this->externalId]);
    }

    public function equals(self $other): bool
    {
        return $this->toJson() === $other->toJson();
    }

    public static function fromJson(mixed $json): ?self
    {
        $data = Records::decode($json);
        $terms = $data === null ? null : Records::decode(is_array($data['terms'] ?? null) ? Records::encode($data['terms']) : null);
        try {
            return $data === null ? null : new self(Records::string($data, 'name'), Terms::fromArray($terms ?? []), Records::optionalString($data, 'externalId'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

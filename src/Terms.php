<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Who pays how: payment terms (net N days; 0 is due on receipt), whether tax applies, and the price list and
 * catalog. A group and a company both carry them; a company's own settings win over its group's.
 */
final readonly class Terms
{
    public function __construct(
        public ?int $netDays = null,
        public bool $taxExempt = false,
        public int $priceListId = 0,
        public int $catalogId = 0,
    ) {
        if ($netDays !== null && ($netDays < 0 || $netDays > 365)) {
            throw new InvalidArgumentException('Payment terms are 0 to 365 days.');
        }
        if ($priceListId < 0 || $catalogId < 0) {
            throw new InvalidArgumentException('IDs are not negative.');
        }
    }

    /** These settings with the gaps filled from another's (a company's over its group's). */
    public function over(self $fallback): self
    {
        return new self(
            $this->netDays ?? $fallback->netDays,
            $this->taxExempt || $fallback->taxExempt,
            $this->priceListId > 0 ? $this->priceListId : $fallback->priceListId,
            $this->catalogId > 0 ? $this->catalogId : $fallback->catalogId,
        );
    }

    public function due(DateTimeImmutable $ordered): ?DateTimeImmutable
    {
        return $this->netDays === null ? null : $ordered->modify(sprintf('+%d days', $this->netDays));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['netDays' => $this->netDays, 'taxExempt' => $this->taxExempt, 'priceListId' => $this->priceListId, 'catalogId' => $this->catalogId];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(Records::optionalInt($data, 'netDays'), ($data['taxExempt'] ?? false) === true, Records::optionalInt($data, 'priceListId') ?? 0, Records::optionalInt($data, 'catalogId') ?? 0);
    }
}

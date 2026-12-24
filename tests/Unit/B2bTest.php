<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WooB2bCompanies\Catalog;
use WooB2bCompanies\Company;
use WooB2bCompanies\Group;
use WooB2bCompanies\Lines;
use WooB2bCompanies\Location;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;

final class B2bTest extends TestCase
{
    public function testPriceListsFixVariationsThroughTheirProductAndDiscountTheRest(): void
    {
        $list = new PriceList('Trade', 15.0, [41 => 9.0, 50 => 4.25]);

        self::assertSame(9.0, $list->price(41, 0, 12.0));
        self::assertSame(9.0, $list->price(77, 41, 12.0), 'a variation of a listed product');
        self::assertSame(9.0, $list->price(78, 42, 12.0, [77, 41]), 'a translation of a listed product');
        self::assertSame(8.5, $list->price(60, 0, 10.0));
        $copy = PriceList::fromJson($list->toJson());
        self::assertNotNull($copy);
        self::assertTrue($list->equals($copy));
    }

    public function testCatalogsAllowListedProductsAndCategories(): void
    {
        $catalog = new Catalog('Wholesale', [41], [7]);

        self::assertTrue($catalog->allows(41, 0, []));
        self::assertTrue($catalog->allows(77, 41, []), 'a variation of a listed product');
        self::assertTrue($catalog->allows(42, 0, [], [41]), 'a translation of a listed product');
        self::assertTrue($catalog->allows(60, 0, [3, 7]));
        self::assertFalse($catalog->allows(60, 0, [3]));
    }

    public function testCompanyTermsWinOverTheGroupsAndFillTheirGaps(): void
    {
        $group = new Terms(netDays: 30, taxExempt: false, priceListId: 5, catalogId: 6);
        $company = new Terms(netDays: 60, taxExempt: true);
        $merged = $company->over($group);

        self::assertSame(60, $merged->netDays);
        self::assertTrue($merged->taxExempt);
        self::assertSame(5, $merged->priceListId);
        self::assertSame(6, $merged->catalogId);
        self::assertSame('2027-03-02', $merged->due(new DateTimeImmutable('2027-01-01'))?->format('Y-m-d'));
        self::assertNull((new Terms())->due(new DateTimeImmutable('2027-01-01')));
    }

    public function testCompaniesAndGroupsRoundTrip(): void
    {
        $company = new Company('Acme Ltd', [9, 3, 9], [new Location('hq', 'Head office', ['address_1' => '1 Main St', 'city' => 'Toronto', 'country' => 'CA'])], 4, new Terms(30), 'GST 123', 'shopify:gid://shopify/Company/1');
        $copy = Company::fromJson($company->toJson());

        self::assertSame([3, 9], $company->buyers);
        self::assertNotNull($copy);
        self::assertTrue($company->equals($copy));
        self::assertSame('Toronto', $copy->location('hq')?->address['city']);
        $group = new Group('Wholesale', new Terms(30, true, 5), 'bigcommerce:customer_group:2');
        $groupCopy = Group::fromJson($group->toJson());
        self::assertNotNull($groupCopy);
        self::assertTrue($group->equals($groupCopy));
        self::assertNull(Company::fromJson('nope'));
    }

    public function testAdminLinesReadAndWrite(): void
    {
        self::assertSame([41 => 12.5, 50 => 4.0], Lines::prices("41: 12.50\n\n50:4"));
        self::assertSame("41: 12.5\n50: 4", Lines::formatPrices([41 => 12.5, 50 => 4.0]));
        $locations = Lines::locations("hq | Head office | 1 Main St | Toronto | ON | M5V 1A1 | ca\nwarehouse | Warehouse");
        self::assertSame('CA', $locations[0]->address['country']);
        self::assertSame("hq | Head office | 1 Main St | Toronto | ON | M5V 1A1 | CA\nwarehouse | Warehouse", Lines::formatLocations($locations));
    }

    public function testRefusesRecordsThatCantBeKept(): void
    {
        foreach ([
            static fn() => new PriceList(' '),
            static fn() => new PriceList('x', 101.0),
            static fn() => new Terms(netDays: 400),
            static fn() => new Company('x', [], [new Location('a', 'A'), new Location('a', 'B')]),
            static fn() => new Location('Bad Key', 'x'),
            static fn() => Lines::prices('41 = 3'),
        ] as $make) {
            try {
                $make();
                self::fail('accepted a record that cannot be kept');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}

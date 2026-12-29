<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Tests\Unit\Wp;

use WooB2bCompanies\Company;
use WooB2bCompanies\Group;
use WooB2bCompanies\Location;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;
use WooB2bCompanies\Wp\Admin;
use WooB2bCompanies\Wp\Store;

final class AdminTest extends ShopTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \WC_Install::create_roles(); // the shop's own rights, which installing WordPress alone doesn't give the admin
        wp_roles()->for_site(); // they are only in the database until the roles are read again, as the next request would
    }

    public function testACompanyIsSavedFromItsScreen(): void
    {
        $id = Store::save(new Company('Acme', [], [], 0, new Terms(), ''));
        $_POST = ['wcb2b' => ['tax_id' => 'TAX-1']];
        Admin::save($id, self::post($id));
        self::assertSame('', self::company($id)->taxId, 'without the form\'s own key');

        wp_set_current_user(1);
        self::send(['buyers' => ['1', '0', 'x'], 'locations' => 'hq | Head office | 1 Main St | Toronto | ON | M5V 1A1 | CA', 'net_days' => '30', 'tax_exempt' => '1', 'tax_id' => 'TAX-7']);
        Admin::save($id, self::post($id));
        $saved = self::company($id);

        self::assertSame([1], $saved->buyers);
        self::assertSame(['Head office'], array_map(static fn(Location $location): string => $location->name, $saved->locations));
        self::assertSame([30, true, 'TAX-7'], [$saved->terms->netDays, $saved->terms->taxExempt, $saved->taxId]);
        $box = self::printed(static fn() => Admin::box(self::post($id)));
        self::assertStringContainsString('value="TAX-7"', $box);
        self::assertStringContainsString('hq | Head office | 1 Main St', $box);
        self::assertStringContainsString('morgan@example.com', $box);
        self::send(['buyers' => []]);
        Admin::save($id, self::post($id));
        self::assertSame([], self::company($id)->buyers);
    }

    public function testAPriceListThatCannotBeReadIsNotSaved(): void
    {
        $desk = self::product('Desk', '200');
        $id = Store::save(new PriceList('Trade', 10.0, [$desk => 150.0]));
        wp_set_current_user(1);
        self::send(['discount' => '5', 'prices' => "{$desk}: cheap"]);
        Admin::save($id, self::post($id));

        self::assertStringContainsString('Not saved: ', self::printed(Admin::notice(...)));
        self::assertSame('', self::printed(Admin::notice(...)), 'said once');
        self::assertSame([$desk => 150.0], self::prices($id));
        self::send(['discount' => '5', 'prices' => "{$desk}: 140"]);
        Admin::save($id, self::post($id));
        self::assertSame([$desk => 140.0], self::prices($id));
    }

    public function testAUserIsPutInAGroupOnTheirProfile(): void
    {
        $group = Store::save(new Group('Trade', new Terms(15)));
        wp_set_current_user(1);
        $_POST = ['_wcb2b_user_nonce' => wp_create_nonce('wcb2b_admin1'), 'wcb2b_group' => (string) $group];
        Admin::saveUser(1);
        self::assertSame($group, Store::userInt(1, Store::USER_GROUP));

        $_POST['wcb2b_group'] = '999999';
        Admin::saveUser(1);
        self::assertSame(0, Store::userInt(1, Store::USER_GROUP), 'no such group');
    }

    /** @param array<string, mixed> $form */
    private static function send(array $form): void
    {
        $_POST = ['_wcb2b_nonce' => wp_create_nonce('wcb2b_admin'), 'wcb2b' => $form];
    }

    /** @phpstan-impure read again each time: it is what was just saved */
    private static function company(int $id): Company
    {
        $company = Store::company($id);
        self::assertInstanceOf(Company::class, $company);

        return $company;
    }

    /**
     * @phpstan-impure read again each time: it is what was just saved
     * @return array<int, float>
     */
    private static function prices(int $id): array
    {
        $list = Store::priceList($id);
        self::assertInstanceOf(PriceList::class, $list);

        return $list->prices;
    }

    private static function post(int $id): \WP_Post
    {
        $post = get_post($id);
        self::assertInstanceOf(\WP_Post::class, $post);

        return $post;
    }

    private static function printed(callable $print): string
    {
        ob_start();
        $print();

        return html_entity_decode((string) ob_get_clean());
    }
}

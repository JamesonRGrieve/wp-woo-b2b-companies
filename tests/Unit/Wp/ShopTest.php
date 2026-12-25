<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Tests\Unit\Wp;

use WooB2bCompanies\Catalog;
use WooB2bCompanies\Company;
use WooB2bCompanies\Location;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;
use WooB2bCompanies\Wp\BlockCheckout;
use WooB2bCompanies\Wp\Shop;
use WooB2bCompanies\Wp\Store;
use WooB2bCompanies\Wp\TermsBlock;

final class ShopTest extends ShopTestCase
{
    private int $desk = 0;
    private int $gnome = 0;
    private int $buyer = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->desk = self::product('Desk', '200');
        $this->gnome = self::product('Garden gnome', '30');
        $name = 'sam' . $this->desk;
        $buyer = wc_create_new_customer("{$name}@example.com", $name, wp_generate_password());
        self::assertIsInt($buyer);
        $this->buyer = $buyer;
        $list = Store::save(new PriceList('Trade', 10.0, [$this->desk => 150.0]));
        $catalog = Store::save(new Catalog('Office', [$this->desk]));
        $address = ['address_1' => '1 North Road', 'city' => 'Saskatoon', 'state' => 'SK', 'postcode' => 'S7K 1A1', 'country' => 'CA'];
        Store::save(new Company('Acme', [$buyer], [new Location('north', 'North office', $address), new Location('south', 'South office', ['city' => 'Regina'] + $address)], null, new Terms(30, true, $list, $catalog), 'TAX-7'));
    }

    public function testACompanySeesItsPricesAndItsCatalog(): void
    {
        self::assertSame(200.0, (float) self::read($this->desk)->get_price());
        self::assertTrue(self::read($this->gnome)->is_purchasable());
        wp_set_current_user($this->buyer);
        self::assertSame(150.0, (float) self::read($this->desk)->get_price());
        self::assertFalse(self::read($this->gnome)->is_purchasable());
    }

    public function testTheOrderSaysForWhomItIs(): void
    {
        wp_set_current_user($this->buyer);
        self::add($this->desk);
        $order = self::placed();
        Shop::mark($order, 'south');

        self::assertSame('TAX-7', $order->get_meta('_wcb2b_tax_id'));
        self::assertSame('Regina', $order->get_shipping_city());
    }

    public function testTheBlockCheckoutPassesTheLocationOn(): void
    {
        wp_set_current_user($this->buyer);
        $order = new \WC_Order();
        $order->set_customer_id($this->buyer);
        $request = new \WP_REST_Request();
        $request->set_param('additional_fields', ['wp-woo-b2b-companies/location' => 'north']);
        BlockCheckout::mark($order, $request);

        self::assertSame('Saskatoon', $order->get_shipping_city());
    }

    public function testOnlyACompanyWithTermsPaysOnAccount(): void
    {
        self::assertFalse(self::terms()->is_active());
        wp_set_current_user($this->buyer);
        $terms = self::terms();
        self::assertTrue($terms->is_active());
        self::assertSame(['wcb2b-terms'], $terms->get_payment_method_script_handles());
        self::assertNotSame('', $terms->get_payment_method_data()['title']);
    }

    private static function terms(): TermsBlock
    {
        $terms = new TermsBlock();
        $terms->initialize();

        return $terms;
    }
}

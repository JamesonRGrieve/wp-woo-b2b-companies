# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""A company's buyer and a stranger in the same shop, on a real WordPress and WooCommerce.

python3 -I tests/WordPress <site url>, with WP set to the wp command.
"""

import json
import re
import secrets
import sys
from urllib.parse import unquote

from shop import ADDRESS, Json, Shop, Visitor, at

OFFERED = ("wcb2b-terms", "Pay on account", "Net 30", "North office", "South office")
SETUP = r"""
use WooB2bCompanies\Catalog;
use WooB2bCompanies\Company;
use WooB2bCompanies\Group;
use WooB2bCompanies\Location;
use WooB2bCompanies\PriceList;
use WooB2bCompanies\Terms;
use WooB2bCompanies\Wp\Store;
$make = static function (string $name, string $price): int {
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_regular_price($price);
    return $product->save();
};
$desk = $make('Desk', '200');
$chair = $make('Chair', '100');
$secret = $make('Garden gnome', '30');
update_option('woocommerce_calc_taxes', 'yes');
WC_Tax::_insert_tax_rate(['tax_rate_country' => 'CA', 'tax_rate_state' => '', 'tax_rate' => '10',
    'tax_rate_name' => 'Tax', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 0,
    'tax_rate_order' => 1, 'tax_rate_class' => '']);
$buyer = wc_create_new_customer('sam@example.com', 'sam', wp_generate_password());
$member = wc_create_new_customer('kim@example.com', 'kim', wp_generate_password());
$list = Store::save(new PriceList('Trade', 10.0, [$desk => 150.0]));
$catalog = Store::save(new Catalog('Office', [$desk, $chair]));
$group = Store::save(new Group('Wholesale', new Terms(priceListId: $list)));
Store::setGroup($member, $group);
$acme = Store::save(new Company('Acme', [$buyer], [
    new Location('north', 'North office', ['address_1' => '1 North Road', 'city' => 'Saskatoon', 'state' => 'SK',
        'postcode' => 'S7K 1A1', 'country' => 'CA']),
    new Location('south', 'South office', ['address_1' => '9 South Road', 'city' => 'Regina', 'state' => 'SK',
        'postcode' => 'S4P 3Y2', 'country' => 'CA']),
], $group, new Terms(30, true, catalogId: $catalog), 'TAX-7'));
echo wp_json_encode(['desk' => $desk, 'chair' => $chair, 'secret' => $secret, 'buyer' => $buyer, 'member' => $member,
    'acme' => $acme, 'checkout' => wc_get_page_id('checkout')]);
"""
FIELD = "wp-woo-b2b-companies/location"


def login(shop: Shop, name: str, user: str) -> Visitor:
    """Let a customer in."""
    who = shop.visitor()
    password = secrets.token_urlsafe()
    shop.php(f"wp_set_password('{password}', {shop.id[user]});")
    page = who.ask("/?pagename=my-account")[1]
    token = re.search(r'name="woocommerce-login-nonce" value="([^"]+)"', page)
    fields = {"username": name, "password": password, "login": "Log in"}
    who.post("/?pagename=my-account", fields | {"woocommerce-login-nonce": token[1] if token else ""})
    who.nonce = ""
    return who


def pay(who: Visitor, method: str, location: str | None = None) -> tuple[int, Json]:
    """Send the block checkout, with a location when there is one."""
    order: dict[str, Json] = {
        "billing_address": {**ADDRESS, "email": "sam@example.com"},
        "shipping_address": {**ADDRESS},
        "payment_method": method,
    }
    if location is not None:
        order["additional_fields"] = {FIELD: location}
    return who.store("checkout", order)


def priced(shop: Shop, buyer: Visitor) -> None:
    """Compare what each of them sees."""
    stranger = shop.visitor()
    member = login(shop, "kim", "member")
    seen = ["200.00" in stranger.page(shop.id["desk"]), "150.00" in member.page(shop.id["desk"])]
    shop.check("a group's member sees the price list's price", passed=seen == [True, True], found=seen)
    member.add(shop.id["chair"])
    shop.check("and pays its discount on the rest", passed=member.lines() == [("Chair", 1, 9000)], found=member.lines())
    codes = [who.ask(f"/?p={shop.id['secret']}")[0] for who in (stranger, buyer)]
    shop.check("a product outside the catalog has no page for the company", passed=codes == [200, 404], found=codes)
    status, answer = buyer.add(shop.id["secret"])
    shop.check("and can't be bought by it", passed=status >= 400 and buyer.lines() == [], found=answer)


def checkout(shop: Shop, buyer: Visitor) -> None:
    """Order for a location, on account."""
    stranger = shop.visitor()
    stranger.add(shop.id["desk"])
    status, answer = pay(stranger, "wcb2b_terms")
    shop.check("a stranger can't pay on account", passed=status >= 400, found=answer)
    # The page hands its blocks their data percent-encoded.
    page = unquote(stranger.ask(f"/?page_id={shop.id['checkout']}")[1])
    seen = [text for text in OFFERED if text in page]
    shop.check("nor sees it or the locations", passed=seen == [], found=seen)
    buyer.add(shop.id["desk"], 2)
    total = at(buyer.store("cart")[1], "totals")
    exempt = (at(total, "total_price"), at(total, "total_tax")) == ("30000", "0")
    shop.check("the company pays its price and no tax", passed=exempt, found=total)
    page = unquote(buyer.ask(f"/?page_id={shop.id['checkout']}")[1])
    offered = [text for text in OFFERED if text in page]
    shop.check("its checkout offers its account and its locations", passed=offered == list(OFFERED), found=offered)
    status, answer = pay(buyer, "wcb2b_terms")
    shop.check("a location has to be chosen", passed=status == 400, found=answer)
    status, answer = pay(buyer, "wcb2b_terms", "west")
    shop.check("from the company's own", passed=status == 400, found=answer)
    status, answer = pay(buyer, "wcb2b_terms", "north")
    number = at(answer, "order_id")
    shop.check("then the order goes through", passed=status == 200 and isinstance(number, int), found=answer)
    found = json.loads(
        shop.php(
            f"$order = wc_get_order({number}); echo wp_json_encode([$order->get_status(), $order->get_total(),"
            "$order->get_meta('_wcb2b_company'), $order->get_meta('_wcb2b_location'),"
            "$order->get_meta('_wcb2b_tax_id'),"
            "$order->get_shipping_company(), $order->get_shipping_address_1(), $order->get_shipping_city()]);"
        )
    )
    expected = ["on-hold", "300.00", str(shop.id["acme"]), "north", "TAX-7", "Acme", "1 North Road", "Saskatoon"]
    shop.check("and says for whom it is and where it goes", passed=found == expected, found=found)
    due = shop.php(
        f"$order = wc_get_order({number}); $due = $order->get_meta(WooB2bCompanies\\Wp\\TermsGateway::DUE);"
        "echo (strtotime($due) - strtotime(gmdate('Y-m-d'))) / DAY_IN_SECONDS;"
    )
    shop.check("due in thirty days", passed=due == "30", found=due)


def ended(shop: Shop, buyer: Visitor) -> None:
    """End the exemption while the buyer is shopping."""
    buyer.add(shop.id["desk"])
    shop.php(
        "use WooB2bCompanies\\Company; use WooB2bCompanies\\Wp\\Store;"
        f"Store::save(new Company('Acme', [{shop.id['buyer']}]), {shop.id['acme']});"
    )
    total = at(buyer.store("cart")[1], "totals")
    taxed = (at(total, "total_price"), at(total, "total_tax")) == ("22000", "2000")
    shop.check("without its terms the company pays like anybody", passed=taxed, found=total)


def main() -> int:
    """Run every check; 1 when one failed."""
    shop = Shop(sys.argv[1], SETUP)
    buyer = login(shop, "sam", "buyer")
    priced(shop, buyer)
    checkout(shop, buyer)
    ended(shop, buyer)
    return shop.finish("WooB2bCompanies", "wp-woo-b2b-companies")


if __name__ == "__main__":
    sys.exit(main())

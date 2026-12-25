# wp-woo-b2b-companies

B2B for WooCommerce: companies, locations, buyers, payment terms, group pricing and catalogs.

A companion to [wp-woo-idempotent-importer](https://github.com/JamesonRGrieve/wp-woo-idempotent-importer):
the importer mirrors stores from Shopify, BigCommerce, Squarespace, Wix, Magento, Lightspeed, Ecwid, Etsy and
Square into WooCommerce, and must enforce everything the source store enforced. Where WooCommerce can't hold
a concern natively, a companion plugin like this one holds it, one plugin per concern.

## What it does

- **Companies.** WooCommerce → Companies: a company's buyers (customers who buy for it), its locations (named
  addresses), its customer group, tax ID and terms. At checkout, block or classic, a buyer picks which location to ship to. The order
  records the company (`_wcb2b_company`), the location (`_wcb2b_location`) and the tax ID, and takes the location's
  address.
- **Customer groups.** Wholesale, trade and so on. A customer is put in a group on their profile; a company's group
  applies to all its buyers.
- **Terms.** Groups and companies carry payment terms (net *n* days; 0 is due on receipt), tax exemption, a price
  list and a catalog. A company's own settings win over its group's, and any it leaves empty come from the group.
- **Payment terms at checkout.** "Pay on account" is offered only to buyers with terms. The order goes on hold with
  its due date (`_wcb2b_due`) and a note; the shop marks it paid when the money arrives.
- **Price lists.** A fixed price per product or variation (a variation without one takes its product's) and a
  percentage off everything else. The buyer sees and pays list prices; public sale prices don't apply to them.
- **Catalogs.** The products, and categories of products, a buyer may see and buy. Anything else is hidden, can't
  be bought, and its page is not found for them.
- **Tax exemption.** A tax-exempt company or group checks out without tax.

## PHP API

```php
use WooB2bCompanies\{Catalog, Company, Group, Location, PriceList, Terms};
use WooB2bCompanies\Wp\Store;

$list = Store::upsert(Store::PRICE_LIST, 'shopify:gid://shopify/PriceList/3', new PriceList('Trade', 15.0, [41 => 9.0], 'shopify:gid://shopify/PriceList/3'));
$group = Store::upsert(Store::GROUP, 'bigcommerce:group:2', new Group('Wholesale', new Terms(30, priceListId: $list), 'bigcommerce:group:2'));
Store::upsert(Store::COMPANY, 'shopify:gid://shopify/Company/1', new Company('Acme', [$buyerId], [new Location('hq', 'Head office', ['address_1' => '1 Main St', 'city' => 'Toronto', 'country' => 'CA'])], $group, new Terms(taxExempt: true), 'GST 123', 'shopify:gid://shopify/Company/1'));
Store::setGroup($customerId, $group);
```

Saving what a post already holds writes nothing. A company's buyers point at it through user meta, which is kept
in step as buyers are added and removed.

## Status

Built: companies, groups, price lists, catalogs, terms checkout, tax exemption and the admin, with unit tests.
`tools/site-test.sh` checks them on a real WordPress and WooCommerce.

## Development

```
composer install   # also wires the pre-commit hook
bash tools/ci.sh <result dir>   # the whole gate, in podman: format, types, tests, coverage, ratchets, audit
```

## License

AGPL-3.0-or-later.

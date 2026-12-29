<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use DateTimeImmutable;
use DateTimeZone;
use WC_Order;
use WC_Payment_Gateway;

/**
 * "Pay on account": offered only to a buyer whose company or group has payment terms. The order goes on hold
 * with its due date (net N days from the order) in the order meta `_wcb2b_due` and a note; the shop marks it
 * paid when the money arrives.
 */
final class TermsGateway extends WC_Payment_Gateway
{
    public const ID = 'wcb2b_terms';
    public const DUE = '_wcb2b_due';
    private const DOMAIN = 'wp-woo-b2b-companies';

    /** @api WooCommerce creates its gateways by class name. */
    public function __construct()
    {
        $this->id = self::ID;
        $this->method_title = __('Pay on account (payment terms)', self::DOMAIN);
        $this->method_description = __('For companies and customer groups with payment terms: the order is placed now and paid by its due date.', self::DOMAIN);
        $this->has_fields = false;
        $this->init_form_fields();
        $this->init_settings();
        $title = $this->get_option('title', __('Pay on account', self::DOMAIN));
        $this->title = $title !== '' ? $title : __('Pay on account', self::DOMAIN);
        $this->enabled = $this->get_option('enabled', 'yes');
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, function (): void {
            $this->process_admin_options();
        });
    }

    public static function register(): void
    {
        add_filter('woocommerce_payment_gateways', static function (mixed $gateways): mixed {
            if (is_array($gateways)) {
                $gateways[] = self::class;
            }

            return $gateways;
        });
    }

    #[\Override]
    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => ['title' => __('Enable', self::DOMAIN), 'type' => 'checkbox', 'label' => __('Offer to buyers with payment terms', self::DOMAIN), 'default' => 'yes'],
            'title' => ['title' => __('Title', self::DOMAIN), 'type' => 'text', 'default' => __('Pay on account', self::DOMAIN)],
        ];
    }

    #[\Override]
    public function is_available(): bool
    {
        return parent::is_available() && Buyer::terms()->netDays !== null;
    }

    #[\Override]
    public function get_description(): string
    {
        $days = Buyer::terms()->netDays;

        return $days === null ? '' : ($days === 0
            ? __('Due on receipt of the invoice.', self::DOMAIN)
            /* translators: %d: payment terms in days */
            : sprintf(__('Net %d: due %d days after the order.', self::DOMAIN), $days, $days));
    }

    /**
     * @param int $order_id
     *
     * @return array{result: string, redirect?: string}
     */
    #[\Override]
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        $terms = Buyer::terms();
        if (!$order instanceof WC_Order || $terms->netDays === null) {
            wc_add_notice(__('Your account has no payment terms.', self::DOMAIN), 'error');

            return ['result' => 'failure'];
        }
        $due = $terms->due(new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $order->update_meta_data(self::DUE, $due === null ? '' : $due->format('Y-m-d'));
        $order->update_status('on-hold', sprintf(
            /* translators: 1: payment terms in days, 2: due date */
            __('On account, net %1$d: due %2$s.', self::DOMAIN),
            $terms->netDays,
            $due === null ? '' : wc_format_datetime(new \WC_DateTime('@' . $due->getTimestamp())),
        ));
        wc_maybe_reduce_stock_levels($order->get_id());
        WC()->cart->empty_cart();

        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }
}

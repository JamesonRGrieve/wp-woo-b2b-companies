<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace WooB2bCompanies\Wp;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** "Pay on account" in the block checkout. The gateway itself says who may use it. */
final class TermsBlock extends AbstractPaymentMethodType
{
    /** @var string */
    protected $name = TermsGateway::ID;

    private const SCRIPT = <<<'JS'
        (() => {
            const { createElement } = window.wp.element;
            const { decodeEntities } = window.wp.htmlEntities;
            const data = window.wc.wcSettings.getPaymentMethodData('wcb2b_terms', {});
            const title = decodeEntities(data.title || '');
            const text = createElement('p', null, decodeEntities(data.description || ''));
            window.wc.wcBlocksRegistry.registerPaymentMethod({
                name: 'wcb2b_terms',
                label: createElement('span', null, title),
                ariaLabel: title,
                content: text,
                edit: text,
                canMakePayment: () => true,
                supports: { features: data.supports || [] },
            });
        })();
        JS;

    private ?TermsGateway $gateway = null;

    /** @api */
    #[\Override]
    public function initialize(): void
    {
        $this->gateway = new TermsGateway();
    }

    #[\Override]
    public function is_active(): bool
    {
        return $this->gateway?->is_available() ?? false;
    }

    /** @return list<string> */
    #[\Override]
    public function get_payment_method_script_handles(): array
    {
        $handle = 'wcb2b-terms';
        wp_register_script($handle, false, ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'], null, true);
        wp_add_inline_script($handle, self::SCRIPT);

        return [$handle];
    }

    /** @return array{title: string, description: string, supports: list<string>} */
    #[\Override]
    public function get_payment_method_data(): array
    {
        return [
            'title' => $this->gateway?->get_title() ?? '',
            'description' => $this->gateway?->get_description() ?? '',
            'supports' => ['products'],
        ];
    }
}

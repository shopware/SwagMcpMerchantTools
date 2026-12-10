<?php declare(strict_types=1);

namespace Swag\McpMerchantTools\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Mcp\Attribute\McpToolDependsOn;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;

/**
 * @experimental stableVersion:v6.8.0 feature:MCP_SERVER
 */
#[McpTool(name: 'merchant-cart-checkout', title: 'Cart Checkout', description: 'Turns a cart into a real order — place the order, complete the purchase, convert cart to order. If you already have a cart token, call this directly; do not re-create the cart. Requires that token plus salesChannelId and a customerId (registered customer). Payment and shipping methods are optional: omit them for the channel defaults, and if you don\'t already know the method IDs, merchant-checkout-methods will tell you. Defaults to dryRun=true for order preview.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false))]
#[McpToolDependsOn('merchant-cart-manage')]
#[McpToolGroup('merchant-sales', description: 'Sell through a sales channel: search products with storefront prices, build a cart, check the payment and shipping methods, and place the order.')]
#[McpToolRequires('sales_channel:read')]
#[McpToolRequires('order:create')]
class CartCheckoutTool extends McpToolResponse
{
    /**
     * @internal
     */
    public function __construct(
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly CartService $cartService,
        private readonly McpContextProvider $contextProvider,
        private readonly DefinitionInstanceRegistry $registry,
    ) {
    }

    public function __invoke(
        string $salesChannelId,
        string $token,
        string $customerId,
        string $paymentMethodId = '',
        string $shippingMethodId = '',
        bool $dryRun = true,
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, 'sales_channel:read', 'order:create')) {
            return $error;
        }

        try {
            $salesChannelContext = $this->contextService->get(new SalesChannelContextServiceParameters(
                salesChannelId: $salesChannelId,
                token: $token,
                customerId: $customerId,
            ));

            if ($paymentMethodId !== '') {
                $criteria = new Criteria([$paymentMethodId]);
                $criteria->addFilter(new EqualsFilter('salesChannels.id', $salesChannelId));
                if ($this->registry->getRepository('payment_method')->searchIds($criteria, $context)->firstId() === null) {
                    return McpToolResult::failure(\sprintf('Payment method "%s" does not exist or is not available in this sales channel.', $paymentMethodId));
                }
            }

            if ($shippingMethodId !== '') {
                $criteria = new Criteria([$shippingMethodId]);
                $criteria->addFilter(new EqualsFilter('salesChannels.id', $salesChannelId));
                if ($this->registry->getRepository('shipping_method')->searchIds($criteria, $context)->firstId() === null) {
                    return McpToolResult::failure(\sprintf('Shipping method "%s" does not exist or is not available in this sales channel.', $shippingMethodId));
                }
            }

            $cart = $this->cartService->getCart($token, $salesChannelContext);

            if ($cart->getLineItems()->count() === 0) {
                return McpToolResult::failure('Cart is empty. Add items with merchant-cart-manage first.');
            }

            $lineItems = [];
            foreach ($cart->getLineItems()->getElements() as $item) {
                $lineItems[] = [
                    'id' => $item->getId(),
                    'label' => $item->getLabel(),
                    'quantity' => $item->getQuantity(),
                    'totalPrice' => $item->getPrice()?->getTotalPrice(),
                ];
            }

            if ($dryRun) {
                $effectivePaymentMethodId = $paymentMethodId !== '' ? $paymentMethodId : $salesChannelContext->getPaymentMethod()->getId();
                $effectiveShippingMethodId = $shippingMethodId !== '' ? $shippingMethodId : $salesChannelContext->getShippingMethod()->getId();

                $meta = ['dryRun' => true];
                if ($shippingMethodId !== '' && $shippingMethodId !== $salesChannelContext->getShippingMethod()->getId()) {
                    $meta['note'] = 'Shipping cost in this preview reflects the context default, not the requested shippingMethodId. Totals may differ on commit.';
                }

                return McpToolResult::success([
                    'token' => $token,
                    'customerId' => $customerId,
                    'lineItems' => $lineItems,
                    'totalPrice' => $cart->getPrice()->getTotalPrice(),
                    'netPrice' => $cart->getPrice()->getNetPrice(),
                    'taxAmount' => $cart->getPrice()->getCalculatedTaxes()->getAmount(),
                    'paymentMethodId' => $effectivePaymentMethodId,
                    'shippingMethodId' => $effectiveShippingMethodId,
                ], $meta);
            }

            $data = [];
            if ($paymentMethodId !== '') {
                $data['paymentMethodId'] = $paymentMethodId;
            }
            if ($shippingMethodId !== '') {
                $data['shippingMethodId'] = $shippingMethodId;
            }

            $orderId = $this->cartService->order($cart, $salesChannelContext, new RequestDataBag($data));

            return McpToolResult::success([
                'orderId' => $orderId,
                'totalPrice' => $cart->getPrice()->getTotalPrice(),
                'itemCount' => \count($lineItems),
            ], ['dryRun' => false]);
        } catch (\Throwable $e) {
            return McpToolResult::failure($e->getMessage());
        }
    }
}

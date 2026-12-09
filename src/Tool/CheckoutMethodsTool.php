<?php declare(strict_types=1);

namespace Swag\McpMerchantTools\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Shipping\SalesChannel\AbstractShippingMethodRoute;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Swag\McpMerchantTools\Tool\Concern\RequiresPrivileges;
use Symfony\Component\HttpFoundation\Request;

/**
 * @experimental stableVersion:v6.8.0 feature:MCP_SERVER
 */
#[McpTool(name: 'merchant-checkout-methods', title: 'Checkout Methods', description: 'Which payment methods and delivery options a sales channel offers at checkout — including whether customers can pay by a specific method. Use type "payment" for payment methods only, "shipping" for shipping methods only, or "all" for both. Read-only: it returns method names and IDs, it never places an order — merchant-cart-checkout does that.', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
#[McpToolGroup('merchant-sales')]
#[McpToolRequires('sales_channel:read')]
class CheckoutMethodsTool extends McpToolResponse
{
    use RequiresPrivileges;

    /**
     * @internal
     */
    public function __construct(
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly AbstractPaymentMethodRoute $paymentMethodRoute,
        private readonly AbstractShippingMethodRoute $shippingMethodRoute,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        string $salesChannelId,
        string $type = 'all',
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, 'sales_channel:read')) {
            return $error;
        }

        $methodType = CheckoutMethodType::tryFrom($type);
        if ($methodType === null) {
            return McpToolResult::failure(\sprintf('Invalid type "%s". Must be one of: %s', $type, implode(', ', array_column(CheckoutMethodType::cases(), 'value'))));
        }

        try {
            $context = $this->contextService->get(new SalesChannelContextServiceParameters(
                salesChannelId: $salesChannelId,
                token: Random::getAlphanumericString(32),
            ));

            $request = new Request(['onlyAvailable' => 1]);
            $result = [];

            if ($methodType === CheckoutMethodType::Payment || $methodType === CheckoutMethodType::All) {
                $paymentMethods = $this->paymentMethodRoute->load($request, $context, new Criteria())->getPaymentMethods();
                $result['paymentMethods'] = array_values(array_map(
                    static fn (PaymentMethodEntity $method) => [
                        'id' => $method->getId(),
                        'name' => $method->getTranslation('name'),
                        'description' => $method->getTranslation('description'),
                        'active' => $method->getActive(),
                        'position' => $method->getPosition(),
                    ],
                    $paymentMethods->getElements(),
                ));
            }

            if ($methodType === CheckoutMethodType::Shipping || $methodType === CheckoutMethodType::All) {
                $shippingMethods = $this->shippingMethodRoute->load($request, $context, new Criteria())->getShippingMethods();
                $result['shippingMethods'] = array_values(array_map(
                    static fn (ShippingMethodEntity $method) => [
                        'id' => $method->getId(),
                        'name' => $method->getTranslation('name'),
                        'description' => $method->getTranslation('description'),
                        'active' => $method->getActive(),
                    ],
                    $shippingMethods->getElements(),
                ));
            }

            return McpToolResult::success($result);
        } catch (\Throwable $e) {
            return McpToolResult::failure($e->getMessage());
        }
    }
}

<?php declare(strict_types=1);

namespace Swag\McpMerchantTools\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Swag\McpMerchantTools\Tool\Concern\RequiresPrivileges;

/**
 * @experimental stableVersion:v6.8.0 feature:MCP_SERVER
 */
#[McpTool(name: 'merchant-order-summary', title: 'Order Summary', description: 'The right tool when the user names ONE order and wants everything about it — customer, line items, payment status, delivery status. Provide either orderNumber (e.g. "10001") or orderId (UUID). Single order only: shopware-entity-search handles multi-order queries. Read-only: it never alters the order; shopware-order-state does that. Returns {success, data: {id, orderNumber, status, amountTotal, customer, lineItems, transactions, deliveries}}.', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
#[McpToolGroup('merchant-analytics')]
#[McpToolRequires('order:read')]
class OrderSummaryTool extends McpToolResponse
{
    use RequiresPrivileges;

    /**
     * @internal
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(string $orderNumber = '', string $orderId = ''): McpToolResult
    {
        if ($orderNumber === '' && $orderId === '') {
            return McpToolResult::failure('Provide either orderNumber or orderId.');
        }

        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, 'order:read')) {
            return $error;
        }

        $repository = $this->registry->getRepository('order');

        $criteria = $orderId !== ''
            ? new Criteria([$orderId])
            : new Criteria();

        if ($orderId === '' && $orderNumber !== '') {
            $criteria->addFilter(new EqualsFilter('orderNumber', $orderNumber));
        }

        $criteria->setLimit(1);
        $criteria->addAssociation('lineItems');
        $criteria->addAssociation('transactions.stateMachineState');
        $criteria->addAssociation('deliveries.stateMachineState');
        $criteria->addAssociation('stateMachineState');
        $criteria->addAssociation('orderCustomer');
        $criteria->addAssociation('currency');

        $result = $repository->search($criteria, $context);

        $order = $result->getEntities()->first();

        if (!$order instanceof OrderEntity) {
            return McpToolResult::failure('Order not found.');
        }

        $lineItems = [];
        foreach ($order->getLineItems()?->getElements() ?? [] as $item) {
            \assert($item instanceof OrderLineItemEntity);
            $lineItems[] = [
                'label' => $item->getLabel(),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $item->getUnitPrice(),
                'totalPrice' => $item->getTotalPrice(),
                'productId' => $item->getProductId(),
            ];
        }

        $transactions = [];
        foreach ($order->getTransactions()?->getElements() ?? [] as $tx) {
            \assert($tx instanceof OrderTransactionEntity);
            $transactions[] = [
                'status' => $tx->getStateMachineState()?->getTechnicalName(),
                'amount' => $tx->getAmount()->getTotalPrice(),
            ];
        }

        $deliveries = [];
        foreach ($order->getDeliveries()?->getElements() ?? [] as $delivery) {
            \assert($delivery instanceof OrderDeliveryEntity);
            $deliveries[] = [
                'status' => $delivery->getStateMachineState()?->getTechnicalName(),
            ];
        }

        return McpToolResult::success([
            'id' => $order->getId(),
            'orderNumber' => $order->getOrderNumber(),
            'orderDateTime' => $order->getOrderDateTime()->format('c'),
            'status' => $order->getStateMachineState()?->getTechnicalName(),
            'amountTotal' => $order->getAmountTotal(),
            'amountNet' => $order->getAmountNet(),
            'shippingTotal' => $order->getShippingTotal(),
            'currencyIsoCode' => $order->getCurrency()?->getIsoCode(),
            'customer' => [
                'email' => $order->getOrderCustomer()?->getEmail(),
                'firstName' => $order->getOrderCustomer()?->getFirstName(),
                'lastName' => $order->getOrderCustomer()?->getLastName(),
            ],
            'lineItems' => $lineItems,
            'transactions' => $transactions,
            'deliveries' => $deliveries,
        ]);
    }
}

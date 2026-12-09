<?php declare(strict_types=1);

namespace Swag\McpMerchantTools\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Swag\McpMerchantTools\Tool\Concern\RequiresPrivileges;

/**
 * @experimental stableVersion:v6.8.0 feature:MCP_SERVER
 */
#[McpTool(name: 'merchant-customer-lookup', title: 'Customer Lookup', description: 'Pull up one customer account by email, customer number, or UUID — profile plus order history and lifetime order total. Provide at least one identifier. Single customer only: shopware-entity-search handles requests that span more than one customer. Returns {success, data: {id, email, customerNumber, firstName, lastName, group, orderCount, orderTotalAmount, recentOrders: [...]}}.', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
#[McpToolGroup('merchant-analytics')]
#[McpToolRequires('customer:read')]
class CustomerLookupTool extends McpToolResponse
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

    public function __invoke(string $email = '', string $customerNumber = '', string $customerId = ''): McpToolResult
    {
        if ($email === '' && $customerNumber === '' && $customerId === '') {
            return McpToolResult::failure('Provide at least one of: email, customerNumber, or customerId.');
        }

        $context = $this->contextProvider->getContext();

        if ($error = $this->requirePrivilegeResult($context, 'customer:read')) {
            return $error;
        }

        $repository = $this->registry->getRepository('customer');

        $criteria = $customerId !== ''
            ? new Criteria([$customerId])
            : new Criteria();

        if ($customerId === '' && $email !== '') {
            $criteria->addFilter(new EqualsFilter('email', $email));
        } elseif ($customerId === '' && $customerNumber !== '') {
            $criteria->addFilter(new EqualsFilter('customerNumber', $customerNumber));
        }

        $criteria->setLimit(1);
        $criteria->addAssociation('group');
        $criteria->addAssociation('defaultBillingAddress.country');
        $criteria->addAssociation('defaultShippingAddress.country');

        $orderCustomerAssoc = $criteria->getAssociation('orderCustomers');
        $orderCustomerAssoc->setLimit(10);
        $orderCustomerAssoc->addAssociation('order.stateMachineState');
        $orderCustomerAssoc->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING));

        $result = $repository->search($criteria, $context);

        $customer = $result->getEntities()->first();

        if (!$customer instanceof CustomerEntity) {
            return McpToolResult::failure('Customer not found.');
        }

        $recentOrders = [];
        foreach ($customer->getOrderCustomers()?->getElements() ?? [] as $orderCustomer) {
            $order = $orderCustomer->getOrder();

            if ($order === null) {
                continue;
            }

            $recentOrders[] = [
                'orderNumber' => $order->getOrderNumber(),
                'status' => $order->getStateMachineState()?->getTechnicalName(),
                'amountTotal' => $order->getAmountTotal(),
                'orderDateTime' => $order->getOrderDateTime()->format('c'),
            ];
        }

        return McpToolResult::success([
            'id' => $customer->getId(),
            'email' => $customer->getEmail(),
            'customerNumber' => $customer->getCustomerNumber(),
            'firstName' => $customer->getFirstName(),
            'lastName' => $customer->getLastName(),
            'group' => $customer->getGroup()?->getName(),
            'active' => $customer->getActive(),
            'createdAt' => $customer->getCreatedAt()?->format('c'),
            'orderCount' => $customer->getOrderCount(),
            'orderTotalAmount' => $customer->getOrderTotalAmount(),
            'lastOrderDate' => $customer->getLastOrderDate()?->format('c'),
            'recentOrders' => $recentOrders,
        ]);
    }
}

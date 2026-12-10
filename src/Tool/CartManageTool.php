<?php declare(strict_types=1);

namespace Swag\McpMerchantTools\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequires;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceInterface;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextServiceParameters;
use Swag\McpMerchantTools\Tool\Concern\RequiresPrivileges;

/**
 * @experimental stableVersion:v6.8.0 feature:MCP_SERVER
 */
#[McpTool(name: 'merchant-cart-manage', title: 'Cart Manage', description: 'Manage a storefront shopping cart. Actions: "create" (new cart, returns token), "add" (add product by productId), "remove" (remove by lineItemId), "update" (change quantity by lineItemId), "get" (view current cart). Requires salesChannelId (see shopware://sales-channels resource). All actions except "create" require the token returned by "create". Optionally pass customerId for customer-specific pricing. Edits line items only — it never places or converts the cart into an order; merchant-cart-checkout does that.', annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false))]
#[McpToolGroup('merchant-sales')]
#[McpToolRequires('sales_channel:read')]
#[McpToolRequires('product:read')]
class CartManageTool extends McpToolResponse
{
    use RequiresPrivileges;

    /**
     * @internal
     */
    public function __construct(
        private readonly SalesChannelContextServiceInterface $contextService,
        private readonly CartService $cartService,
        private readonly McpContextProvider $contextProvider,
    ) {
    }

    public function __invoke(
        string $salesChannelId,
        string $action,
        string $token = '',
        string $productId = '',
        int $quantity = 1,
        string $lineItemId = '',
        ?string $customerId = null,
    ): McpToolResult {
        $context = $this->contextProvider->getContext();

        // #[McpToolRequires] only tells operators which privileges to grant; core does not enforce it at runtime.
        // The cart itself has no ACL privilege: it is not a DAL entity and is only reachable by its token.
        // So the tool declares the privileges it can and enforces them here.
        if ($error = $this->requirePrivilegeResult($context, 'sales_channel:read', 'product:read')) {
            return $error;
        }

        // customer:read is only needed when customerId is passed.
        // It is not declared because a conditional #[McpToolRequires(whenArgument: ...)] does not exist in shopware/core 6.7.16.
        if ($customerId !== null && $customerId !== '' && $error = $this->requirePrivilegeResult($context, 'customer:read')) {
            return $error;
        }

        $cartAction = CartAction::tryFrom($action);
        if ($cartAction === null) {
            return McpToolResult::failure(\sprintf('Invalid action "%s". Must be one of: %s', $action, implode(', ', array_column(CartAction::cases(), 'value'))));
        }

        if ($cartAction !== CartAction::Create && $token === '') {
            return McpToolResult::failure('Token is required for action "' . $action . '". Use action "create" first to get a token.');
        }

        try {
            return match ($cartAction) {
                CartAction::Create => $this->handleCreate($salesChannelId, $customerId),
                CartAction::Add => $this->handleAdd($salesChannelId, $token, $productId, $quantity, $customerId),
                CartAction::Remove => $this->handleRemove($salesChannelId, $token, $lineItemId, $customerId),
                CartAction::Update => $this->handleUpdate($salesChannelId, $token, $lineItemId, $quantity, $customerId),
                CartAction::Get => $this->handleGet($salesChannelId, $token, $customerId),
            };
        } catch (\Throwable $e) {
            return McpToolResult::failure($e->getMessage());
        }
    }

    private function handleCreate(string $salesChannelId, ?string $customerId): McpToolResult
    {
        $token = Random::getAlphanumericString(32);

        $this->contextService->get(new SalesChannelContextServiceParameters(
            salesChannelId: $salesChannelId,
            token: $token,
            customerId: $customerId,
        ));

        $this->cartService->createNew($token);

        return McpToolResult::success([
            'token' => $token,
            'lineItems' => [],
            'totalPrice' => 0.0,
            'itemCount' => 0,
        ]);
    }

    private function handleAdd(string $salesChannelId, string $token, string $productId, int $quantity, ?string $customerId): McpToolResult
    {
        if ($productId === '') {
            return McpToolResult::failure('productId is required for action "add".');
        }

        $context = $this->contextService->get(new SalesChannelContextServiceParameters(
            salesChannelId: $salesChannelId,
            token: $token,
            customerId: $customerId,
        ));

        $cart = $this->cartService->getCart($token, $context);
        $lineItem = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, $quantity);
        $cart = $this->cartService->add($cart, $lineItem, $context);

        return $this->formatCart($cart, $token);
    }

    private function handleRemove(string $salesChannelId, string $token, string $lineItemId, ?string $customerId): McpToolResult
    {
        if ($lineItemId === '') {
            return McpToolResult::failure('lineItemId is required for action "remove".');
        }

        $context = $this->contextService->get(new SalesChannelContextServiceParameters(
            salesChannelId: $salesChannelId,
            token: $token,
            customerId: $customerId,
        ));

        $cart = $this->cartService->getCart($token, $context);
        $cart = $this->cartService->remove($cart, $lineItemId, $context);

        return $this->formatCart($cart, $token);
    }

    private function handleUpdate(string $salesChannelId, string $token, string $lineItemId, int $quantity, ?string $customerId): McpToolResult
    {
        if ($lineItemId === '') {
            return McpToolResult::failure('lineItemId is required for action "update".');
        }

        $context = $this->contextService->get(new SalesChannelContextServiceParameters(
            salesChannelId: $salesChannelId,
            token: $token,
            customerId: $customerId,
        ));

        $cart = $this->cartService->getCart($token, $context);
        $cart = $this->cartService->changeQuantity($cart, $lineItemId, $quantity, $context);

        return $this->formatCart($cart, $token);
    }

    private function handleGet(string $salesChannelId, string $token, ?string $customerId): McpToolResult
    {
        $context = $this->contextService->get(new SalesChannelContextServiceParameters(
            salesChannelId: $salesChannelId,
            token: $token,
            customerId: $customerId,
        ));

        $cart = $this->cartService->getCart($token, $context);

        return $this->formatCart($cart, $token);
    }

    private function formatCart(Cart $cart, string $token): McpToolResult
    {
        $lineItems = [];
        foreach ($cart->getLineItems()->getElements() as $item) {
            $lineItems[] = [
                'id' => $item->getId(),
                'type' => $item->getType(),
                'label' => $item->getLabel(),
                'quantity' => $item->getQuantity(),
                'unitPrice' => $item->getPrice()?->getUnitPrice(),
                'totalPrice' => $item->getPrice()?->getTotalPrice(),
                'productId' => $item->getReferencedId(),
            ];
        }

        return McpToolResult::success([
            'token' => $token,
            'lineItems' => $lineItems,
            'totalPrice' => $cart->getPrice()->getTotalPrice(),
            'netPrice' => $cart->getPrice()->getNetPrice(),
            'taxAmount' => $cart->getPrice()->getCalculatedTaxes()->getAmount(),
            'itemCount' => $cart->getLineItems()->count(),
        ]);
    }
}

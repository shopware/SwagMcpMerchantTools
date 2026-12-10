<?php declare(strict_types=1);

namespace Swag\McpMerchantTools\Tests\Unit\Tool;

use Mcp\Capability\Attribute\McpTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Swag\McpMerchantTools\Tool\BestsellerReportTool;
use Swag\McpMerchantTools\Tool\CartCheckoutTool;
use Swag\McpMerchantTools\Tool\CartManageTool;
use Swag\McpMerchantTools\Tool\CheckoutMethodsTool;
use Swag\McpMerchantTools\Tool\CustomerLookupTool;
use Swag\McpMerchantTools\Tool\OrderSummaryTool;
use Swag\McpMerchantTools\Tool\ProductCreateTool;
use Swag\McpMerchantTools\Tool\RevenueReportTool;
use Swag\McpMerchantTools\Tool\StorefrontSearchTool;

/**
 * Pins the tool annotations clients receive in `tools/list`. Clients ask the user before every call of a
 * tool that is not marked read-only, and skip the question for one that is.
 *
 * @internal
 */
final class ToolAnnotationsTest extends TestCase
{
    /**
     * @param class-string $toolClass
     * @param array<string, bool> $expected
     */
    #[DataProvider('toolProvider')]
    public function testToolAnnotations(string $toolClass, array $expected): void
    {
        $attributes = (new \ReflectionClass($toolClass))->getAttributes(McpTool::class);
        static::assertCount(1, $attributes);

        $annotations = $attributes[0]->newInstance()->annotations;
        static::assertNotNull($annotations, \sprintf('%s must declare annotations.', $toolClass));
        static::assertSame($expected, $annotations->jsonSerialize());
    }

    /**
     * @return array<string, array{class-string, array<string, bool>}>
     */
    public static function toolProvider(): array
    {
        $readOnly = ['readOnlyHint' => true, 'openWorldHint' => false];
        $createsData = ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];

        return [
            'OrderSummaryTool' => [OrderSummaryTool::class, $readOnly],
            'CustomerLookupTool' => [CustomerLookupTool::class, $readOnly],
            'RevenueReportTool' => [RevenueReportTool::class, $readOnly],
            'BestsellerReportTool' => [BestsellerReportTool::class, $readOnly],
            'StorefrontSearchTool' => [StorefrontSearchTool::class, $readOnly],
            'CheckoutMethodsTool' => [CheckoutMethodsTool::class, $readOnly],
            'CartManageTool' => [CartManageTool::class, $createsData],
            'CartCheckoutTool' => [CartCheckoutTool::class, $createsData],
            'ProductCreateTool' => [ProductCreateTool::class, $createsData],
        ];
    }
}

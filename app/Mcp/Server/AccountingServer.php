<?php

namespace App\Mcp\Server;

use App\Mcp\Auth\TokenAuthenticator;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\ApproveInvoiceTool;
use App\Mcp\Tools\ChangeChequeStatusTool;
use App\Mcp\Tools\CreateBankAccountTool;
use App\Mcp\Tools\CreateChequeTool;
use App\Mcp\Tools\CreateCustomerTool;
use App\Mcp\Tools\CreateDocumentTool;
use App\Mcp\Tools\CreateInvoicePaymentTool;
use App\Mcp\Tools\CreateInvoiceTool;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\CreateSubjectTool;
use App\Mcp\Tools\FindMenuTool;
use App\Mcp\Tools\GetBankAccountTool;
use App\Mcp\Tools\GetChequeTool;
use App\Mcp\Tools\GetCurrentContextTool;
use App\Mcp\Tools\GetCustomerBalanceTool;
use App\Mcp\Tools\GetCustomerTool;
use App\Mcp\Tools\GetDocumentTool;
use App\Mcp\Tools\GetFinancialSummaryTool;
use App\Mcp\Tools\GetInvoicesSummaryTool;
use App\Mcp\Tools\GetInvoiceTool;
use App\Mcp\Tools\GetMonthlyForecastsTool;
use App\Mcp\Tools\GetProductMovementsTool;
use App\Mcp\Tools\GetProductTool;
use App\Mcp\Tools\GetProfitLossTool;
use App\Mcp\Tools\GetSubjectLedgerTool;
use App\Mcp\Tools\ListActivityLogsTool;
use App\Mcp\Tools\ListBankAccountsTool;
use App\Mcp\Tools\ListChequebooksTool;
use App\Mcp\Tools\ListChequesTool;
use App\Mcp\Tools\ListCustomersTool;
use App\Mcp\Tools\ListDocumentsTool;
use App\Mcp\Tools\ListForecastSubjectsTool;
use App\Mcp\Tools\ListGuidesTool;
use App\Mcp\Tools\ListInvoicesTool;
use App\Mcp\Tools\ListProductsTool;
use App\Mcp\Tools\ListSubjectsTool;
use App\Mcp\Tools\ReadGuideTool;
use App\Mcp\Tools\SaveMonthlyForecastTool;
use App\Mcp\Tools\UpdateCustomerTool;
use App\Mcp\Tools\UpdateDocumentTool;
use App\Mcp\Tools\UpdateInvoiceTool;
use App\Mcp\Tools\UpdateProductTool;
use App\Services\ActivityLogService;
use Illuminate\Auth\AuthenticationException;
use Laravel\Mcp\Server;

class AccountingServer extends Server
{
    protected string $name = 'FreeAmir Accounting';

    protected string $version = '1.0.0';

    protected array $capabilities = [self::CAPABILITY_TOOLS => ['listChanged' => false]];

    private const TOOL_CLASSES = [
        GetCurrentContextTool::class,
        ListGuidesTool::class,
        ReadGuideTool::class,
        FindMenuTool::class,
        GetProfitLossTool::class,
        GetMonthlyForecastsTool::class,
        ListForecastSubjectsTool::class,
        SaveMonthlyForecastTool::class,
        GetFinancialSummaryTool::class,
        GetInvoicesSummaryTool::class,
        ListInvoicesTool::class,
        GetInvoiceTool::class,
        GetCustomerBalanceTool::class,
        ListCustomersTool::class,
        GetCustomerTool::class,
        ListProductsTool::class,
        GetProductTool::class,
        GetProductMovementsTool::class,
        ListBankAccountsTool::class,
        GetBankAccountTool::class,
        ListSubjectsTool::class,
        GetSubjectLedgerTool::class,
        ListDocumentsTool::class,
        GetDocumentTool::class,
        ListChequesTool::class,
        GetChequeTool::class,
        ListChequebooksTool::class,
        ListActivityLogsTool::class,
        CreateCustomerTool::class,
        UpdateCustomerTool::class,
        CreateProductTool::class,
        CreateInvoiceTool::class,
        CreateInvoicePaymentTool::class,
        CreateSubjectTool::class,
        CreateBankAccountTool::class,
        CreateDocumentTool::class,
        CreateChequeTool::class,
        ChangeChequeStatusTool::class,
        UpdateDocumentTool::class,
        ApproveInvoiceTool::class,
        UpdateInvoiceTool::class,
        UpdateProductTool::class,
    ];

    protected array $tools = self::TOOL_CLASSES;

    public static function toolClasses(): array
    {
        return self::TOOL_CLASSES;
    }

    private ?string $token = null;

    public function useToken(#[\SensitiveParameter] string $token): void
    {
        $this->token = $token;
    }

    public function handle(string $rawMessage): void
    {
        // Revalidate every stdio message, including token revocation and permission changes.
        $context = app(TokenAuthenticator::class)->authenticate($this->token ?? request()->bearerToken());
        if (! $context?->userCan('api.access')) {
            throw new AuthenticationException('A valid token and api.access permission are required.');
        }

        $this->instructions = config('mcp-server.instructions');
        // Model changes made through MCP are recorded with channel 'mcp' so the activity log can tell them from web changes.
        app(ActivityLogService::class)->withChannel('mcp', fn () => ContextResolver::withAuthContext($context, fn () => parent::handle($rawMessage)));
    }
}

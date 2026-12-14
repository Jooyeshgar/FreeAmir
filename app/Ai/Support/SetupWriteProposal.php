<?php

namespace App\Ai\Support;

use App\Ai\Tools\CompanySetupTool;
use App\Mcp\Tools\AccountingTool;
use App\Mcp\Tools\CreateBankAccountTool;
use App\Mcp\Tools\CreateCustomerTool;
use App\Mcp\Tools\CreateDocumentTool;
use App\Mcp\Tools\CreateInvoiceTool;
use App\Mcp\Tools\CreateProductTool;
use App\Mcp\Tools\CreateSubjectTool;
use App\Services\OnboardingWizardService;
use Illuminate\Support\Str;

class SetupWriteProposal
{
    private const SHARED_TOOLS = [
        'create_customer' => CreateCustomerTool::class,
        'create_product' => CreateProductTool::class,
        'create_subject' => CreateSubjectTool::class,
        'create_bank_account' => CreateBankAccountTool::class,
        'create_invoice' => CreateInvoiceTool::class,
        'create_document' => CreateDocumentTool::class,
    ];

    public ?array $proposal = null;

    /**
     * Setup writes are reviewed by the user before they are saved. Invoices and documents are reviewed only for
     * the setup records they create: beginning inventory invoices and the opening document (document number 1).
     */
    public static function requiresReview(string $tool, array $arguments = []): bool
    {
        return match ($tool) {
            'create_invoice' => ($arguments['invoice_type'] ?? null) === 'beginning_inventory',
            'create_document' => (int) ($arguments['number'] ?? 0) === 1,
            'set_company_setup_step' => true,
            default => isset(self::SHARED_TOOLS[$tool]),
        };
    }

    public static function tool(string $name): ?AccountingTool
    {
        if ($name === 'set_company_setup_step') {
            return new CompanySetupTool($name, app(OnboardingWizardService::class));
        }

        return isset(self::SHARED_TOOLS[$name]) ? app(self::SHARED_TOOLS[$name]) : null;
    }

    public function propose(string $tool, array $arguments): string
    {
        if ($this->proposal !== null) {
            return 'Only one action can be reviewed at a time. Ask the user to review the pending action first.';
        }

        // The request forces the active fiscal year separately from the model's arguments.
        unset($arguments['fiscal_year_id'], $arguments['year']);
        if (strlen(json_encode($arguments, JSON_THROW_ON_ERROR)) > 24000) {
            return 'The proposed action is too large to review. Ask the user to submit it through the wizard.';
        }

        $this->proposal = ['id' => (string) Str::uuid(), 'tool' => $tool, 'arguments' => $arguments];

        return 'Review required. No records have changed. Summarize the exact proposed action, including names, dates, amounts and currency when applicable, and ask the user to use the review buttons. A chat reply cannot execute the action.';
    }
}

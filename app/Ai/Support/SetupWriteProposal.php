<?php

namespace App\Ai\Support;

use App\Ai\Tools\CompanySetupTool;
use App\Mcp\Tools\AccountingTool;
use App\Mcp\Tools\CreateCustomerTool;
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
    ];

    public ?array $proposal = null;

    public static function requiresReview(string $tool): bool
    {
        return isset(self::SHARED_TOOLS[$tool])
            || (isset(CompanySetupTool::ACTIONS[$tool]) && ! in_array($tool, ['get_company_setup', 'search_setup_banks'], true));
    }

    public static function tool(string $name): ?AccountingTool
    {
        if (! self::requiresReview($name)) {
            return null;
        }

        return isset(self::SHARED_TOOLS[$name])
            ? app(self::SHARED_TOOLS[$name])
            : new CompanySetupTool($name, app(OnboardingWizardService::class));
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

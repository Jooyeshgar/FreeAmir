<?php

namespace App\Ai\Tools;

use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\AccountingTool;
use App\Models\FiscalYear;
use App\Services\FiscalYearMutationGuard;
use App\Services\OnboardingWizardService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

/**
 * Company setup progress shared with the onboarding wizard. Records themselves are created and looked up
 * with the regular accounting tools (create_bank_account, create_subject, create_customer, create_product,
 * create_invoice, create_document).
 */
class CompanySetupTool extends AccountingTool
{
    private const STEPS = ['banks', 'customers', 'partners', 'inventory', 'opening'];

    public const ACTIONS = [
        'get_company_setup' => 'Check company setup progress for the active fiscal year and load the setup instructions.',
        'set_company_setup_step' => 'Propose skipping or resuming a company setup step.',
    ];

    public function __construct(string $action, private readonly OnboardingWizardService $wizard)
    {
        $this->name = $action;
        $this->description = self::ACTIONS[$action];
        $this->readOnlyHint = $action === 'get_company_setup';
    }

    public function shouldRegister(): bool
    {
        $user = ContextResolver::authContext()?->user;

        return $user && $this->wizard->canAccessWizard($user);
    }

    public function schema(JsonSchema $schema): array
    {
        return match ($this->name) {
            'get_company_setup' => [],
            'set_company_setup_step' => [
                'step' => $schema->string()->enum(self::STEPS)->required(),
                'skipped' => $schema->boolean()->required(),
            ],
        };
    }

    protected function rules(): array
    {
        return ['fiscal_year_id' => ['required', 'integer', 'min:1']] + match ($this->name) {
            'get_company_setup' => [],
            'set_company_setup_step' => ['step' => ['required', 'in:'.implode(',', self::STEPS)], 'skipped' => ['required', 'boolean']],
        };
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $user = ContextResolver::authContext()->user;

        if ($this->name === 'get_company_setup') {
            return $this->success([
                'steps' => $this->wizard->stepDefinitions($user),
                'closed' => $fiscalYear->isClosed(),
                'wizard_url' => route('onboarding.wizard'),
                'opening_document_form_url' => route('documents.create', ['opening' => 1]),
                'instructions' => self::instructions(),
            ]);
        }

        app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
        $skipped = (bool) $arguments['skipped'];
        $this->wizard->setStepSkipped($user, $arguments['step'], $skipped);

        return $this->success(['step' => $arguments['step'], 'skipped' => $skipped]);
    }

    public static function instructions(): string
    {
        return file_get_contents(resource_path(app()->isLocale('fa') ? 'ai/company-setup.fa.md' : 'ai/company-setup.en.md'));
    }
}

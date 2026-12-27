<?php

namespace App\Ai\Agents;

use App\Ai\Support\SetupWriteProposal;
use App\Ai\Tools\CompanySetupTool;
use App\Ai\Tools\Employee\CancelPersonnelRequestTool;
use App\Ai\Tools\Employee\CreatePersonnelRequestTool;
use App\Ai\Tools\Employee\EmployeeTool;
use App\Ai\Tools\Employee\GetMyProfileTool;
use App\Ai\Tools\Employee\ListMyAttendanceLogsTool;
use App\Ai\Tools\Employee\ListMyMonthlyAttendancesTool;
use App\Ai\Tools\Employee\ListMyPayrollsTool;
use App\Ai\Tools\Employee\ListMyPersonnelRequestsTool;
use App\Ai\Tools\McpAccountingToolAdapter;
use App\Ai\Tools\Memory\AddMemoryTool;
use App\Ai\Tools\Memory\DeleteMemoryTool;
use App\Ai\Tools\Memory\UpdateMemoryTool;
use App\Mcp\Auth\AuthContext;
use App\Mcp\Server\AccountingServer;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\AccountingTool;
use App\Mcp\Tools\ApproveInvoiceTool;
use App\Mcp\Tools\GetCurrentContextTool;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\AiMemoryService;
use App\Services\ExternalMcpService;
use App\Services\OnboardingWizardService;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\McpServerTool;

#[MaxSteps(10)]
class AccountingAssistantAgent implements Agent, Conversational, HasTools
{
    use Promptable;

    /**
     * @param  array<int, array{role: string, content: string}>  $history
     */
    public function __construct(
        private readonly User $user,
        private readonly ?FiscalYear $activeFiscalYear = null,
        private readonly array $history = [],
        private readonly ?SetupWriteProposal $setupProposal = null,
    ) {}

    public function instructions(): string
    {
        $today = now();
        $todayJalali = gregorian_to_jalali($today->year, $today->month, $today->day);
        $jalaliDate = sprintf('%04d/%02d/%02d', $todayJalali[0], $todayJalali[1], $todayJalali[2]);

        $companyName = $this->activeFiscalYear?->company?->name ?? __('Unknown');
        $fiscalYearLabel = $this->activeFiscalYear
            ? "{$this->activeFiscalYear->year} (ID: {$this->activeFiscalYear->id})"
            : __('None');
        $currency = (string) ($this->activeFiscalYear?->company?->currency ?: 'Rial');

        $baseRules = (string) config('mcp-server.instructions', '');
        $contextJson = $this->currentContextJson();
        $employeeRules = $this->employeeTools() === [] ? '' : $this->employeeInstructions();
        $defaultLanguage = app()->isLocale('fa') ? 'Persian (فارسی)' : 'English';

        return trim($baseRules)."\n\n".<<<TEXT
Web Session Context:
- Authenticated user: {$this->user->name} (ID: {$this->user->id})
- Active company: {$companyName}
- Active fiscal year: {$fiscalYearLabel}
- Active company currency: {$currency}
- Today (Jalali): {$jalaliDate} | Today (Gregorian): {$today->toDateString()}
- Default response language: {$defaultLanguage} (or match the user's message language).
- Current context (already loaded, equivalent to the get_current_context tool; do not call that tool just to read this. The active fiscal year is fixed by the user's web session and cannot be switched from the chat):
{$contextJson}
- Invoices and documents you create stay as unapproved drafts. You cannot approve them; tell the user to review and approve the draft manually.
- Only the tools authorized for this user's permissions are attached. Never claim an action succeeded unless the tool returned success.
TEXT.$employeeRules.$this->setupInstructions().app(AiMemoryService::class)->promptContext($this->user, $this->activeFiscalYear);
    }

    private function setupInstructions(): string
    {
        if (! $this->activeFiscalYear || $this->activeFiscalYear->isClosed() || ! $this->user->fiscalYears()->whereKey($this->activeFiscalYear->id)->exists()) {
            return '';
        }

        $wizard = app(OnboardingWizardService::class);
        if (! $wizard->canAccessWizard($this->user)) {
            return '';
        }

        $steps = ContextResolver::withAuthContext(
            AuthContext::forWebUser($this->user),
            fn () => ContextResolver::withContext(
                ['fiscal_year_id' => $this->activeFiscalYear->id],
                fn () => $wizard->stepDefinitions($this->user),
            ),
        );
        $guidance = "\n\nFor company setup or opening balances, call get_company_setup first. When a tool proposes a review, only the user's review buttons can save the action.";

        if (collect($steps)->contains(fn (array $step) => ! $step['completed'] && ! $step['skipped'])) {
            $guidance .= "\n".CompanySetupTool::instructions()."\n".json_encode($steps, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $guidance;
    }

    private function employeeInstructions(): string
    {
        return <<<'TEXT'


Employee self-service rules:
- You also act as a personal assistant for this user's own employee record (attendance, leave balance, payslip list, personnel requests). Only the user's own data is reachable; never try to access another employee.
- Payslip amounts and details are not available: list_my_payrolls returns only period and status. If asked for salary figures, say they are not shown in chat and point to the payslip page in the employee portal.
- Requests are created as pending and a manager decides. Before create_my_personnel_request or cancel_my_personnel_request, summarize type, date and times and wait for the user's explicit yes. Times are 24-hour HH:MM inside the work shift. Dates may be Jalali.
TEXT;
    }

    private function currentContextJson(): string
    {
        if (! $this->activeFiscalYear) {
            return '{}';
        }

        try {
            $context = ContextResolver::withAuthContext(
                AuthContext::forWebUser($this->user),
                fn () => ContextResolver::withContext(
                    ['fiscal_year_id' => $this->activeFiscalYear->id],
                    fn (FiscalYear $fiscalYear) => ContextResolver::getCurrentContext($fiscalYear),
                ),
            );

            return json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\Throwable $exception) {
            report($exception);

            return '{}';
        }
    }

    /**
     * @return Message[]
     */
    public function messages(): iterable
    {
        return array_map(
            fn (array $item) => new Message($item['role'], $item['content']),
            $this->history,
        );
    }

    /**
     * @return list<Tool>
     */
    public function tools(): iterable
    {
        $activeFiscalYearId = $this->activeFiscalYear?->id;

        $accountingTools = ContextResolver::withAuthContext(
            AuthContext::forWebUser($this->user),
            function () use ($activeFiscalYearId): array {
                $adapters = [];

                if ($activeFiscalYearId && ! $this->activeFiscalYear->isClosed()
                    && $this->user->fiscalYears()->whereKey($activeFiscalYearId)->exists()) {
                    $wizard = app(OnboardingWizardService::class);
                    foreach (array_keys(CompanySetupTool::ACTIONS) as $action) {
                        $tool = new CompanySetupTool($action, $wizard);
                        if ($tool->shouldRegister()) {
                            $adapters[] = new McpAccountingToolAdapter($tool, $this->user, $activeFiscalYearId);
                        }
                    }
                }

                foreach (AccountingServer::toolClasses() as $toolClass) {
                    // The current context is already embedded in the instructions. Approving an
                    // invoice posts documents and moves inventory; users approve manually in the UI.
                    if (in_array($toolClass, [GetCurrentContextTool::class, ApproveInvoiceTool::class], true)) {
                        continue;
                    }

                    $tool = app($toolClass);
                    if ($tool->eligibleForRegistration()) {
                        $adapters[] = $tool instanceof AccountingTool
                            ? new McpAccountingToolAdapter($tool, $this->user, $activeFiscalYearId)
                            : new McpServerTool($tool);
                    }
                }

                return $adapters;
            },
        );

        if ($this->setupProposal) {
            foreach ($accountingTools as $tool) {
                if ($tool instanceof McpAccountingToolAdapter) {
                    $tool->reviewWritesWith($this->setupProposal);
                }
            }
        }

        return [
            ...$accountingTools,
            ...$this->employeeTools(),
            ...$this->memoryTools(),
            ...app(ExternalMcpService::class)->authorizedTools($this->user, $this->activeFiscalYear),
        ];
    }

    private function memoryTools(): array
    {
        if (! app(AiMemoryService::class)->isEnabled() || ! $this->activeFiscalYear || $this->activeFiscalYear->isClosed() || ! $this->user->can('ai.use')
            || ! $this->user->fiscalYears()->whereKey($this->activeFiscalYear->id)->exists()) {
            return [];
        }

        return [
            new AddMemoryTool($this->user, $this->activeFiscalYear),
            new UpdateMemoryTool($this->user, $this->activeFiscalYear),
            new DeleteMemoryTool($this->user, $this->activeFiscalYear),
        ];
    }

    /**
     * Self-service tools limited to the logged-in employee's own data.
     *
     * @return list<EmployeeTool>
     */
    private function employeeTools(): array
    {
        return array_values(array_filter(
            array_map(fn (string $class) => new $class($this->user), [
                GetMyProfileTool::class,
                ListMyAttendanceLogsTool::class,
                ListMyMonthlyAttendancesTool::class,
                ListMyPayrollsTool::class,
                ListMyPersonnelRequestsTool::class,
                CreatePersonnelRequestTool::class,
                CancelPersonnelRequestTool::class,
            ]),
            fn (EmployeeTool $tool) => $tool->isAvailable(),
        ));
    }

    /**
     * @return list<string>
     */
    public function authorizedToolNames(): array
    {
        return array_map(
            fn (Tool $tool) => $tool->name(),
            $this->tools(),
        );
    }
}

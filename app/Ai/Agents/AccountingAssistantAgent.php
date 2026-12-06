<?php

namespace App\Ai\Agents;

use App\Ai\Tools\McpAccountingToolAdapter;
use App\Mcp\Auth\AuthContext;
use App\Mcp\Server\AccountingServer;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\AccountingTool;
use App\Models\FiscalYear;
use App\Models\User;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Promptable;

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
        $defaultLanguage = app()->isLocale('fa') ? 'Persian (فارسی)' : 'English';

        return trim($baseRules)."\n\n".<<<TEXT
Web Session Context:
- Authenticated user: {$this->user->name} (ID: {$this->user->id})
- Active company: {$companyName}
- Active fiscal year: {$fiscalYearLabel}
- Active company currency: {$currency}
- Today (Jalali): {$jalaliDate} | Today (Gregorian): {$today->toDateString()}
- Default response language: {$defaultLanguage} (or match the user's message language).
- Current context (already loaded, equivalent to the get_current_context tool; do not call that tool just to read this, only to refresh or switch fiscal years):
{$contextJson}
- Only the tools authorized for this user's permissions are attached. Never claim an action succeeded unless the tool returned success.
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
     * @return list<McpAccountingToolAdapter>
     */
    public function tools(): iterable
    {
        $activeFiscalYearId = $this->activeFiscalYear?->id;

        return ContextResolver::withAuthContext(
            AuthContext::forWebUser($this->user),
            function () use ($activeFiscalYearId): array {
                $adapters = [];

                foreach (AccountingServer::toolClasses() as $toolClass) {
                    /** @var AccountingTool $tool */
                    $tool = app($toolClass);
                    if ($tool->shouldRegister()) {
                        $adapters[] = new McpAccountingToolAdapter($tool, $this->user, $activeFiscalYearId);
                    }
                }

                return $adapters;
            },
        );
    }

    /**
     * @return list<string>
     */
    public function authorizedToolNames(): array
    {
        return array_map(
            fn (McpAccountingToolAdapter $tool) => $tool->name(),
            $this->tools(),
        );
    }
}

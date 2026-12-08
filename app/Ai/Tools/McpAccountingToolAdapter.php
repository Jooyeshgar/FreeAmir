<?php

namespace App\Ai\Tools;

use App\Mcp\Tools\AccountingTool;
use App\Models\User;
use App\Services\AiAccountingActionService;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Concerns\NormalizesMcpResult;
use Laravel\Ai\Tools\Request;

class McpAccountingToolAdapter implements Tool
{
    use NormalizesMcpResult;

    /** @param (Closure(AccountingTool, array): bool)|null $proposeWrite */
    public function __construct(
        private readonly AccountingTool $mcpTool,
        private readonly User $user,
        private readonly ?int $activeFiscalYearId = null,
        private readonly ?Closure $proposeWrite = null,
    ) {}

    public function name(): string
    {
        return $this->mcpTool->name();
    }

    public function description(): string
    {
        return $this->mcpTool->description();
    }

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->mcpTool->schema($schema);
        unset($fields['year'], $fields['fiscal_year_id'], $fields['confirm']);

        return $fields;
    }

    public function handle(Request $request): string
    {
        if ($this->activeFiscalYearId === null) {
            return $this->errorMessage('An active fiscal year is required.');
        }

        $arguments = $request->all();
        unset($arguments['year'], $arguments['confirm']);
        $arguments['fiscal_year_id'] = $this->activeFiscalYearId;

        if (! $this->mcpTool->isReadOnly()) {
            if ($this->proposeWrite === null) {
                return $this->errorMessage('Accounting writes require confirmation in the web interface.');
            }

            $proposed = ($this->proposeWrite)($this->mcpTool, $arguments);

            return $proposed
                ? 'Accounting write proposal submitted for review. No accounting records were changed.'
                : $this->errorMessage('This reply already has an accounting proposal awaiting review.');
        }

        $response = app(AiAccountingActionService::class)->runTool($this->mcpTool, $this->user, $arguments);
        $text = (string) $response->content();

        return $response->isError() ? $this->errorMessage($text) : $text;
    }
}

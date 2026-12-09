<?php

namespace App\Ai\Tools;

use App\Mcp\Auth\AuthContext;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\AccountingTool;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Concerns\NormalizesMcpResult;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Request as McpRequest;

class McpAccountingToolAdapter implements Tool
{
    use NormalizesMcpResult;

    public function __construct(
        private readonly AccountingTool $mcpTool,
        private readonly User $user,
        private readonly ?int $activeFiscalYearId = null,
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
        return $this->mcpTool->schema($schema);
    }

    public function handle(Request $request): string
    {
        $arguments = $request->all();

        if ($this->activeFiscalYearId !== null) {
            unset($arguments['year']);
            $arguments['fiscal_year_id'] = $this->activeFiscalYearId;
        }

        $response = app(ActivityLogService::class)->withChannel(
            'ai',
            fn () => ContextResolver::withAuthContext(
                AuthContext::forWebUser($this->user),
                fn () => $this->mcpTool->handle(new McpRequest($arguments)),
            ),
        );

        $text = (string) $response->content();

        return $response->isError()
            ? $this->errorMessage($text)
            : $text;
    }
}

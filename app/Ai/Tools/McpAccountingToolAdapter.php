<?php

namespace App\Ai\Tools;

use App\Ai\Support\SetupWriteProposal;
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
use Laravel\Mcp\Response;

class McpAccountingToolAdapter implements Tool
{
    use NormalizesMcpResult;

    private ?SetupWriteProposal $setupProposal = null;

    public function __construct(
        private readonly AccountingTool $mcpTool,
        private readonly User $user,
        private readonly ?int $activeFiscalYearId = null,
    ) {}

    public function reviewWritesWith(SetupWriteProposal $proposal): void
    {
        $this->setupProposal = $proposal;
    }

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
        if (in_array($this->name(), ['create_document', 'update_document'], true)
            && is_string($title = $request->all()['title'] ?? null)
            && in_array(mb_strtolower(trim($title)), array_map(mb_strtolower(...), [__('Opening Document'), __('Opening Document', [], 'en'), __('Opening Document', [], 'fa')]), true)) {
            return $this->errorMessage(__('Use the company setup wizard or opening document tool for opening balances.'));
        }

        if (SetupWriteProposal::requiresReview($this->name())) {
            return $this->setupProposal?->propose($this->name(), $request->all())
                ?? $this->errorMessage(__('Review is required before this action can be saved.'));
        }

        $response = $this->execute($request->all());
        $text = (string) $response->content();

        return $response->isError() ? $this->errorMessage($text) : $text;
    }

    public function execute(array $arguments): Response
    {
        if ($this->activeFiscalYearId !== null) {
            unset($arguments['year']);
            $arguments['fiscal_year_id'] = $this->activeFiscalYearId;
        }

        return app(ActivityLogService::class)->withChannel(
            'ai',
            fn () => ContextResolver::withAuthContext(
                AuthContext::forWebUser($this->user),
                fn () => $this->mcpTool->handle(new McpRequest($arguments)),
            ),
        );
    }
}

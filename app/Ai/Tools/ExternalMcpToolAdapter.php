<?php

namespace App\Ai\Tools;

use App\Models\ExternalMcpTool;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\ExternalMcpService;
use Laravel\Ai\Tools\McpTool;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Client\Primitives\Tool;
use Throwable;

class ExternalMcpToolAdapter extends McpTool
{
    public function __construct(private readonly ExternalMcpTool $cachedTool, private readonly User $user, private readonly FiscalYear $year)
    {
        parent::__construct(Tool::from(null, [
            'name' => $cachedTool->name,
            'description' => $cachedTool->server->name.' / '.$cachedTool->name.': '.($cachedTool->description ?? ''),
            'inputSchema' => $cachedTool->input_schema,
        ]));
    }

    public function name(): string
    {
        return 'external_mcp_'.$this->cachedTool->id.'_'.substr(preg_replace('/[^A-Za-z0-9_-]/', '_', $this->cachedTool->name), 0, 29);
    }

    public function handle(Request $request): string
    {
        try {
            $service = app(ExternalMcpService::class);
            $year = $this->year->fresh();
            if (! $year || $year->isClosed() || ! $this->user->fiscalYears()->whereKey($year->id)->exists()) {
                return $this->errorMessage(__('Access denied.'));
            }

            $tool = $service->query($this->user, $year)->with('server')->find($this->cachedTool->id);
            if (! $tool) {
                return $this->errorMessage(__('Access denied.'));
            }

            $client = $service->client($tool->server, $this->user, $year);

            try {
                $result = $client->invokeCachedTool($tool->name, $tool->input_schema, $request->all());

                $result->content = $service->redact($tool->server, $result->content, $client->scopedToken());
                $result->structuredContent = $service->redact($tool->server, $result->structuredContent, $client->scopedToken());

                return $service->redact($tool->server, $this->convertResult($result), $client->scopedToken());
            } finally {
                $client->disconnect();
            }
        } catch (Throwable) {
            return $this->errorMessage(__('The external MCP tool is temporarily unavailable.'));
        }
    }
}

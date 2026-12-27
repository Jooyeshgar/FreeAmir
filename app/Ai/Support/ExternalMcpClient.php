<?php

namespace App\Ai\Support;

use Illuminate\Support\Collection;
use Laravel\Mcp\Client\Methods\Tools\CallTool;
use Laravel\Mcp\Client\Methods\Tools\ListTools;
use Laravel\Mcp\Client\Primitives\Tool;
use Laravel\Mcp\Client\Schema\ToolResult;
use Laravel\Mcp\Exceptions\ClientException;
use Laravel\Mcp\WebClient;
use SensitiveParameter;

class ExternalMcpClient extends WebClient
{
    private ?string $scopedToken = null;

    public function withScopedToken(#[SensitiveParameter] string $token): static
    {
        $this->scopedToken = $token;

        return $this->withToken($token);
    }

    public function scopedToken(): ?string
    {
        return $this->scopedToken;
    }

    public function discoverTools(): Collection
    {
        // Hydrate locally because the package's default hydrator can log remote metadata.
        return collect($this->fetchToolPayloads())->map(fn (array $payload) => Tool::from(null, $payload));
    }

    private function fetchToolPayloads(): array
    {
        $cursor = null;
        $seenCursors = [];
        $payloads = [];

        do {
            $page = $this->protocol->dispatch(new ListTools(cursor: $cursor));
            $tools = $page['tools'] ?? null;
            if (! is_array($tools)) {
                throw new ClientException('Invalid tools/list response from server.');
            }

            foreach ($tools as $tool) {
                if (! is_array($tool)) {
                    throw new ClientException('Invalid tool payload from server.');
                }

                $payloads[] = $tool;
            }

            $cursor = $page['nextCursor'] ?? null;
            if ($cursor !== null && ! is_string($cursor)) {
                throw new ClientException('Invalid tools/list cursor from server.');
            }
            if (filled($cursor)) {
                if (isset($seenCursors[$cursor])) {
                    throw new ClientException('Repeated tools/list cursor received from server.');
                }

                $seenCursors[$cursor] = true;
            }
        } while (filled($cursor));

        return $payloads;
    }

    public function invokeCachedTool(string $name, array $schema, array $arguments): ToolResult
    {
        $tool = Tool::from(null, ['name' => $name, 'inputSchema' => $schema]);

        // Use the administrator's cached schema, without automatic discovery or replay of a potentially state-changing tool call after a server error.
        return (new CallTool($name, $arguments, $tool->mirroredParameters()))->handle($this->protocol);
    }
}

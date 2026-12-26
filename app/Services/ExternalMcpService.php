<?php

namespace App\Services;

use App\Ai\Support\ExternalMcpClient;
use App\Ai\Support\ExternalMcpHttpTransport;
use App\Ai\Tools\ExternalMcpToolAdapter;
use App\Models\ExternalMcpGrant;
use App\Models\ExternalMcpServer;
use App\Models\ExternalMcpTool;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ExternalMcpService
{
    public function authorizedTools(User $user, ?FiscalYear $year): array
    {
        if (! $year || $year->isClosed() || ! $user->fiscalYears()->whereKey($year->id)->exists()) {
            return [];
        }

        return $this->query($user, $year)->with('server:id,name')->get()->map(fn (ExternalMcpTool $tool) => new ExternalMcpToolAdapter($tool, $user, $year))->all();
    }

    public function query(User $user, FiscalYear $year): Builder
    {
        return ExternalMcpTool::query()->where('enabled', true)->whereHas('server', fn (Builder $server) => $server
            ->where('enabled', true)->whereHas('grants', fn (Builder $grant) => $grant
            ->where('user_id', $user->id)->where('fiscal_year_id', $year->id)));
    }

    public function sync(ExternalMcpServer $server): void
    {
        $client = $this->client($server);
        try {
            $tools = $client->discoverTools();
        } finally {
            $client->disconnect();
        }

        DB::transaction(function () use ($server, $tools) {
            $locked = ExternalMcpServer::query()->lockForUpdate()->findOrFail($server->id);
            if ($locked->url !== $server->url || $locked->getRawOriginal('secret_credentials') !== $server->getRawOriginal('secret_credentials')) {
                throw new RuntimeException('MCP configuration changed during sync.');
            }

            $names = [];
            foreach ($tools as $tool) {
                $name = $tool->name;
                $description = $tool->description ?? $tool->title ?? $name;
                $schema = $tool->inputSchema;
                if ($this->redact($server, [$name, $description, $schema]) !== [$name, $description, $schema]) {
                    throw new RuntimeException('MCP returned credentials in tool metadata.');
                }
                $hash = hash('sha256', $name);
                $names[] = $hash;
                $cached = $locked->tools()->firstOrNew(['name_hash' => $hash]);
                $cached->fill(['name' => $name, 'description' => $description, 'input_schema' => $schema]);
                if (! $cached->exists) {
                    $cached->enabled = (bool) config('external-mcp.auto_enable_tools', true);
                }
                $cached->save();
            }
            $locked->tools()->whereNotIn('name_hash', $names)->delete();
            $locked->update(['synced_at' => now()]);
        });
    }

    public function client(ExternalMcpServer $server): ExternalMcpClient
    {
        $url = parse_url($server->url);
        if (! is_array($url) || ! in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new RuntimeException('Invalid MCP endpoint.');
        }

        $client = new ExternalMcpClient(new ExternalMcpHttpTransport($server->url));
        $client->withTimeout((float) config('external-mcp.timeout', 5));
        $credentials = $server->secret_credentials ?? [];
        if (filled($credentials['token'] ?? null)) {
            $client->withToken($credentials['token']);
        }

        return $client->withHeaders($credentials['headers'] ?? []);
    }

    public function redact(ExternalMcpServer $server, mixed $value): mixed
    {
        $credentials = $server->secret_credentials ?? [];
        $secrets = array_values(array_filter([$credentials['token'] ?? null, ...array_values($credentials['headers'] ?? [])], fn ($secret) => is_string($secret) && $secret !== ''));
        usort($secrets, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $this->redactValue($value, $secrets);
    }

    private function redactValue(mixed $value, array $secrets): mixed
    {
        if (is_string($value)) {
            return str_replace($secrets, '[redacted]', $value);
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$this->redactValue($key, $secrets)] = $this->redactValue($item, $secrets);
            }

            return $result;
        }

        return $value;
    }

    public function copyGrants(FiscalYear $source, FiscalYear $target): void
    {
        if ($source->company_id !== $target->company_id) {
            throw new RuntimeException('MCP grants can only be copied within a company.');
        }
        foreach (ExternalMcpGrant::query()->where('fiscal_year_id', $source->id)->get() as $grant) {
            ExternalMcpGrant::firstOrCreate([
                'server_id' => $grant->server_id,
                'user_id' => $grant->user_id,
                'fiscal_year_id' => $target->id,
            ]);
        }
    }
}

<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\ExternalMcpGrant;
use App\Models\ExternalMcpServer;
use App\Models\ExternalMcpTool;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\ExternalMcpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class ExternalMcpController extends Controller
{
    public function index(): View
    {
        $servers = ExternalMcpServer::query()->withCount(['tools', 'grants', 'tools as enabled_tools_count' => fn ($query) => $query->where('enabled', true)])
            ->orderBy('name')->get();

        return view('super-admin.external-mcp', compact('servers'));
    }

    public function show(ExternalMcpServer $server): View
    {
        $server->load(['tools', 'grants.user', 'grants.fiscalYear.company']);

        return view('super-admin.external-mcp-show', [
            'server' => $server,
            'users' => User::orderBy('name')->get(['id', 'name', 'email']),
            'years' => FiscalYear::with('company')->orderByDesc('year')->get(),
        ]);
    }

    public function create(): View
    {
        return view('super-admin.external-mcp-form', ['server' => null]);
    }

    public function edit(Request $request, ExternalMcpServer $server): View
    {
        return view('super-admin.external-mcp-form', [
            'server' => $server,
            'returnToShow' => $request->query('return_to') === 'show',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->save($request, new ExternalMcpServer);

        return redirect()->route('management.external-mcp.index')->with('success', __('External MCP server saved.'));
    }

    public function update(Request $request, ExternalMcpServer $server): RedirectResponse
    {
        $this->save($request, $server);

        $redirect = $request->input('return_to') === 'show' ? redirect()->route('management.external-mcp.show', $server) : redirect()->route('management.external-mcp.index');

        return $redirect->with('success', __('External MCP server saved.'));
    }

    private function save(Request $request, ExternalMcpServer $server): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'url' => ['required', 'url:http,https', 'max:500'],
            'enabled' => ['required', 'boolean'],
            'secret_token' => ['nullable', 'string', 'max:4000', 'regex:/^[^\r\n]+$/'],
            'secret_headers' => ['nullable', 'string', 'max:16000', 'json'],
            'scoped_auth' => ['nullable', 'boolean'],
            'secret_scope_key' => ['nullable', 'string', 'regex:/^[a-fA-F0-9]{64}$/D'],
            'clear_credentials' => ['nullable', 'boolean'],
        ]);

        $url = parse_url($data['url']);
        if (isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw ValidationException::withMessages(['url' => __('Enter an MCP endpoint without URL credentials, query or fragment.')]);
        }

        $headers = json_decode($data['secret_headers'] ?? '{}', true);
        if (! is_array($headers)) {
            throw ValidationException::withMessages(['secret_headers' => __('Invalid MCP headers.')]);
        }

        foreach ($headers as $name => $value) {
            if (! is_string($name) || ! preg_match('/^[A-Za-z0-9!#$%&\x27*+.^_`|~-]+$/D', $name)
                || ! is_string($value) || preg_match('/[\r\n]/', $value)
                || in_array(strtolower($name), ['host', 'connection', 'content-length', 'transfer-encoding', 'content-type', 'accept', 'mcp-session-id', 'mcp-protocol-version'], true)) {
                throw ValidationException::withMessages(['secret_headers' => __('Invalid MCP headers.')]);
            }
        }
        $token = $data['secret_token'] ?? null;
        if (filled($token) && $headers !== []) {
            throw ValidationException::withMessages(['secret_headers' => __('Choose either a bearer token or custom headers.')]);
        }

        DB::transaction(function () use ($server, $data, $token, $headers, $request) {
            if ($server->exists) {
                $server = ExternalMcpServer::query()->lockForUpdate()->findOrFail($server->id);
            }

            $urlChanged = $server->exists && $server->url !== $data['url'];
            $server->fill(collect($data)->only(['name', 'url', 'enabled'])->all());

            $wasScoped = $server->usesScopedAuthentication();
            $scoped = $request->has('scoped_auth') ? $request->boolean('scoped_auth') : $wasScoped;
            $scopeKey = $data['secret_scope_key'] ?? null;

            if ($scoped) {
                if (parse_url($data['url'], PHP_URL_SCHEME) !== 'https') {
                    throw ValidationException::withMessages(['url' => __('Scoped MCP authentication requires HTTPS.')]);
                }
                if (filled($token) || $headers !== []) {
                    throw ValidationException::withMessages(['secret_scope_key' => __('Scoped MCP authentication cannot be combined with shared credentials.')]);
                }
                if (! filled($scopeKey) && ! $urlChanged && ! $request->boolean('clear_credentials') && $wasScoped) {
                    $scopeKey = $server->secret_credentials['scoped_signing_key'] ?? null;
                }
                if (! is_string($scopeKey) || ! preg_match('/^[a-fA-F0-9]{64}$/D', $scopeKey)) {
                    throw ValidationException::withMessages(['secret_scope_key' => __('Enter a 64-digit hexadecimal MCP signing key.')]);
                }
                $scopeKey = strtolower($scopeKey);
                $fingerprint = ExternalMcpServer::signingKeyFingerprint($scopeKey);
                $duplicate = ExternalMcpServer::query()
                    ->where('secret_scope_key_fingerprint', $fingerprint)
                    ->when($server->exists, fn ($query) => $query->whereKeyNot($server->id))
                    ->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['secret_scope_key' => __('This MCP signing key is already used by another server.')]);
                }
                $server->secret_credentials = ['scoped_signing_key' => $scopeKey];
                $server->secret_scope_key_fingerprint = $fingerprint;
            } elseif (filled($scopeKey)) {
                throw ValidationException::withMessages(['secret_scope_key' => __('Enable scoped MCP authentication to use a signing key.')]);
            } elseif (filled($token) || $headers !== []) {
                $server->secret_credentials = ['token' => $token, 'headers' => $headers];
                $server->secret_scope_key_fingerprint = null;
            } elseif ($request->boolean('clear_credentials') || $urlChanged || $wasScoped) {
                $server->secret_credentials = null;
                $server->secret_scope_key_fingerprint = null;
            }

            if ($urlChanged) {
                $server->synced_at = null;
                $server->tools()->delete();
                $server->grants()->delete();
            }

            $server->save();
        });
    }

    public function destroy(ExternalMcpServer $server): RedirectResponse
    {
        $server->delete();

        return redirect()->route('management.external-mcp.index')->with('success', __('External MCP server deleted.'));
    }

    public function sync(ExternalMcpServer $server, ExternalMcpService $service): RedirectResponse
    {
        try {
            $service->sync($server);
        } catch (Throwable) {
            return back()->withErrors(['sync' => __('Unable to synchronize the external MCP server.')]);
        }

        return back()->with('success', __('External MCP tools synchronized.'));
    }

    public function updateTool(Request $request, ExternalMcpServer $server, ExternalMcpTool $tool): RedirectResponse
    {
        abort_unless($tool->server_id === $server->id, 404);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $tool->update($data);

        return back();
    }

    public function grant(Request $request, ExternalMcpServer $server): RedirectResponse
    {
        $data = $request->validate(['user_id' => ['required', 'exists:users,id'], 'fiscal_year_id' => ['required', 'exists:fiscal_years,id']]);
        ExternalMcpGrant::firstOrCreate(['server_id' => $server->id, ...$data]);

        return back();
    }

    public function revoke(ExternalMcpServer $server, ExternalMcpGrant $grant): RedirectResponse
    {
        abort_unless($grant->server_id === $server->id, 404);
        $grant->delete();

        return back();
    }
}

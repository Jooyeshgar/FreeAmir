<?php

namespace App\Services;

use App\Mcp\Auth\AuthContext;
use App\Mcp\Support\ContextResolver;
use App\Mcp\Tools\AccountingTool;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

class AiAccountingActionService
{
    public function propose(string $scope, AccountingTool $tool, array $arguments, ?array $warning = null): array
    {
        $id = (string) Str::uuid();
        $proposal = [
            'id' => $id,
            'name' => $tool->name(),
            'label' => match ($tool->name()) {
                'approve_invoice' => __('Approve invoice'),
                'change_cheque_status' => __('Change cheque status'),
                'create_cheque' => __('Create cheque'),
                'create_customer' => __('Create customer'),
                'create_document' => __('Create accounting document'),
                'create_invoice' => __('Create invoice'),
                'create_invoice_payment' => __('Record invoice payment'),
                'create_product' => __('Create product'),
                'create_subject' => __('Create account'),
                'update_document' => __('Update accounting document'),
                'update_invoice' => __('Update invoice'),
                'update_product' => __('Update product'),
                default => $tool->name(),
            },
            'arguments' => $arguments,
            'warning' => $warning,
        ];

        $stored = Cache::put($this->key($scope, $id), $proposal + ['tool' => $tool::class], now()->addMinutes(10));
        throw_unless($stored, \RuntimeException::class, 'Could not store the accounting proposal.');

        return $proposal;
    }

    public function consume(string $scope, string $id): ?array
    {
        $key = $this->key($scope, $id);

        // Only one browser decision may consume this proposal, even on a retry.
        return Cache::lock($key.':decision', 10)->get(function () use ($key): ?array {
            $proposal = Cache::get($key);

            return $proposal !== null && Cache::forget($key) ? $proposal : null;
        }) ?: null;
    }

    public function runTool(AccountingTool $tool, User $user, array $arguments): Response
    {
        return app(ActivityLogService::class)->withChannel(
            'ai',
            fn () => ContextResolver::withAuthContext(
                AuthContext::forWebUser($user),
                fn () => $tool->handle(new Request($arguments)),
            ),
        );
    }

    private function key(string $scope, string $id): string
    {
        return 'ai-accounting-action:'.hash('sha256', $scope).':'.$id;
    }
}

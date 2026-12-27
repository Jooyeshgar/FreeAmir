<?php

namespace App\Ai\Tools\Memory;

use App\Models\FiscalYear;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\AiMemoryService;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Concerns\NormalizesMcpResult;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Base for assistant memory tools strictly scoped to the logged-in user and active open fiscal year.
 * Tools never accept user_id or fiscal_year_id from model arguments.
 */
abstract class AiMemoryTool implements Tool
{
    use NormalizesMcpResult;

    public function __construct(
        protected readonly User $user,
        protected readonly FiscalYear $fiscalYear,
    ) {}

    abstract public function name(): string;

    abstract protected function run(Request $request, FiscalYear $year): array;

    public function handle(Request $request): Stringable|string
    {
        if (! app(AiMemoryService::class)->isEnabled()) {
            return $this->errorMessage(__('AI memory is disabled.'));
        }

        $year = $this->fiscalYear->fresh();

        if (! $year || $year->isClosed() || ! $this->user->can('ai.use')
            || ! $this->user->fiscalYears()->whereKey($year->id)->exists()) {
            return $this->errorMessage(__('Access denied.'));
        }

        try {
            $result = app(ActivityLogService::class)->withChannel('ai', fn () => $this->run($request, $year));

            return $this->json($result);
        } catch (ValidationException $exception) {
            return $this->errorMessage(implode(' ', collect($exception->errors())->flatten()->all()));
        }
    }
}

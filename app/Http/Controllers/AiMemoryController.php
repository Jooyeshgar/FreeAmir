<?php

namespace App\Http\Controllers;

use App\Models\AiMemory;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\AiMemoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AiMemoryController extends Controller
{
    public function __construct(private readonly AiMemoryService $memoryService) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($this->memoryService->isEnabled(), 403, __('AI memory is disabled.'));
        $user = $request->user();
        $year = $this->authorizedActiveFiscalYear($user);
        abort_unless($year !== null, 403, __('Access to the selected fiscal year is not permitted.'));

        if ($mismatch = $this->expectedFiscalYearMismatch($request, $year)) {
            return $mismatch;
        }

        return response()->json($this->payload($user, $year));
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($this->memoryService->isEnabled(), 403, __('AI memory is disabled.'));
        $user = $request->user();
        $year = $this->authorizedActiveFiscalYear($user);
        abort_unless($year !== null, 403, __('Access to the selected fiscal year is not permitted.'));

        if ($mismatch = $this->expectedFiscalYearMismatch($request, $year)) {
            return $mismatch;
        }

        abort_unless(! $year->isClosed(), 403, __('Access to the selected fiscal year is not permitted.'));

        $data = $request->validate([
            'content' => ['required', 'string', 'max:'.$this->memoryService->maxItemLength()],
        ]);

        $memory = $this->memoryService->create($user, $year, $data['content']);

        return response()->json([
            'memory' => $this->serialize($memory),
            ...$this->payload($user, $year),
        ], 201);
    }

    public function update(Request $request, AiMemory $memory): JsonResponse
    {
        abort_unless($this->memoryService->isEnabled(), 403, __('AI memory is disabled.'));
        $user = $request->user();
        $year = $this->authorizedActiveFiscalYear($user);
        abort_unless($year !== null, 403, __('Access to the selected fiscal year is not permitted.'));

        if ($mismatch = $this->expectedFiscalYearMismatch($request, $year)) {
            return $mismatch;
        }

        abort_unless(! $year->isClosed(), 403, __('Access to the selected fiscal year is not permitted.'));
        $this->authorizeMemory($memory, $user, $year);

        $data = $request->validate([
            'content' => ['required', 'string', 'max:'.$this->memoryService->maxItemLength()],
        ]);

        $updated = $this->memoryService->update($memory, $data['content']);

        return response()->json([
            'memory' => $this->serialize($updated),
            ...$this->payload($user, $year),
        ]);
    }

    public function destroy(Request $request, AiMemory $memory): JsonResponse
    {
        abort_unless($this->memoryService->isEnabled(), 403, __('AI memory is disabled.'));
        $user = $request->user();
        $year = $this->authorizedActiveFiscalYear($user);
        abort_unless($year !== null, 403, __('Access to the selected fiscal year is not permitted.'));

        if ($mismatch = $this->expectedFiscalYearMismatch($request, $year)) {
            return $mismatch;
        }

        abort_unless(! $year->isClosed(), 403, __('Access to the selected fiscal year is not permitted.'));
        $this->authorizeMemory($memory, $user, $year);

        $this->memoryService->delete($memory);

        return response()->json([
            'ok' => true,
            ...$this->payload($user, $year),
        ]);
    }

    private function expectedFiscalYearMismatch(Request $request, FiscalYear $year): ?JsonResponse
    {
        $expected = $request->input('expected_fiscal_year_id');

        if ($expected === null || $expected === '') {
            return $this->reloadRequiredResponse();
        }

        if (is_bool($expected)) {
            $expected = 'invalid';
        }

        Validator::make(
            ['expected_fiscal_year_id' => $expected],
            ['expected_fiscal_year_id' => ['integer']],
        )->validate();

        if ((int) $expected !== $year->id) {
            return $this->reloadRequiredResponse();
        }

        return null;
    }

    private function reloadRequiredResponse(): JsonResponse
    {
        return response()->json([
            'message' => __('The active fiscal year has changed. Please reload the page and try again.'),
            'reload_required' => true,
        ], 409);
    }

    private function authorizedActiveFiscalYear(User $user): ?FiscalYear
    {
        $fiscalYearId = config('active-fiscal-year-id');

        return $fiscalYearId ? $user->fiscalYears()->find($fiscalYearId) : null;
    }

    private function authorizeMemory(AiMemory $memory, User $user, FiscalYear $year): void
    {
        abort_unless($memory->user_id === $user->id && $memory->fiscal_year_id === $year->id, 404);
    }

    /**
     * @return array{memories: list<array{id: int, content: string, updated_at: string}>, limits: array{count: int, max_items: int, max_item_length: int}}
     */
    private function payload(User $user, FiscalYear $year): array
    {
        return [
            'memories' => $this->memoryService->listFor($user, $year)
                ->map(fn (AiMemory $memory): array => $this->serialize($memory))
                ->values()
                ->all(),
            'limits' => $this->memoryService->limitsFor($user, $year),
        ];
    }

    /**
     * @return array{id: int, content: string, updated_at: string}
     */
    private function serialize(AiMemory $memory): array
    {
        return [
            'id' => $memory->id,
            'content' => $memory->content,
            'updated_at' => formatDateTime($memory->updated_at),
        ];
    }
}

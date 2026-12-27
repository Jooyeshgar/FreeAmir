<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\AiMemory;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\AiMemoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class AiMemoryController extends Controller
{
    public function __construct(private readonly AiMemoryService $memoryService) {}

    public function index(Request $request): View
    {
        $request->session()->put('interface_mode', 'management');

        $filters = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'fiscal_year_id' => ['nullable', 'integer', 'exists:fiscal_years,id'],
        ]);

        $selectedUserId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;
        $selectedYearId = isset($filters['fiscal_year_id']) ? (int) $filters['fiscal_year_id'] : null;

        $memories = AiMemory::query()
            ->with(['user:id,name,email', 'fiscalYear.company:id,name'])
            ->when($selectedUserId, fn ($query) => $query->where('user_id', $selectedUserId))
            ->when($selectedYearId, fn ($query) => $query->where('fiscal_year_id', $selectedYearId))
            ->latest('updated_at')
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return view('super-admin.ai-memory', [
            'memories' => $memories,
            ...$this->formOptions(),
            'selectedUserId' => $selectedUserId,
            'selectedYearId' => $selectedYearId,
            'totalCount' => AiMemory::query()->count(),
            'usersCount' => AiMemory::query()->distinct('user_id')->count('user_id'),
            'yearsCount' => AiMemory::query()->distinct('fiscal_year_id')->count('fiscal_year_id'),
            'memoryEnabled' => $this->memoryService->isEnabled(),
            'maxItems' => $this->memoryService->maxItems(),
            'maxItemLength' => $this->memoryService->maxItemLength(),
        ]);
    }

    public function create(Request $request): View
    {
        $request->session()->put('interface_mode', 'management');

        return view('super-admin.ai-memory-form', [
            'memory' => null,
            ...$this->formOptions(),
            'memoryEnabled' => $this->memoryService->isEnabled(),
            'maxItems' => $this->memoryService->maxItems(),
            'maxItemLength' => $this->memoryService->maxItemLength(),
        ]);
    }

    public function edit(Request $request, AiMemory $memory): View
    {
        $request->session()->put('interface_mode', 'management');
        $memory->load(['user:id,name,email', 'fiscalYear.company:id,name']);

        return view('super-admin.ai-memory-form', [
            'memory' => $memory,
            'memoryEnabled' => $this->memoryService->isEnabled(),
            'maxItems' => $this->memoryService->maxItems(),
            'maxItemLength' => $this->memoryService->maxItemLength(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'fiscal_year_id' => ['required', 'integer', 'exists:fiscal_years,id'],
            'content' => ['required', 'string', 'max:'.$this->memoryService->maxItemLength()],
        ]);

        $this->memoryService->create((int) $data['user_id'], (int) $data['fiscal_year_id'], $data['content']);

        return redirect()->route('management.ai-memory.index')->with('success', __('AI memory item saved.'));
    }

    public function update(Request $request, AiMemory $memory): RedirectResponse
    {
        $data = $request->validate([
            'content' => ['required', 'string', 'max:'.$this->memoryService->maxItemLength()],
        ]);

        $this->memoryService->update($memory, $data['content']);

        return redirect()->route('management.ai-memory.index')->with('success', __('AI memory item updated.'));
    }

    public function destroy(AiMemory $memory): RedirectResponse
    {
        $this->memoryService->delete($memory);

        return redirect()->route('management.ai-memory.index')->with('success', __('AI memory item deleted.'));
    }

    /**
     * @return array{userOptions: Collection<int, array<string, mixed>>, yearOptions: Collection<int, array<string, mixed>>}
     */
    private function formOptions(): array
    {
        $users = User::query()->orderBy('name')->get(['id', 'name', 'email']);
        $years = FiscalYear::query()->with('company:id,name')->orderByDesc('year')->get();

        return [
            'userOptions' => $users->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => e($user->name.' ('.$user->email.')'),
                'group' => (object) ['id' => 0, 'name' => __('Users')],
            ]),
            'yearOptions' => $years->map(fn (FiscalYear $year): array => [
                'id' => $year->id,
                'name' => e($year->company->name.' — '.localizeNumber($year->year)),
                'group' => (object) ['id' => $year->company_id, 'name' => e($year->company->name)],
            ]),
        ];
    }
}

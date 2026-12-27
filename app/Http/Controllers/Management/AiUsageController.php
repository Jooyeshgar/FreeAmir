<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\AiConversation;
use App\Models\Company;
use App\Models\User;
use App\Services\AiChatLogService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AiUsageController extends Controller
{
    public function __construct(private readonly AiChatLogService $logService) {}

    public function index(Request $request): View
    {
        $request->session()->put('interface_mode', 'management');

        $filters = $request->validate([
            'range' => ['nullable', 'in:'.implode(',', AiChatLogService::RANGES)],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $range = $filters['range'] ?? '7d';
        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : null;
        $userId = isset($filters['user_id']) ? (int) $filters['user_id'] : null;

        $companies = Company::query()->orderBy('name')->get(['id', 'name']);
        $users = User::query()->orderBy('name')->get(['id', 'name', 'email']);

        return view('super-admin.ai-usage', [
            'range' => $range,
            'ranges' => AiChatLogService::RANGES,
            'companyId' => $companyId,
            'userId' => $userId,
            'companyOptions' => $companies->map(fn (Company $company): array => [
                'id' => $company->id,
                'name' => e($company->name),
                'group' => (object) ['id' => 0, 'name' => __('Companies')],
            ]),
            'userOptions' => $users->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => e($user->name.' ('.$user->email.')'),
                'group' => (object) ['id' => 0, 'name' => __('Users')],
            ]),
            'report' => $this->logService->usageReport($range, $companyId, $userId),
            'conversations' => $this->logService->conversations($range, $companyId, $userId),
        ]);
    }

    public function show(Request $request, string $conversation): View
    {
        $request->session()->put('interface_mode', 'management');

        $storedConversation = AiConversation::with(['user:id,name,email', 'company:id,name'])
            ->whereNotNull('user_id')
            ->whereNotNull('company_id')
            ->findOrFail($conversation);

        $messages = $storedConversation->messages()
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return view('super-admin.ai-conversation', [
            'messages' => $messages,
            'conversation' => $storedConversation,
            'promptTokens' => $messages->sum('prompt_tokens'),
            'completionTokens' => $messages->sum('completion_tokens'),
        ]);
    }
}

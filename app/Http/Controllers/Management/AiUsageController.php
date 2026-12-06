<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Models\AiChatMessage;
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

        return view('super-admin.ai-usage', [
            'range' => $range,
            'ranges' => AiChatLogService::RANGES,
            'companyId' => $companyId,
            'userId' => $userId,
            'companies' => Company::query()->orderBy('name')->get(['id', 'name']),
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'email']),
            'report' => $this->logService->usageReport($range, $companyId, $userId),
            'conversations' => $this->logService->conversations($range, $companyId, $userId),
        ]);
    }

    public function show(Request $request, string $conversation): View
    {
        $request->session()->put('interface_mode', 'management');

        $messages = AiChatMessage::with(['user:id,name,email', 'company:id,name'])
            ->where('conversation_id', $conversation)
            ->orderBy('id')
            ->get();

        abort_if($messages->isEmpty(), 404);

        return view('super-admin.ai-conversation', [
            'messages' => $messages,
            'first' => $messages->first(),
            'promptTokens' => $messages->sum('prompt_tokens'),
            'completionTokens' => $messages->sum('completion_tokens'),
        ]);
    }
}

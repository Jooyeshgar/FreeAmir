<?php

namespace App\Services;

use App\Models\AiChatMessage;
use App\Models\AiTokenUsage;
use App\Models\Company;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AiChatLogService
{
    public const RANGES = ['today', '7d', '30d', 'all'];

    public const HISTORY_LIMIT = 20;

    public function sessionKey(int $fiscalYearId): string
    {
        return "ai_chat_conversation.{$fiscalYearId}";
    }

    /**
     * Messages sent to the model as context: the same stored messages the user sees.
     *
     * @return list<array{role: string, content: string}>
     */
    public function history(?string $conversationId, int $userId): array
    {
        if (! $conversationId) {
            return [];
        }

        return AiChatMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->where('content', '!=', '')
            ->where('failed', false)
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get(['role', 'content'])
            ->reverse()
            ->map(fn (AiChatMessage $message) => ['role' => $message->role, 'content' => $message->content])
            ->values()
            ->all();
    }

    /**
     * Messages rendered in the chat widget (including failed turns and tool chips).
     *
     * @return list<array{role: string, content: string, tools: list<array{name: string, status: string}>}>
     */
    public function display(?string $conversationId, int $userId): array
    {
        if (! $conversationId) {
            return [];
        }

        return AiChatMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('user_id', $userId)
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (AiChatMessage $message) => [
                'role' => $message->role,
                'content' => $message->content,
                'tools' => collect($message->tools ?? [])->map(fn ($tool) => [
                    'name' => is_array($tool) ? (string) ($tool['name'] ?? '') : (string) $tool,
                    'status' => is_array($tool) && ($tool['successful'] ?? null) === false ? 'error' : 'done',
                ])->values()->all(),
            ])
            ->all();
    }

    /**
     * @return Collection<int, object{conversation_id: string, title: string, last_at: string}>
     */
    public function recentConversations(User $user, int $companyId, int $limit = 15): Collection
    {
        $rows = AiChatMessage::query()
            ->selectRaw('conversation_id, MAX(created_at) as last_at')
            ->where('user_id', $user->id)
            ->where('company_id', $companyId)
            ->groupBy('conversation_id')
            ->orderByDesc('last_at')
            ->limit($limit)
            ->get();

        $titles = AiChatMessage::whereIn('conversation_id', $rows->pluck('conversation_id'))
            ->where('role', 'user')
            ->orderBy('id')
            ->get(['conversation_id', 'content'])
            ->unique('conversation_id')
            ->keyBy('conversation_id');

        return $rows->each(function ($row) use ($titles): void {
            $row->title = Str::limit((string) ($titles[$row->conversation_id]->content ?? ''), 70);
        });
    }

    public function userOwnsConversation(string $conversationId, User $user, int $companyId): bool
    {
        return AiChatMessage::where('conversation_id', $conversationId)
            ->where('user_id', $user->id)
            ->where('company_id', $companyId)
            ->exists();
    }

    public function newConversationId(): string
    {
        return (string) Str::uuid();
    }

    /**
     * Persist one user/assistant exchange of a conversation for management review.
     *
     * @param  list<array{name: string, arguments?: array<string, mixed>, successful?: ?bool, result?: ?string}>  $tools
     */
    public function logExchange(
        string $conversationId,
        User $user,
        int $companyId,
        ?int $fiscalYearId,
        string $message,
        string $answer,
        array $tools,
        int $promptTokens,
        int $completionTokens,
        bool $failed = false,
    ): void {
        $base = [
            'conversation_id' => $conversationId,
            'user_id' => $user->id,
            'company_id' => $companyId,
            'fiscal_year_id' => $fiscalYearId,
        ];

        DB::transaction(function () use ($base, $message, $answer, $tools, $promptTokens, $completionTokens, $failed): void {
            AiChatMessage::create($base + ['role' => 'user', 'content' => $message, 'failed' => $failed]);
            AiChatMessage::create($base + [
                'role' => 'assistant',
                'content' => $answer,
                'tools' => $tools === [] ? null : array_values($tools),
                'prompt_tokens' => max(0, $promptTokens),
                'completion_tokens' => max(0, $completionTokens),
                'failed' => $failed,
            ]);
        });
    }

    public function rangeStart(string $range): ?string
    {
        return match ($range) {
            'today' => today()->toDateString(),
            '7d' => today()->subDays(6)->toDateString(),
            '30d' => today()->subDays(29)->toDateString(),
            default => null,
        };
    }

    /**
     * @return array{totals: array<string, int>, by_user: Collection, by_day: Collection}
     */
    public function usageReport(string $range, ?int $companyId, ?int $userId): array
    {
        $query = fn (): Builder => AiTokenUsage::query()
            ->when($this->rangeStart($range), fn (Builder $q, string $from) => $q->where('usage_date', '>=', $from))
            ->when($companyId, fn (Builder $q) => $q->where('company_id', $companyId))
            ->when($userId, fn (Builder $q) => $q->where('user_id', $userId));

        $sums = 'COUNT(*) as requests, SUM(prompt_tokens) as prompt_tokens, SUM(completion_tokens) as completion_tokens, SUM(total_tokens) as total_tokens';

        $totals = $query()->selectRaw($sums)->first();

        $byUser = $query()
            ->selectRaw("user_id, company_id, {$sums}")
            ->groupBy('user_id', 'company_id')
            ->orderByDesc(DB::raw('SUM(total_tokens)'))
            ->limit(100)
            ->get();

        $users = User::whereIn('id', $byUser->pluck('user_id'))->get(['id', 'name', 'email'])->keyBy('id');
        $companies = Company::whereIn('id', $byUser->pluck('company_id'))->get(['id', 'name'])->keyBy('id');
        $byUser->each(function ($row) use ($users, $companies): void {
            $row->user_name = $users[$row->user_id]->name ?? '#'.$row->user_id;
            $row->company_name = $companies[$row->company_id]->name ?? '#'.$row->company_id;
        });

        $byDay = $query()
            ->selectRaw("usage_date, {$sums}")
            ->groupBy('usage_date')
            ->orderByDesc('usage_date')
            ->limit(31)
            ->get();

        return [
            'totals' => [
                'requests' => (int) ($totals->requests ?? 0),
                'prompt_tokens' => (int) ($totals->prompt_tokens ?? 0),
                'completion_tokens' => (int) ($totals->completion_tokens ?? 0),
                'total_tokens' => (int) ($totals->total_tokens ?? 0),
            ],
            'by_user' => $byUser,
            'by_day' => $byDay,
        ];
    }

    public function conversations(string $range, ?int $companyId, ?int $userId): LengthAwarePaginator
    {
        $paginator = AiChatMessage::query()
            ->selectRaw('conversation_id, MIN(user_id) as user_id, MIN(company_id) as company_id, COUNT(*) as messages_count, SUM(prompt_tokens + completion_tokens) as tokens, MIN(created_at) as started_at, MAX(created_at) as last_at')
            ->when($this->rangeStart($range), fn (Builder $q, string $from) => $q->whereDate('created_at', '>=', $from))
            ->when($companyId, fn (Builder $q) => $q->where('company_id', $companyId))
            ->when($userId, fn (Builder $q) => $q->where('user_id', $userId))
            ->groupBy('conversation_id')
            ->orderByDesc('last_at')
            ->paginate(20)
            ->withQueryString();

        $ids = $paginator->getCollection()->pluck('conversation_id');
        $firstMessages = AiChatMessage::whereIn('conversation_id', $ids)->where('role', 'user')->orderBy('id')->get(['conversation_id', 'content'])->unique('conversation_id')->keyBy('conversation_id');
        $users = User::whereIn('id', $paginator->getCollection()->pluck('user_id'))->get(['id', 'name'])->keyBy('id');
        $companies = Company::whereIn('id', $paginator->getCollection()->pluck('company_id'))->get(['id', 'name'])->keyBy('id');

        $paginator->getCollection()->each(function ($row) use ($firstMessages, $users, $companies): void {
            $row->title = Str::limit((string) ($firstMessages[$row->conversation_id]->content ?? ''), 90);
            $row->user_name = $users[$row->user_id]->name ?? '#'.$row->user_id;
            $row->company_name = $companies[$row->company_id]->name ?? '#'.$row->company_id;
        });

        return $paginator;
    }
}

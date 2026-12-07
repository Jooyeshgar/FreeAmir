<?php

namespace App\Services;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Models\AiChatMessage;
use App\Models\AiConversation;
use App\Models\AiTokenUsage;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Responses\Data\TextUsage;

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
    public function history(?string $conversationId, int $userId, FiscalYear $fiscalYear): array
    {
        return $this->visibleMessages($conversationId, $userId, $fiscalYear)
            ->where('content', '!=', '')
            ->where('status', MessageStatus::Completed->value)
            ->orderByDesc('created_at')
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
    public function display(?string $conversationId, int $userId, FiscalYear $fiscalYear): array
    {
        return $this->visibleMessages($conversationId, $userId, $fiscalYear)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->reverse()
            ->values()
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
    public function recentConversations(User $user, FiscalYear $fiscalYear, int $limit = 15): Collection
    {
        $messages = AiChatMessage::query()
            ->whereColumn('conversation_id', 'agent_conversations.id')
            ->where('fiscal_year_id', $fiscalYear->id);

        // Older conversations may contain messages from multiple fiscal years.
        $title = (clone $messages)->select('content')->where('role', 'user')
            ->orderBy('created_at')->orderBy('id')->limit(1);
        $lastAt = $messages->selectRaw('MAX(created_at)');

        return $this->conversationsForYear($user, $fiscalYear)
            ->selectRaw('id as conversation_id')
            ->addSelect(['title' => $title, 'last_at' => $lastAt])
            ->orderByDesc('last_at')
            ->limit($limit)
            ->get()
            ->each(fn (AiConversation $row) => $row->title = Str::limit((string) $row->title, 70));
    }

    public function userOwnsConversation(string $conversationId, User $user, FiscalYear $fiscalYear): bool
    {
        return $this->conversationsForYear($user, $fiscalYear)->whereKey($conversationId)->exists();
    }

    private function conversationsForYear(User $user, FiscalYear $fiscalYear): Builder
    {
        return AiConversation::where('user_id', $user->id)
            ->where('company_id', $fiscalYear->company_id)
            ->whereHas('messages', fn (Builder $query) => $query->where('fiscal_year_id', $fiscalYear->id));
    }

    private function visibleMessages(?string $conversationId, int $userId, FiscalYear $fiscalYear): Builder
    {
        return AiChatMessage::where('conversation_id', $conversationId)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->whereHas('conversation', fn (Builder $query) => $query
                ->where('user_id', $userId)
                ->where('company_id', $fiscalYear->company_id));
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
        DB::transaction(function () use ($conversationId, $user, $companyId, $fiscalYearId, $message, $answer, $tools, $promptTokens, $completionTokens, $failed): void {
            $conversation = AiConversation::firstOrCreate([
                'id' => $conversationId,
                'user_id' => $user->id,
                'company_id' => $companyId,
            ], [
                'participant_type' => $user->getMorphClass(),
                'participant_id' => $user->id,
                'title' => mb_substr($message, 0, 100),
            ]);

            $base = [
                'participant_type' => $conversation->participant_type,
                'participant_id' => $conversation->participant_id,
                'fiscal_year_id' => $fiscalYearId,
                'agent' => AccountingAssistantAgent::class,
                'attachments' => [],
                'status' => $failed ? MessageStatus::Failed : MessageStatus::Completed,
            ];

            $conversation->messages()->create($base + [
                'id' => (string) Str::uuid7(),
                'role' => 'user',
                'content' => $message,
                'steps' => [],
                'usage' => [],
                'meta' => [],
            ]);
            $conversation->messages()->create($base + [
                'id' => (string) Str::uuid7(),
                'role' => 'assistant',
                'content' => $answer,
                'steps' => [['content' => $answer, 'tool_calls' => []]],
                'usage' => (new TextUsage(max(0, $promptTokens), max(0, $completionTokens)))->toArray(),
                'meta' => ['freeamir_tools' => array_values($tools)],
            ]);
            $conversation->touch();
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
        $messages = AiChatMessage::query();
        $grammar = $messages->getQuery()->getGrammar();
        $inputTokens = $grammar->wrap('usage->input_tokens');
        $outputTokens = $grammar->wrap('usage->output_tokens');
        $summary = $messages
            ->selectRaw("conversation_id, COUNT(*) as messages_count, SUM(COALESCE({$inputTokens}, 0) + COALESCE({$outputTokens}, 0)) as tokens, MIN(created_at) as started_at, MAX(created_at) as last_at")
            ->when($this->rangeStart($range), fn (Builder $q, string $from) => $q->where('created_at', '>=', $from))
            ->groupBy('conversation_id')
            ->toBase();

        $paginator = AiConversation::query()
            ->select(['agent_conversations.*', 'summary.*'])
            ->joinSub($summary, 'summary', 'summary.conversation_id', '=', 'agent_conversations.id')
            ->whereNotNull('user_id')
            ->whereNotNull('company_id')
            ->when($companyId, fn (Builder $q) => $q->where('company_id', $companyId))
            ->when($userId, fn (Builder $q) => $q->where('user_id', $userId))
            ->with(['user:id,name', 'company:id,name'])
            ->orderByDesc('summary.last_at')
            ->paginate(20)
            ->withQueryString();

        $paginator->getCollection()->each(function (AiConversation $row): void {
            $row->title = Str::limit($row->title, 90);
            $row->user_name = $row->user->name ?? '#'.$row->user_id;
            $row->company_name = $row->company->name ?? '#'.$row->company_id;
        });

        return $paginator;
    }
}

<?php

namespace App\Http\Controllers;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Models\FiscalYear;
use App\Services\AiChatLogService;
use App\Services\AiConfigService;
use App\Services\AiRateLimitService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Streaming\Events\Error as AiStreamError;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolResult;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AiChatController extends Controller
{
    public function __construct(
        private readonly AiConfigService $aiConfigService,
        private readonly AiRateLimitService $rateLimitService,
        private readonly AiChatLogService $chatLogService,
    ) {}

    public function stream(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        throw_if($user === null, AuthorizationException::class);

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
        ]);

        if (! $this->aiConfigService->isConfigured()) {
            return response()->json([
                'message' => __('AI assistant is not configured by the administrator yet.'),
            ], 503);
        }

        $activeFiscalYear = config('active-fiscal-year-id')
            ? FiscalYear::with('company')->find(config('active-fiscal-year-id'))
            : null;
        $companyId = (int) ($activeFiscalYear?->company_id ?? config('active-company-id', 0));

        if (! $activeFiscalYear || $companyId <= 0) {
            return response()->json([
                'message' => __('Please select an active company and fiscal year first.'),
            ], 422);
        }

        if (! $user->fiscalYears()->where('fiscal_years.id', $activeFiscalYear->id)->exists()) {
            return response()->json([
                'message' => __('Access to the selected fiscal year is not permitted.'),
            ], 403);
        }

        $quota = $this->rateLimitService->checkQuota($user, $companyId);
        if (! $quota['allowed']) {
            return response()->json([
                'message' => $quota['reason'],
                'quota' => $quota,
            ], $quota['status']);
        }

        // One in-flight stream per user: the quota check is not atomic with usage recording,
        // so parallel requests could otherwise all pass the check and overshoot the daily limit.
        $streamLock = Cache::lock('ai-chat-stream:'.$user->id, 130);
        if (! $streamLock->get()) {
            return response()->json([
                'message' => __('Another AI request is still in progress. Please wait for it to finish.'),
            ], 429);
        }

        $this->rateLimitService->hitRateLimit($user, $companyId);
        $runtime = $this->aiConfigService->applyRuntimeConfig();

        $message = trim($validated['message']);
        $conversationKey = $this->chatLogService->sessionKey($activeFiscalYear->id);
        $conversationId = (string) $request->session()->get($conversationKey);
        if ($conversationId === '' || ! $this->chatLogService->userOwnsConversation($conversationId, $user, $companyId)) {
            $conversationId = $this->chatLogService->newConversationId();
            $request->session()->put($conversationKey, $conversationId);
        }
        $history = $this->chatLogService->history($conversationId, $user->id, $companyId);

        $agent = new AccountingAssistantAgent(
            user: $user,
            activeFiscalYear: $activeFiscalYear,
            history: $history,
        );

        return response()->stream(function () use ($agent, $message, $runtime, $user, $companyId, $activeFiscalYear, $conversationId, $streamLock): void {
            if (! app()->runningUnitTests()) {
                @set_time_limit(120);
            }

            ignore_user_abort(true);

            $assistantText = '';
            $promptTokens = 0;
            $completionTokens = 0;
            $toolCalls = [];
            $streamFailed = false;

            try {
                $stream = $agent->stream(
                    $message,
                    provider: $runtime['provider'],
                    model: $runtime['model'],
                );

                foreach ($stream as $event) {
                    if ($event instanceof TextDelta) {
                        $assistantText .= $event->delta;
                        $this->emitSseEvent([
                            'type' => 'delta',
                            'delta' => $event->delta,
                        ]);
                    } elseif ($event instanceof ToolCall) {
                        $toolCalls[$event->toolCall->id] = [
                            'name' => $event->toolCall->name,
                            'arguments' => $event->toolCall->arguments,
                            'successful' => null,
                            'result' => null,
                        ];
                        $this->emitSseEvent([
                            'type' => 'tool_call',
                            'tool_name' => $event->toolCall->name,
                        ]);
                    } elseif ($event instanceof ToolResult) {
                        $callKey = array_key_exists($event->toolResult->id, $toolCalls)
                            ? $event->toolResult->id
                            : array_key_first(array_filter(
                                $toolCalls,
                                fn (array $call) => $call['name'] === $event->toolResult->name && $call['successful'] === null,
                            )) ?? $event->toolResult->id;
                        $toolCalls[$callKey] ??= ['name' => $event->toolResult->name, 'arguments' => $event->toolResult->arguments];
                        $toolCalls[$callKey]['successful'] = $event->successful;
                        $toolCalls[$callKey]['result'] = $this->summarizeToolResult($event->toolResult->result, $event->error);
                        $this->emitSseEvent([
                            'type' => 'tool_result',
                            'tool_name' => $event->toolResult->name,
                            'successful' => $event->successful,
                        ]);
                    } elseif ($event instanceof AiStreamError) {
                        $streamFailed = true;
                        report(new \RuntimeException('AI stream error: '.$event->message));
                        $this->emitSseEvent([
                            'type' => 'error',
                            'message' => __('AI assistant failed to respond. Please try again.'),
                        ]);
                    } elseif ($event instanceof StreamEnd && $event->usage instanceof TextUsage) {
                        $promptTokens += $event->usage->inputTokens;
                        $completionTokens += $event->usage->outputTokens;
                    }
                }

                if ($promptTokens + $completionTokens === 0) {
                    $promptTokens = max(1, (int) ceil(mb_strlen($message) / 4));
                    $completionTokens = max(1, (int) ceil(mb_strlen($assistantText) / 4));
                }

                $usageRecord = $this->rateLimitService->recordUsage(
                    user: $user,
                    companyId: $companyId,
                    fiscalYearId: $activeFiscalYear->id,
                    provider: $runtime['provider'],
                    model: $runtime['model'],
                    promptTokens: $promptTokens,
                    completionTokens: $completionTokens,
                );

                $this->chatLogService->logExchange(
                    $conversationId, $user, $companyId, $activeFiscalYear->id,
                    $message, $assistantText, array_values($toolCalls),
                    $usageRecord->prompt_tokens, $usageRecord->completion_tokens,
                    failed: $streamFailed,
                );

                $updatedQuota = $this->rateLimitService->checkQuota($user, $companyId);

                if (! $streamFailed) {
                    $this->emitSseEvent([
                        'type' => 'done',
                        'usage' => [
                            'prompt_tokens' => $usageRecord->prompt_tokens,
                            'completion_tokens' => $usageRecord->completion_tokens,
                            'total_tokens' => $usageRecord->total_tokens,
                        ],
                        'quota' => $updatedQuota,
                    ]);
                }
            } catch (Throwable $exception) {
                report($exception);

                // Tokens may already have been spent upstream: count what we saw (or an estimate).
                if ($promptTokens + $completionTokens === 0) {
                    $promptTokens = max(1, (int) ceil(mb_strlen($message) / 4));
                    $completionTokens = (int) ceil(mb_strlen($assistantText) / 4);
                }
                try {
                    $this->rateLimitService->recordUsage(
                        user: $user,
                        companyId: $companyId,
                        fiscalYearId: $activeFiscalYear->id,
                        provider: $runtime['provider'],
                        model: $runtime['model'],
                        promptTokens: $promptTokens,
                        completionTokens: $completionTokens,
                    );
                } catch (Throwable $usageException) {
                    report($usageException);
                }

                try {
                    $this->chatLogService->logExchange(
                        $conversationId, $user, $companyId, $activeFiscalYear->id,
                        $message, $assistantText, array_values($toolCalls),
                        $promptTokens, $completionTokens, failed: true,
                    );
                } catch (Throwable $logException) {
                    report($logException);
                }

                $this->emitSseEvent([
                    'type' => 'error',
                    'message' => __('AI assistant failed to respond. Please try again.'),
                ]);
            }

            $streamLock->release();

            echo "data: [DONE]\n\n";
            $this->flushOutput();
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $fiscalYearId = (int) config('active-fiscal-year-id', 0);
        if ($fiscalYearId > 0) {
            $request->session()->forget($this->chatLogService->sessionKey($fiscalYearId));
        }

        return response()->json(['ok' => true]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId();

        return response()->json([
            'conversations' => $this->chatLogService->recentConversations($request->user(), $companyId)
                ->map(fn ($row) => [
                    'id' => $row->conversation_id,
                    'title' => $row->title,
                    'last_at' => formatDateTime($row->last_at),
                ])->values(),
            'current' => (string) $request->session()->get($this->chatLogService->sessionKey((int) config('active-fiscal-year-id', 0)), ''),
        ]);
    }

    public function resume(Request $request, string $conversation): JsonResponse
    {
        $user = $request->user();
        $companyId = $this->activeCompanyId();
        $fiscalYearId = (int) config('active-fiscal-year-id', 0);

        abort_unless($fiscalYearId > 0 && $this->chatLogService->userOwnsConversation($conversation, $user, $companyId), 404);

        $request->session()->put($this->chatLogService->sessionKey($fiscalYearId), $conversation);

        return response()->json(['messages' => $this->chatLogService->display($conversation, $user->id, $companyId)]);
    }

    /**
     * The web middleware only sets the active fiscal year, so the company comes from it.
     */
    private function activeCompanyId(): int
    {
        $fiscalYearId = (int) config('active-fiscal-year-id', 0);

        return $fiscalYearId > 0 ? (int) FiscalYear::query()->whereKey($fiscalYearId)->value('company_id') : 0;
    }

    private function summarizeToolResult(mixed $result, ?string $error): string
    {
        $text = is_string($result) ? $result : (json_encode($result, JSON_UNESCAPED_UNICODE) ?: '');

        return Str::limit(trim(($error ? "[error] {$error}\n" : '').$text), 4000, "\n… [truncated]");
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function emitSseEvent(array $payload): void
    {
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n\n";
        $this->flushOutput();
    }

    private function flushOutput(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}

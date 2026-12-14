<?php

namespace App\Http\Controllers;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Ai\Support\SetupWriteProposal;
use App\Ai\Tools\McpAccountingToolAdapter;
use App\Models\FiscalYear;
use App\Models\User;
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
        if ($conversationId === '' || ! $this->chatLogService->userOwnsConversation($conversationId, $user, $activeFiscalYear)) {
            $conversationId = $this->chatLogService->newConversationId();
            $request->session()->put($conversationKey, $conversationId);
        }
        $history = $this->chatLogService->history($conversationId, $user->id, $activeFiscalYear);

        $proposalKey = $this->setupProposalKey($request, $user, $activeFiscalYear, $conversationId);
        Cache::forget($proposalKey);
        $setupProposal = new SetupWriteProposal;
        $agent = new AccountingAssistantAgent(
            user: $user,
            activeFiscalYear: $activeFiscalYear,
            history: $history,
            setupProposal: $setupProposal,
        );

        $streamId = (string) Str::uuid();

        return response()->stream(function () use ($agent, $message, $runtime, $user, $companyId, $activeFiscalYear, $conversationId, $streamId, $streamLock, $setupProposal, $proposalKey): void {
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
                    } elseif ($event instanceof StreamEnd && $event->usage instanceof TextUsage) {
                        $promptTokens += $event->usage->inputTokens;
                        $completionTokens += $event->usage->outputTokens;
                    }
                }
            } catch (Throwable $exception) {
                report($exception);
                $streamFailed = true;
            }

            // Tokens may already have been spent upstream even when the stream fails.
            if ($promptTokens + $completionTokens === 0) {
                $promptTokens = max(1, (int) ceil(mb_strlen($message) / 4));
                $completionTokens = max($streamFailed ? 0 : 1, (int) ceil(mb_strlen($assistantText) / 4));
            }

            try {
                $usageRecord = $this->rateLimitService->recordUsage(
                    streamId: $streamId,
                    user: $user,
                    companyId: $companyId,
                    fiscalYearId: $activeFiscalYear->id,
                    provider: $runtime['provider'],
                    model: $runtime['model'],
                    promptTokens: $promptTokens,
                    completionTokens: $completionTokens,
                );
            } catch (Throwable $exception) {
                report($exception);
                $streamFailed = true;
            }

            try {
                $this->chatLogService->logExchange(
                    $conversationId, $user, $companyId, $activeFiscalYear->id,
                    $message, $assistantText, array_values($toolCalls),
                    $promptTokens, $completionTokens,
                    failed: $streamFailed,
                );

                if (! $streamFailed) {
                    if ($proposal = $setupProposal->proposal) {
                        Cache::put($proposalKey, $proposal, now()->addMinutes(15));
                        $this->emitSseEvent(['type' => 'setup_proposal', 'proposal' => $proposal]);
                    }
                    $this->emitSseEvent([
                        'type' => 'done',
                        'usage' => [
                            'prompt_tokens' => $usageRecord->prompt_tokens,
                            'completion_tokens' => $usageRecord->completion_tokens,
                            'total_tokens' => $usageRecord->total_tokens,
                        ],
                        'quota' => $this->rateLimitService->checkQuota($user, $companyId),
                    ]);
                }
            } catch (Throwable $exception) {
                report($exception);
                $streamFailed = true;
            } finally {
                $streamLock->release();
            }

            if ($streamFailed) {
                $this->emitSseEvent([
                    'type' => 'error',
                    'message' => __('AI assistant failed to respond. Please try again.'),
                ]);
            }

            echo "data: [DONE]\n\n";
            $this->flushOutput();
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function reviewSetupWrite(Request $request): JsonResponse
    {
        $decision = $request->validate([
            'id' => ['required', 'uuid'],
            'confirm' => ['required', 'boolean'],
        ]);
        $user = $request->user();
        $year = $this->authorizedActiveFiscalYear($user);
        abort_unless($year && ! $year->isClosed(), 403);

        $conversation = (string) $request->session()->get($this->chatLogService->sessionKey($year->id));
        $key = $this->setupProposalKey($request, $user, $year, $conversation);
        $lock = Cache::lock('ai-chat-stream:'.$user->id, 130);
        abort_unless($lock->get(), 429, __('Another AI request is still in progress. Please wait for it to finish.'));

        try {
            $proposal = Cache::get($key);
            abort_unless(
                $proposal && $proposal['id'] === $decision['id']
                    && $this->chatLogService->userOwnsConversation($conversation, $user, $year),
                409,
                __('This setup proposal is no longer available. Ask the assistant to prepare it again.'),
            );
            $tool = SetupWriteProposal::tool($proposal['tool']);
            abort_unless($tool, 409);

            // Consume the reviewed payload before executing it. Retries cannot write it again.
            Cache::forget($key);
            $confirmed = (bool) $decision['confirm'];
            $userMessage = $confirmed ? __('Confirm and save') : __('Cancel');
            $answer = __('Setup action cancelled.');
            $calls = [];
            $success = true;

            if ($confirmed) {
                $response = (new McpAccountingToolAdapter($tool, $user, $year->id))->execute($proposal['arguments']);
                $result = (string) $response->content();
                $success = ! $response->isError();
                $details = json_decode($result, true);
                if ($success) {
                    $answer = match (true) {
                        $tool->name() === 'set_company_setup_step' => $details['skipped']
                            ? __('Setup step skipped.')
                            : __('Setup step resumed.'),
                        ($details['created'] ?? true) === false => __('The account already exists.'),
                        isset($details['number']) => __('Saved successfully. Number: :number', ['number' => $details['number']]),
                        default => __('Saved successfully.'),
                    };
                } else {
                    $answer = isset($details['errors'])
                        ? collect($details['errors'])->flatten()->implode("\n")
                        : ($details['message'] ?? $result);
                }
                $calls[] = [
                    'name' => $tool->name(),
                    'arguments' => $proposal['arguments'],
                    'successful' => $success,
                    'result' => $this->summarizeToolResult($result, null),
                ];
            }

            try {
                $this->chatLogService->logExchange(
                    $conversation, $user, $year->company_id, $year->id,
                    $userMessage, $answer, $calls, 0, 0,
                );
            } catch (Throwable $exception) {
                report($exception);
            }

            return response()->json(['message' => $answer, 'successful' => $success]);
        } finally {
            $lock->release();
        }
    }

    private function setupProposalKey(Request $request, User $user, FiscalYear $year, string $conversation): string
    {
        return 'ai-setup-proposal:'.hash('sha256', implode(':', [$request->session()->getId(), $user->id, $year->id, $conversation]));
    }

    public function reset(Request $request): JsonResponse
    {
        $fiscalYearId = (int) config('active-fiscal-year-id', 0);
        if ($fiscalYearId > 0) {
            $sessionKey = $this->chatLogService->sessionKey($fiscalYearId);
            $year = $this->authorizedActiveFiscalYear($request->user());
            if ($year) {
                Cache::forget($this->setupProposalKey($request, $request->user(), $year, (string) $request->session()->get($sessionKey)));
            }
            $request->session()->forget($sessionKey);
        }

        return response()->json(['ok' => true]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $user = $request->user();
        $fiscalYear = $this->authorizedActiveFiscalYear($user);

        if (! $fiscalYear) {
            return response()->json(['conversations' => [], 'current' => '']);
        }

        $current = (string) $request->session()->get($this->chatLogService->sessionKey($fiscalYear->id), '');

        return response()->json([
            'conversations' => $this->chatLogService->recentConversations($user, $fiscalYear)
                ->map(fn ($row) => [
                    'id' => $row->conversation_id,
                    'title' => $row->title,
                    'last_at' => formatDateTime($row->last_at),
                ])->values(),
            'current' => $current !== '' && $this->chatLogService->userOwnsConversation($current, $user, $fiscalYear)
                ? $current
                : '',
        ]);
    }

    public function resume(Request $request, string $conversation): JsonResponse
    {
        $user = $request->user();
        $fiscalYear = $this->authorizedActiveFiscalYear($user);

        abort_unless($fiscalYear && $this->chatLogService->userOwnsConversation($conversation, $user, $fiscalYear), 404);

        $request->session()->put($this->chatLogService->sessionKey($fiscalYear->id), $conversation);

        return response()->json(['messages' => $this->chatLogService->display($conversation, $user->id, $fiscalYear)]);
    }

    private function authorizedActiveFiscalYear(User $user): ?FiscalYear
    {
        return $user->fiscalYears()->find(config('active-fiscal-year-id'));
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

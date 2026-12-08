<?php

namespace App\Http\Controllers;

use App\Ai\Agents\AccountingAssistantAgent;
use App\Mcp\Tools\AccountingTool;
use App\Mcp\Tools\ApproveInvoiceTool;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\AiAccountingActionService;
use App\Services\AiChatLogService;
use App\Services\AiConfigService;
use App\Services\AiRateLimitService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\Lock;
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
    // The provider can make up to ten steps with a 60-second timeout per step.
    private const STREAM_LOCK_SECONDS = 900;

    public function __construct(
        private readonly AiConfigService $aiConfigService,
        private readonly AiRateLimitService $rateLimitService,
        private readonly AiChatLogService $chatLogService,
        private readonly AiAccountingActionService $accountingActions,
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

        // A stream's cost is unknown until it settles. Only one stream may use either
        // budget at a time, and both locks must be held before reading completed usage.
        $userLock = Cache::lock('ai-chat-stream:'.$user->id, self::STREAM_LOCK_SECONDS);
        if (! $userLock->get()) {
            return response()->json([
                'message' => __('Another AI request is still in progress. Please wait for it to finish.'),
            ], 429);
        }

        $companyLock = Cache::lock('ai-chat-company-stream:'.$companyId, self::STREAM_LOCK_SECONDS);

        try {
            if (! $companyLock->get()) {
                return response()->json([
                    'message' => __('Another AI request for this company is in progress. Please try again when it finishes.'),
                ], 429);
            }

            $quota = $this->rateLimitService->checkQuota($user, $companyId);
            if (! $quota['allowed']) {
                return response()->json([
                    'message' => $quota['reason'],
                    'quota' => $quota,
                ], $quota['status']);
            }

            return $streamResponse = $this->startStream(
                $request, $user, $activeFiscalYear, $companyId, trim($validated['message']), $userLock, $companyLock,
            );
        } finally {
            if (! isset($streamResponse)) {
                $companyLock->release();
                $userLock->release();
            }
        }
    }

    private function startStream(
        Request $request,
        User $user,
        FiscalYear $activeFiscalYear,
        int $companyId,
        string $message,
        Lock $userLock,
        Lock $companyLock,
    ): StreamedResponse {
        $this->rateLimitService->hitRateLimit($user, $companyId);
        $runtime = $this->aiConfigService->applyRuntimeConfig();

        $conversationKey = $this->chatLogService->sessionKey($activeFiscalYear->id);
        $conversationId = (string) $request->session()->get($conversationKey);
        if ($conversationId === '' || ! $this->chatLogService->userOwnsConversation($conversationId, $user, $activeFiscalYear)) {
            $conversationId = $this->chatLogService->newConversationId();
            $request->session()->put($conversationKey, $conversationId);
        }
        $history = $this->chatLogService->history($conversationId, $user->id, $activeFiscalYear);

        $actionScope = $this->actionScope($request, $user, $activeFiscalYear, $conversationId);
        $proposedAction = null;
        $agent = new AccountingAssistantAgent(
            user: $user,
            activeFiscalYear: $activeFiscalYear,
            history: $history,
            proposeWrite: function (AccountingTool $tool, array $arguments) use (&$proposedAction): bool {
                if ($proposedAction !== null) {
                    return false;
                }

                $proposedAction = [$tool, $arguments];

                return true;
            },
        );

        $streamId = (string) Str::uuid();

        return response()->stream(function () use ($agent, $message, $runtime, $user, $companyId, $activeFiscalYear, $conversationId, $streamId, $userLock, $companyLock, $actionScope, &$proposedAction): void {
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
                    if ($proposedAction !== null) {
                        [$tool, $arguments] = $proposedAction;
                        $this->emitSseEvent([
                            'type' => 'accounting_action',
                            'proposal' => $this->accountingActions->propose($actionScope, $tool, $arguments),
                        ]);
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
                $companyLock->release();
                $userLock->release();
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

    public function decideAccountingAction(Request $request, string $proposal): JsonResponse
    {
        $decision = $request->validate(['decision' => ['required', 'in:confirm,cancel']])['decision'];
        $user = $request->user();
        $fiscalYear = $this->authorizedActiveFiscalYear($user);
        abort_unless($fiscalYear, 403);

        if ($decision === 'confirm') {
            abort_unless($this->aiConfigService->isConfigured(), 503, __('AI assistant is not configured by the administrator yet.'));
            $quota = $this->rateLimitService->checkQuota($user, $fiscalYear->company_id);
            abort_if($quota['status'] === 403, 403, $quota['reason']);
        }

        $conversationId = (string) $request->session()->get($this->chatLogService->sessionKey($fiscalYear->id));
        $scope = $this->actionScope($request, $user, $fiscalYear, $conversationId);
        $action = $this->accountingActions->consume($scope, $proposal);
        abort_unless($action, 404, __('This accounting proposal is no longer available. Ask the assistant to propose it again.'));

        if ($decision === 'cancel') {
            return response()->json(['message' => __('Accounting action cancelled.')]);
        }

        /** @var AccountingTool $tool */
        $tool = app($action['tool']);
        $arguments = $action['arguments'];

        if ($tool instanceof ApproveInvoiceTool && $action['warning'] !== null) {
            $tool->confirmReviewedConflicts($action['warning']['message'], $action['warning']['conflicts']);
        }

        $response = $this->accountingActions->runTool($tool, $user, $arguments);
        $result = (string) $response->content();
        $data = json_decode($result, true);

        if ($response->isError() && $tool instanceof ApproveInvoiceTool && ($data['needs_confirmation'] ?? false)) {
            return response()->json([
                'proposal' => $this->accountingActions->propose($scope, $tool, $arguments, $data),
            ]);
        }

        $message = $data['message'] ?? ($response->isError() ? $result : __('Accounting action completed.'));
        $this->chatLogService->logExchange(
            $conversationId, $user, $fiscalYear->company_id, $fiscalYear->id,
            __('Confirmed accounting action: :action', ['action' => $tool->name()]),
            $response->isError() ? $message : $result,
            [[
                'name' => $tool->name(),
                'arguments' => $arguments,
                'successful' => ! $response->isError(),
                'result' => $this->summarizeToolResult($result, null),
            ]],
            0, 0,
        );

        return response()->json(['message' => $message], $response->isError() ? 422 : 200);
    }

    private function actionScope(Request $request, User $user, FiscalYear $fiscalYear, string $conversationId): string
    {
        return implode(':', [$request->session()->getId(), $user->id, $fiscalYear->id, $conversationId]);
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

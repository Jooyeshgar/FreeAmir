<?php

namespace App\Ai\Tools\Memory;

use App\Models\FiscalYear;
use App\Services\AiMemoryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class AddMemoryTool extends AiMemoryTool
{
    public function name(): string
    {
        return 'add_my_memory';
    }

    public function description(): string
    {
        return 'Save a short persistent working rule or preference for the logged-in user in the active fiscal year. Never save tokens, passwords, API keys, or secrets.';
    }

    public function schema(JsonSchema $schema): array
    {
        $maxLength = app(AiMemoryService::class)->maxItemLength();

        return [
            'content' => $schema->string()->max($maxLength)->required()->description('Short memory note to save for this user and active fiscal year.'),
        ];
    }

    protected function run(Request $request, FiscalYear $year): array
    {
        $service = app(AiMemoryService::class);
        $memory = $service->create($this->user, $year, (string) ($request->all()['content'] ?? ''));

        return [
            'saved' => true,
            'id' => $memory->id,
            'content' => $memory->content,
            'limits' => $service->limitsFor($this->user, $year),
        ];
    }
}

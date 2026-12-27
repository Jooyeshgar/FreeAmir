<?php

namespace App\Ai\Tools\Memory;

use App\Models\AiMemory;
use App\Models\FiscalYear;
use App\Services\AiMemoryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class UpdateMemoryTool extends AiMemoryTool
{
    public function name(): string
    {
        return 'update_my_memory';
    }

    public function description(): string
    {
        return 'Update one of the logged-in user\'s saved memory items in the active fiscal year. Use the item ID from the Persistent Memory section.';
    }

    public function schema(JsonSchema $schema): array
    {
        $maxLength = app(AiMemoryService::class)->maxItemLength();

        return [
            'id' => $schema->integer()->min(1)->required()->description('ID of the memory item to update.'),
            'content' => $schema->string()->max($maxLength)->required()->description('Updated memory note text.'),
        ];
    }

    protected function run(Request $request, FiscalYear $year): array
    {
        $arguments = $request->all();
        $memory = AiMemory::query()
            ->where('user_id', $this->user->id)
            ->where('fiscal_year_id', $year->id)
            ->find((int) ($arguments['id'] ?? 0));

        if ($memory === null) {
            return ['error' => __('Memory item not found.')];
        }

        $updated = app(AiMemoryService::class)->update($memory, (string) ($arguments['content'] ?? ''));

        return [
            'updated' => true,
            'id' => $updated->id,
            'content' => $updated->content,
        ];
    }
}

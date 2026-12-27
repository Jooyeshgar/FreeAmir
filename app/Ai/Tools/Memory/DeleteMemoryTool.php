<?php

namespace App\Ai\Tools\Memory;

use App\Models\AiMemory;
use App\Models\FiscalYear;
use App\Services\AiMemoryService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

class DeleteMemoryTool extends AiMemoryTool
{
    public function name(): string
    {
        return 'delete_my_memory';
    }

    public function description(): string
    {
        return 'Delete one of the logged-in user\'s saved memory items in the active fiscal year. Use the item ID from the Persistent Memory section.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('ID of the memory item to delete.'),
        ];
    }

    protected function run(Request $request, FiscalYear $year): array
    {
        $id = (int) ($request->all()['id'] ?? 0);
        $memory = AiMemory::query()
            ->where('user_id', $this->user->id)
            ->where('fiscal_year_id', $year->id)
            ->find($id);

        if ($memory === null) {
            return ['error' => __('Memory item not found.')];
        }

        app(AiMemoryService::class)->delete($memory);

        return ['deleted' => true, 'id' => $id];
    }
}

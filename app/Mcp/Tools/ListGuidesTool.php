<?php

namespace App\Mcp\Tools;

use App\Services\GuideLibrary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
class ListGuidesTool extends Tool
{
    protected string $name = 'list_guides';

    protected string $description = 'List FreeAmir user guides with localized titles, short summaries, sections, and citation URLs. Filter by section or a word or phrase, follow next_page when needed, then pass the chosen path to read_guide. No fiscal year is needed.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'language' => $schema->string()->enum(['fa', 'en'])->description('Use the language of the user’s question.'),
            'section' => $schema->string()->max(60)->description('A section key from the catalog response, such as accounting, invoices, or management.'),
            'query' => $schema->string()->max(120)->description('A word or phrase in the title, summary, or path.'),
            'page' => $schema->integer()->min(1)->max(10000)->description('Page number, starting at 1.'),
        ];
    }

    public function handle(Request $request, GuideLibrary $guides): Response
    {
        try {
            $arguments = $request->validate([
                'language' => 'sometimes|required|in:fa,en',
                'section' => 'sometimes|required|string|max:60',
                'query' => 'sometimes|required|string|max:120',
                'page' => 'sometimes|required|integer|min:1|max:10000',
            ]);
        } catch (ValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        $catalog = $guides->catalog(
            $arguments['language'] ?? (app()->isLocale('en') ? 'en' : 'fa'),
            $arguments['section'] ?? null,
            $arguments['query'] ?? null,
            (int) ($arguments['page'] ?? 1),
        );

        return Response::text(json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}

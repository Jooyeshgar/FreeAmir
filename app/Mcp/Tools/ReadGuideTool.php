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
class ReadGuideTool extends Tool
{
    protected string $name = 'read_guide';

    protected string $description = 'Read a FreeAmir guide from list_guides. Returns the Markdown and the title and URL to cite. Prefers the requested language and falls back to the available translation. No fiscal year is needed.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->max(255)->required()->description('Guide path returned by list_guides, relative to the documentation directory.'),
            'language' => $schema->string()->enum(['fa', 'en'])->description('Optional language override. The listed path’s language is preferred by default.'),
        ];
    }

    public function handle(Request $request, GuideLibrary $guides): Response
    {
        try {
            $arguments = $request->validate([
                'path' => 'required|string|max:255',
                'language' => 'sometimes|required|in:fa,en',
            ]);
        } catch (ValidationException $exception) {
            return Response::error($exception->getMessage());
        }

        $guide = $guides->read($arguments['path'], $arguments['language'] ?? null);
        if ($guide === null) {
            return Response::error(__('Guide unavailable. Use list_guides to find a valid guide path.'));
        }

        return Response::text(json_encode($guide, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}

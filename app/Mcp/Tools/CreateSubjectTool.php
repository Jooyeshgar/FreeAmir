<?php

namespace App\Mcp\Tools;

use App\Http\Requests\StoreSubjectRequest;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\SubjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class CreateSubjectTool extends AccountingTool
{
    protected string $name = 'create_subject';

    protected string $description = 'Create a chart-of-accounts subject (سرفصل) in the selected authorized open fiscal year, under an optional parent subject. If a subject with the same name already exists under the same parent, nothing is created and the existing subject is returned (created is false). The code is generated automatically unless a code portion (up to 3 digits, appended to the parent code) is given. Type and permanence are inherited from the parent. Find parents with list_subjects.';

    protected array $permissionGroups = [['subjects.store', 'subjects.create']];

    protected bool $readOnlyHint = false;

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'name' => $schema->string()->min(1)->max(60)->required(),
            'parent_id' => $schema->integer()->min(1)->description('Parent subject ID in the selected fiscal year. Omit to create a root subject.'),
            'code' => $schema->string()->max(3)->description('Optional code portion of up to 3 digits appended to the parent code. Defaults to the next free code.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'min:1', 'max:60'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'code' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{1,3}$/'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $name = trim((string) $arguments['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => __('The name field is required.')]);
        }

        $parentId = $arguments['parent_id'] ?? null;
        $parent = null;
        if ($parentId !== null) {
            // Subject is scoped to the selected fiscal year.
            $parent = Subject::query()->find($parentId);
            if (! $parent) {
                throw ValidationException::withMessages(['parent_id' => __('Parent subject not found in the given fiscal year.')]);
            }
        }

        $existing = Subject::query()
            ->where('name', $name)
            ->where(fn ($query) => $parent ? $query->where('parent_id', $parent->id) : $query->whereNull('parent_id')->orWhere('parent_id', 0))
            ->orderBy('id')
            ->first();

        $created = $existing === null;
        if ($created) {
            $request = $this->validateFormRequest(StoreSubjectRequest::class, [
                'name' => $name,
                'parent_id' => $parent?->id,
                'subject_code' => $arguments['code'] ?? null,
                'type' => $parent?->type?->valueName() ?? 'both',
            ]);

            $existing = app(SubjectService::class)->createSubject(
                $request->getValidatedData() + ['fiscal_year_id' => (int) $fiscalYear->id]
            );
        }

        return $this->success([
            'id' => (int) $existing->id,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'code' => (string) $existing->code,
            'formatted_code' => $existing->formattedCode(),
            'name' => (string) $existing->name,
            'parent_id' => $existing->parent_id ? (int) $existing->parent_id : null,
            'type' => $existing->type?->valueName(),
            'created' => $created,
            'message' => $created
                ? __('Subject created successfully.')
                : __('A subject with this name already exists under the same parent; the existing subject is returned.'),
        ]);
    }
}

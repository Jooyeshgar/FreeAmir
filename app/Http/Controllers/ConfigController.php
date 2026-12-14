<?php

namespace App\Http\Controllers;

use App\Enums\ConfigTitle;
use App\Models\Config;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\FiscalYearMutationGuard;
use App\Services\SubjectService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ConfigController extends Controller
{
    public function __construct(private readonly SubjectService $subjectService) {}

    public function index()
    {
        $configsTitle = array_map(fn ($case) => [
            'value' => $case->value,
            'label' => $case->label(),
        ], ConfigTitle::cases());
        $configs = Config::where('key', '!=', 'ai_api_token')->get();
        $subjects = Subject::all();

        return view('configs.index', compact('subjects', 'configs', 'configsTitle'))->with('fiscalYearClosed', FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false);
    }

    public function edit($key)
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        $configTitle = ConfigTitle::tryFrom(strtoupper($key));
        abort_unless($configTitle, 404);
        $key = strtolower($configTitle->value);

        $config = Config::where('key', $key)->first();

        // If config doesn't exist, create a new instance (not saved yet)
        if (! $config) {
            $config = new Config;
            $config->fiscal_year_id = getActiveFiscalYear();
            $config->key = $key;
            $config->value = 0;
            $config->type = '2';
            $config->category = '1';
            $config->desc = $configTitle->label();
            $config->save();
        }
        $selectedSubjectId = (int) (config('amir.'.$config->key) ?: $config->value);
        $selectedSubject = $selectedSubjectId ? Subject::find($selectedSubjectId) : null;
        $selectedRootId = $selectedSubject ? $this->resolveRootId($selectedSubject) : null;
        $subjects = $this->subjectService->buildSubjectTreeForRootSelection($selectedRootId);

        return view('configs.edit', compact('subjects', 'config', 'selectedSubject'));
    }

    public function update(Request $request)
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        $validatedData = $request->validate([
            'code' => 'required|exists:subjects,code|numeric',
            'key' => ['required', 'string', Rule::in($this->supportedKeys())],
        ]);

        $subject_id = Subject::where('code', $validatedData['code'])->first()->id;

        $config = Config::where('key', $validatedData['key'])->firstOrFail();

        $config->value = (string) $subject_id;
        $config->update();

        return redirect()->route('configs.index')->with('success', __('Config updated successfully.'));
    }

    private function resolveRootId(Subject $subject): int
    {
        $current = $subject;
        $visited = [];

        while ($current && $current->parent_id) {
            if (isset($visited[$current->id])) {
                break;
            }

            $visited[$current->id] = true;
            $current = $current->parent;
        }

        return (int) ($current?->id ?? $subject->id);
    }

    private function supportedKeys(): array
    {
        return array_map(fn (ConfigTitle $title) => strtolower($title->value), ConfigTitle::cases());
    }
}

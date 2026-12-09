<?php

namespace App\Http\Controllers;

use App\Models\Subject;
use App\Services\OnboardingWizardService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OnboardingWizardController extends Controller
{
    public function __construct(
        private readonly OnboardingWizardService $wizardService,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->wizardService->canAccessWizard($user), 403);

        $wizard = $this->wizardService->wizardData($user, $request->query('step'));
        if ($wizard['completedCount'] === $wizard['totalCount']) {
            $request->session()->keep('success');

            return redirect()->route('home');
        }

        return view('onboarding.wizard', $wizard);
    }

    public function updateStep(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'step' => ['required', 'string'],
            'skipped' => ['required', 'boolean'],
        ]);
        $skipped = (bool) $input['skipped'];

        $this->wizardService->setStepSkipped($request->user(), $input['step'], $skipped);

        return redirect()->route('onboarding.wizard', $skipped ? [] : ['step' => $input['step']]);
    }

    public function storePartner(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can('subjects.create') || $user->can('subjects.*'), 403);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
        ]);

        $this->wizardService->createPartner($validated['name']);

        return redirect()
            ->route('onboarding.wizard', ['step' => 'partners'])
            ->with('success', __('Partner account added successfully.'));
    }

    public function destroyPartner(Request $request, Subject $subject): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can('subjects.destroy') || $user->can('subjects.*'), 403);

        $this->wizardService->deletePartner($subject);

        return redirect()
            ->route('onboarding.wizard', ['step' => 'partners'])
            ->with('success', __('Partner account removed successfully.'));
    }

    public function storeOpeningDocument(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can('documents.create') || $user->can('documents.*'), 403);

        $validated = $request->validate([
            'date' => ['required', 'string'],
            'entries' => ['required', 'array'],
            'entries.*.subject_id' => ['required', 'integer'],
            'entries.*.side' => ['required', 'in:debit,credit'],
            'entries.*.amount' => ['nullable'],
            'entries.*.desc' => ['nullable', 'string', 'max:255'],
            'approve' => ['nullable', 'boolean'],
        ]);

        $gregorianDate = jalaliInputToGregorian($validated['date']);
        $document = $this->wizardService->createOpeningDocument(
            $user,
            $gregorianDate,
            $validated['entries'],
            (bool) ($validated['approve'] ?? false),
        );

        return redirect()
            ->route('onboarding.wizard', ['step' => 'done'])
            ->with('success', __('Opening document #:number created successfully.', ['number' => formatNumber($document->number)]));
    }
}

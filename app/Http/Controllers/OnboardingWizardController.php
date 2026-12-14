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

    public function show(Request $request): View
    {
        $user = $request->user();
        abort_unless($this->wizardService->canAccessWizard($user), 403);

        return view('onboarding.wizard', $this->wizardService->wizardData($user, $request->query('step')));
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
}

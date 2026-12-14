<?php

namespace App\Services;

use App\Models\User;

class OnboardingService
{
    public function __construct(
        private readonly OnboardingWizardService $wizardService,
    ) {}

    /**
     * Validate that a return_to parameter is a safe internal relative path.
     */
    public static function safeReturnUrl(mixed $returnTo): ?string
    {
        if (! is_string($returnTo) || $returnTo === '') {
            return null;
        }

        if (preg_match('/[\x00-\x20\x7f]/', $returnTo) === 1) {
            return null;
        }

        if (! str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//') || str_contains($returnTo, '\\')) {
            return null;
        }

        $parts = parse_url($returnTo);
        if (
            $parts === false
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        return $returnTo;
    }

    /**
     * Build the dashboard onboarding checklist state for the given user in the active fiscal year.
     */
    public function forUser(User $user, bool $includeDismissed = false): ?array
    {
        if (! getActiveFiscalYear() || (! $includeDismissed && $user->hasDismissedOnboarding())) {
            return null;
        }

        $steps = collect($this->wizardService->stepDefinitions($user))
            ->map(fn (array $step): array => [
                'key' => $step['key'],
                'title' => $step['title'],
                'completed' => $step['completed'],
                'current' => false,
                'skipped' => $step['skipped'],
                'url' => $step['url'],
            ])
            ->all();

        if ($steps === []) {
            return null;
        }

        $completedCount = collect($steps)->where('completed', true)->count();
        $totalCount = count($steps);

        if ($completedCount === $totalCount) {
            return null;
        }

        foreach ($steps as &$step) {
            if (! $step['completed'] && ! $step['skipped']) {
                $step['current'] = true;
                break;
            }
        }
        unset($step);

        return [
            'steps' => $steps,
            'completedCount' => $completedCount,
            'totalCount' => $totalCount,
            'percentage' => (int) round(($completedCount / $totalCount) * 100),
            'dismissUrl' => route('home.onboarding.dismiss'),
        ];
    }
}

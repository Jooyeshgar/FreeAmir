<?php

namespace App\Ai\Tools\Employee;

use App\Models\Employee;
use App\Models\User;
use App\Services\ActivityLogService;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Concerns\NormalizesMcpResult;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Base for assistant tools that expose only the logged-in employee's own data.
 * The employee is always resolved server-side from the user; tools never accept an employee id.
 */
abstract class EmployeeTool implements Tool
{
    use NormalizesMcpResult;

    public function __construct(protected readonly User $user) {}

    abstract public function name(): string;

    /** Employee portal permission required to use the tool. */
    abstract public function permission(): string;

    abstract protected function run(Request $request, Employee $employee): array;

    public function isAvailable(): bool
    {
        return $this->user->employee !== null && $this->user->can($this->permission());
    }

    public function handle(Request $request): Stringable|string
    {
        $employee = $this->user->employee;

        if ($employee === null || ! $this->user->can($this->permission())) {
            return $this->errorMessage(__('Access denied.'));
        }

        try {
            $result = app(ActivityLogService::class)->withChannel('ai', fn () => $this->run($request, $employee));

            return $this->json($result);
        } catch (ValidationException $exception) {
            return $this->errorMessage(implode(' ', collect($exception->errors())->flatten()->all()));
        }
    }

    /**
     * Accept a Jalali (1405/02/10) or Gregorian (2026-05-01) date and return Gregorian Y-m-d.
     */
    protected function toGregorianDate(string $input, string $field): string
    {
        $input = trim(strtr($input, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']));

        if (preg_match('/^(1[2-5]\d{2})[\/-](\d{1,2})[\/-](\d{1,2})$/', $input, $m)) {
            $converted = jalali_to_gregorian((int) $m[1], (int) $m[2], (int) $m[3], '-');

            return Carbon::parse($converted)->toDateString();
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $input)->toDateString();
        } catch (\Throwable) {
            $attribute = __("validation.attributes.{$field}");

            throw ValidationException::withMessages([$field => __('The :attribute format is invalid.', ['attribute' => $attribute])]);
        }
    }

    protected function minutes(?int $minutes): array
    {
        return ['minutes' => (int) $minutes, 'hours' => sprintf('%02d:%02d', intdiv(abs((int) $minutes), 60), abs((int) $minutes) % 60)];
    }

    protected function jalali(Carbon|string|null $date): ?string
    {
        return $date === null ? null : gregorian_to_jalali_date(Carbon::parse($date)->format('Y/m/d'));
    }
}

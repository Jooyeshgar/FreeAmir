<?php

namespace App\Services\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Create a coded record so that a concurrent insert never surfaces as a server error.
 */
trait CreatesWithUniqueCode
{
    private const CREATE_ATTEMPTS = 3;

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $data  Must contain fiscal_year_id. A blank code is generated here.
     * @param  Closure(array<string, mixed>): Model  $create
     * @param  array<string, string>  $otherUniqueMessages  Messages for other unique attributes, keyed by column.
     *
     * @throws ValidationException
     */
    protected function createWithUniqueCode(string $model, array $data, Closure $create, string $codeTakenMessage, array $otherUniqueMessages = []): Model
    {
        $generated = blank($data['code'] ?? null);

        if ($generated) {
            $data['code'] = $this->nextCode($model, $data['fiscal_year_id']);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn () => $create($data));
            } catch (UniqueConstraintViolationException $exception) {
                report($exception);

                $messages = $generated ? $otherUniqueMessages : ['code' => $codeTakenMessage] + $otherUniqueMessages;

                foreach ($messages as $column => $message) {
                    // A locking read sees rows committed after an outer transaction started.
                    if (filled($data[$column] ?? null) && $model::withoutGlobalScopes()
                        ->where('fiscal_year_id', $data['fiscal_year_id'])
                        ->where($column, $data[$column])
                        ->sharedLock()
                        ->exists()) {
                        throw ValidationException::withMessages([$column => $message]);
                    }
                }

                if ($attempt >= self::CREATE_ATTEMPTS) {
                    throw ValidationException::withMessages(['code' => __('The record could not be saved because of a concurrent change. Please try again.')]);
                }

                if ($generated) {
                    // Always move forward, even if this transaction cannot see the competing row yet.
                    $data['code'] = max($this->nextCode($model, $data['fiscal_year_id']), (int) $data['code'] + 1);
                }
            }
        }
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function nextCode(string $model, int|string $fiscalYearId): int
    {
        $query = $model::withoutGlobalScopes();
        $digitsOnly = $query->getConnection()->getDriverName() === 'sqlite'
            ? "code <> '' and code not glob '*[^0-9]*'"
            : 'code REGEXP "^[0-9]+$"';

        $maxCode = $query
            ->where('fiscal_year_id', $fiscalYearId)
            ->whereRaw($digitsOnly)
            ->selectRaw('MAX(CAST(code AS UNSIGNED)) AS max_code')
            ->value('max_code');

        return (int) $maxCode + 1;
    }
}

<?php

namespace App\Services;

use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TrialBalanceService
{
    public function __construct(private readonly SubjectService $subjectService) {}

    public function getTrialBalanceData(Request $request)
    {
        $this->validateTrialBalanceFilters($request);

        $currentParent = $request->filled('parent_id') ? Subject::findOrFail($request->integer('parent_id')) : null;

        $includeChildren = $request->boolean('include_children', false);

        $subjectName = $request->input('subject_name');

        $filters = $this->normalizeTrialBalanceFilters($request);

        $subjects = $this->buildTrialBalanceSubjects($currentParent, $includeChildren, $subjectName);

        $subjects = $subjects->map(function (Subject $subject) use ($filters) {
            // Opening columns: only documents 1 and 2
            $documentNumbers = $filters['start_document_number'] <= 2 ? [$filters['start_document_number'] - 1] : [1, 2];

            [$openingDebit, $openingCredit] = $this->aggregateSubjectColumns($subject, $filters, $documentNumbers);

            // Turnover columns: respect filters, by default starting from document 3 and excluding 1 and 2
            [$turnoverDebit, $turnoverCredit] = $this->aggregateSubjectColumns($subject, $filters);

            $subject->opening = $openingDebit + $openingCredit;
            $subject->turnover_debit = $turnoverDebit;
            $subject->turnover_credit = $turnoverCredit;

            $total = $openingDebit + $openingCredit + $turnoverDebit + $turnoverCredit;
            $subject->balance = $total;

            return $subject;
        });

        return [
            'subjects' => $subjects,
            'subject_name' => $subjectName,
            'currentParent' => $currentParent,
            'include_children' => $includeChildren,
            'start_date' => convertToJalali($filters['start_date'], true),
            'end_date' => convertToJalali($filters['end_date'], true),
            'start_document_number' => $request->input('start_document_number', 3),
            'end_document_number' => $request->input('end_document_number'),
        ];
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $this->validateTrialBalanceFilters($request);

        $currentParent = $request->filled('parent_id') ? Subject::findOrFail($request->integer('parent_id')) : null;
        $includeChildren = $request->boolean('include_children', false);
        $subjectName = $request->input('subject_name');
        $filters = $this->normalizeTrialBalanceFilters($request);
        $subjects = $this->buildTrialBalanceSubjects($currentParent, $includeChildren, $subjectName);
        $filename = 'trial_balance_'.Carbon::now()->format('Ymd_His').'.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ];

        return response()->stream(function () use ($subjects, $filters) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            fputcsv($handle, [__('Account Code'), __('Account Name'), __('Sum Debit'), __('Sum Credit'), __('Remaining Debit'), __('Remaining Credit')]);

            foreach ($subjects as $subject) {
                [$debitSum, $creditSum] = $this->aggregateSubjectColumns($subject, $filters);

                $sumBed = abs($debitSum);
                $sumBes = $creditSum;
                $net = $debitSum + $creditSum;

                fputcsv($handle, [
                    csvNumber($subject->code),
                    $subject->name,
                    csvNumber($sumBed),
                    csvNumber($sumBes),
                    csvNumber($net < 0 ? abs($net) : 0),
                    csvNumber($net > 0 ? $net : 0),
                ]);
            }

            fclose($handle);
        }, 200, $headers);
    }

    private function validateTrialBalanceFilters(Request $request): void
    {
        $fiscalYear = FiscalYear::findOrFail(getActiveFiscalYear());
        [$fiscalStart, $fiscalEnd] = $fiscalYear->range();
        $fiscalStartDate = $fiscalStart->toDateString();
        $fiscalEndDate = $fiscalEnd->toDateString();

        $dateRule = function (string $attribute, mixed $value, $fail): void {
            try {
                jalaliInputToGregorian((string) $value, $attribute);
            } catch (ValidationException) {
                $fail(__('validation.date_format', [
                    'attribute' => str_replace('_', ' ', $attribute),
                    'format' => 'Y/m/d',
                ]));
            }
        };

        Validator::make($request->all(), [
            'start_document_number' => 'nullable|numeric',
            'end_document_number' => 'nullable|numeric',
            'start_date' => ['bail', 'nullable', 'string', $dateRule],
            'end_date' => ['bail', 'nullable', 'string', $dateRule],
        ])->after(function ($validator) use ($request, $fiscalStartDate, $fiscalEndDate) {
            if ($request->filled('start_document_number') && $request->filled('end_document_number')) {
                if ((int) $request->start_document_number > (int) $request->end_document_number) {
                    $validator->errors()->add('start_document_number', __('Start document number cannot be greater than end document number.'));
                }
            }

            if ($validator->errors()->hasAny(['start_date', 'end_date'])) {
                return;
            }

            $startDate = $request->filled('start_date')
                ? jalaliInputToGregorian($request->input('start_date'), 'start_date')
                : null;
            $endDate = $request->filled('end_date')
                ? jalaliInputToGregorian($request->input('end_date'), 'end_date')
                : null;

            if ($startDate && ($startDate < $fiscalStartDate || $startDate > $fiscalEndDate)) {
                $validator->errors()->add('start_date', __('The start date must be within the active fiscal year.'));
            }

            if ($endDate && ($endDate < $fiscalStartDate || $endDate > $fiscalEndDate)) {
                $validator->errors()->add('end_date', __('The end date must be within the active fiscal year.'));
            }

            if ($startDate && $endDate && $startDate > $endDate) {
                $validator->errors()->add('start_date', __('Start date cannot be greater than end date.'));
            }
        })->validate();
    }

    private function normalizeTrialBalanceFilters(Request $request): array
    {
        $fiscalYear = FiscalYear::findOrFail(getActiveFiscalYear());
        [$fiscalStart, $fiscalEnd] = $fiscalYear->range();

        return [
            'start_date' => $request->filled('start_date') ? jalaliInputToGregorian($request->input('start_date'), 'start_date') : $fiscalStart->toDateString(),
            'end_date' => $request->filled('end_date') ? jalaliInputToGregorian($request->input('end_date'), 'end_date') : $fiscalEnd->toDateString(),
            'start_document_number' => $request->filled('start_document_number') ? (int) $request->input('start_document_number') : 3,
            'end_document_number' => $request->filled('end_document_number') ? (int) $request->input('end_document_number') : null,
        ];
    }

    private function aggregateSubjectColumns(Subject $subject, array $filters, ?array $documentNumbers = null): array
    {
        $ids = $subject->getAllDescendantIds();

        $query = Transaction::query()->whereIn('transactions.subject_id', $ids)->join('documents', 'documents.id', '=', 'transactions.document_id');

        if ($documentNumbers !== null) {
            $query->whereIn('documents.number', $documentNumbers);
        } else {
            $startDocument = $filters['start_document_number'] ?? 3;

            $query->where('documents.number', '>=', $startDocument);

            if ($filters['end_document_number']) {
                $query->where('documents.number', '<=', $filters['end_document_number']);
            }

        }

        if ($filters['start_date']) {
            $query->where('documents.date', '>=', $filters['start_date']);
        }

        if ($filters['end_date']) {
            $query->where('documents.date', '<', Carbon::parse($filters['end_date'])->addDay()->toDateString());
        }

        $sums = $query->selectRaw('
            SUM(CASE WHEN transactions.value < 0 THEN transactions.value ELSE 0 END) as debit_sum,
            SUM(CASE WHEN transactions.value > 0 THEN transactions.value ELSE 0 END) as credit_sum
        ')->first();

        return [(float) ($sums->debit_sum ?? 0), (float) ($sums->credit_sum ?? 0)];
    }

    private function buildTrialBalanceSubjects(?Subject $currentParent, bool $includeChildren, ?string $subjectName = null): Collection
    {
        $nameFilter = function ($query) use ($subjectName) {
            if ($subjectName) {
                $query->where('name', 'like', "%{$subjectName}%");
            }
        };

        if ($currentParent) {
            $currentParent->load([
                'subjectable',
                'children' => fn ($query) => $query->with('subjectable')->orderBy('code')->where($nameFilter),
            ]);

            if ($includeChildren) {
                $currentParent->setAttribute('depth', 0);
                $children = $currentParent->children->map(function (Subject $child) {
                    $child->setAttribute('depth', 1);

                    return $child;
                });

                return collect([$currentParent])->merge($children);
            }

            return $currentParent->children->map(function (Subject $child) {
                $child->setAttribute('depth', 0);

                return $child;
            });
        }

        $rootsQuery = Subject::whereIsRoot()->with(['subjectable', 'children' => fn ($query) => $query->with('subjectable')->orderBy('code')->where($nameFilter)]);

        if ($subjectName) {
            $rootsQuery->where('name', 'like', "%{$subjectName}%");
        }

        $roots = $rootsQuery->orderBy('code')->get();

        if (! $includeChildren) {
            return $roots->map(function (Subject $root) {
                $root->setAttribute('depth', 0);

                return $root;
            });
        }

        return $roots->flatMap(function (Subject $root) {
            $root->setAttribute('depth', 0);
            $children = $root->children->map(function (Subject $child) {
                $child->setAttribute('depth', 1);

                return $child;
            });

            return collect([$root])->merge($children);
        });
    }
}

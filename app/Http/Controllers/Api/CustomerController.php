<?php

namespace App\Http\Controllers\Api;

use App\Enums\CustomerType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreCustomerRequest;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Services\CustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService
    ) {}

    public function index(Request $request, $company): JsonResponse
    {
        $validated = $request->validate([
            'type' => [
                'nullable',
                Rule::in(CustomerType::valueNames()),
            ],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $customers = CustomerService::searchQuery([
            'q' => $validated['q'] ?? '',
            'type' => $validated['type'] ?? null,
        ])
            ->paginate($validated['per_page'] ?? 20, ['*'], 'page', $validated['page'] ?? 1);

        return response()->json([
            'data' => collect($customers->items())
                ->map(fn (Customer $customer) => CustomerService::formatSummary($customer))
                ->all(),
            'meta' => [
                'current_page' => $customers->currentPage(),
                'per_page' => $customers->perPage(),
                'total' => $customers->total(),
                'last_page' => $customers->lastPage(),
                'from' => $customers->firstItem(),
                'to' => $customers->lastItem(),
            ],
        ]);
    }

    public function show($company, $id): JsonResponse
    {
        $customer = Customer::query()
            ->with([
                'group:id,name',
                'subject',
                'introducer:id,name',
            ])
            ->findOrFail($id);

        $currency = (string) (FiscalYear::query()->find(getActiveFiscalYear())?->company?->currency ?: 'Rial');

        return response()->json([
            'data' => CustomerService::formatDetail($customer, $currency),
        ]);
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $lockName = $this->identityLockName($validated);

        $create = function () use ($validated): JsonResponse {
            $duplicate = $this->customerService->findDuplicateIdentity($validated);

            if ($duplicate) {
                return response()->json([
                    'message' => __('A customer with the provided national or economic code already exists.'),
                    'existing_customer' => [
                        'id' => (int) $duplicate->id,
                        'name' => $duplicate->name,
                    ],
                ], 409);
            }

            $validated['type'] = CustomerType::fromName($validated['type']);

            $customer = $this->customerService->create($validated);
            $customer->refresh();
            $customer->load(['group:id,name', 'subject', 'introducer:id,name']);

            $currency = (string) (FiscalYear::query()->find(getActiveFiscalYear())?->company?->currency ?: 'Rial');

            return response()->json([
                'data' => CustomerService::formatDetail($customer, $currency),
            ], 201);
        };

        // The duplicate check and the insert share one lock so concurrent
        // requests with the same identity codes cannot both create a customer.
        return $lockName === null
            ? $create()
            : Cache::lock($lockName, 10)->block(10, $create);
    }

    private function identityLockName(array $validated): ?string
    {
        $personalCode = trim((string) ($validated['personal_code'] ?? ''));
        $economicCode = trim((string) ($validated['ecnmcs_code'] ?? ''));

        if ($personalCode === '' && $economicCode === '') {
            return null;
        }

        return 'customer-identity-'.md5($personalCode.'|'.$economicCode);
    }
}

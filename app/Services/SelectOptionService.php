<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Models\Bank;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SelectOptionService
{
    public static function header(string $type): string
    {
        return match ($type) {
            'product' => __('Product (select)'),
            'service' => __('Service'),
            'customer' => __('Customer (select)'),
            'invoice' => __('Reference Invoice'),
            'bank' => __('Bank'),
            'warehouse' => __('Warehouse'),
            'employee' => __('Employee'),
            'group' => __('Product Group'),
            'service_group' => __('Service group'),
            default => '',
        };
    }

    public static function grouped(iterable $items, string $type, ?callable $extra = null): object
    {
        $groups = [];
        foreach ($items as $item) {
            $item = (object) $item;
            $group = match ($type) {
                'product' => $item->productGroup ?? null,
                'service' => $item->serviceGroup ?? null,
                'customer' => $item->group ?? null,
                default => null,
            };
            $groupId = $group->id ?? 0;
            $groups[$groupId][] = ($extra ? $extra($item) : []) + [
                'id' => $item->id,
                'groupId' => $groupId,
                'groupName' => $group->name ?? match ($type) {
                    'product' => __('Products (select)'),
                    'service' => __('Services'),
                    'customer' => __('Customers (select)'),
                    default => '',
                },
                'text' => $item->name ?? $item->text ?? '',
                'type' => $type,
            ];
        }

        return (object) $groups;
    }

    private static function block(Collection $items, string $type, string $id, ?callable $extra = null): array
    {
        return $items->isEmpty() ? [] : [[
            'id' => 'group_'.$id,
            'headerGroup' => self::header($type),
            'options' => self::grouped($items, $type === 'service_group' ? 'group' : $type, $extra),
        ]];
    }

    private static function matchingGroups(Builder $items, string $relation, string $query): Collection
    {
        $pattern = "%{$query}%";
        $items->with($relation === 'group' ? 'group:id,name' : $relation);
        $byName = (clone $items)->where('name', 'like', $pattern)->get();
        $byGroup = $items->whereHas($relation, fn ($groups) => $groups->where('name', 'like', $pattern))->get();

        return $byName->merge($byGroup);
    }

    public static function searchCustomers(string $query): array
    {
        $customers = Customer::select('id', 'name', 'group_id')->limit(50);
        $matches = self::matchingGroups($customers, 'group', $query);

        return self::block($matches, 'customer', 'customers', fn (Customer $customer) => [
            'raw_data' => $customer->toArray(),
        ]);
    }

    public static function searchProducts(string $query, ?callable $extra = null): array
    {
        $pattern = "%{$query}%";
        $products = Product::with('productGroup')
            ->where(fn ($items) => $items->where('name', 'like', $pattern)
                ->orWhereHas('productGroup', fn ($groups) => $groups->where('name', 'like', $pattern)))
            ->orderBy('name')->limit(30)->get();

        return self::block($products, 'product', 'products', $extra);
    }

    public static function searchProductsAndServices(string $query): array
    {
        $products = Product::select('id', 'name', 'group')->limit(30);
        $services = Service::select('id', 'name', 'group')->limit(30);
        $raw = fn ($item) => ['raw_data' => $item->toArray()];

        return [
            ...self::block(self::matchingGroups($products, 'productGroup', $query), 'product', 'products', $raw),
            ...self::block(self::matchingGroups($services, 'serviceGroup', $query), 'service', 'services', $raw),
        ];
    }

    public static function searchBanks(string $query): array
    {
        $banks = Bank::where('name', 'like', "%{$query}%")->limit(20)->get(['id', 'name']);

        return self::block($banks, 'bank', 'banks');
    }

    public static function searchProductGroups(string $query): array
    {
        $groups = ProductGroup::where('name', 'like', "%{$query}%")->limit(20)->get(['id', 'name']);

        return self::block($groups, 'group', 'product_groups', fn ($group) => ['raw_data' => $group->toArray()]);
    }

    public static function searchServiceGroups(string $query): array
    {
        $groups = ServiceGroup::where('name', 'like', "%{$query}%")->limit(20)->get(['id', 'name']);

        return self::block($groups, 'service_group', 'service_groups', fn ($group) => ['raw_data' => $group->toArray()]);
    }

    public static function searchEmployees(string $query): array
    {
        $employees = Employee::where('is_active', true)
            ->where(fn ($employees) => $employees->where('first_name', 'like', "%{$query}%")
                ->orWhere('last_name', 'like', "%{$query}%"))
            ->orderBy('first_name')->limit(30)->get();

        return self::block($employees, 'employee', 'employees', fn (Employee $employee) => [
            'text' => trim($employee->first_name.' '.$employee->last_name),
        ]);
    }

    public static function searchInvoices(string $query, ?InvoiceType $type = null): array
    {
        $invoices = Invoice::where(function ($items) use ($query, $type) {
            $items->where('number', 'like', "%{$query}%");
            if ($type !== null) {
                $items->orWhere('title', 'like', "%{$query}%");
            }
        });

        if ($type !== null) {
            $baseType = match ($type) {
                InvoiceType::RETURN_BUY => InvoiceType::BUY,
                InvoiceType::RETURN_SELL => InvoiceType::SELL,
                default => $type,
            };
            $invoices->where('status', InvoiceStatus::APPROVED)->where('invoice_type', $baseType);
        }

        $matches = $invoices->limit(20)->get(['id', 'number', 'title', 'customer_id']);

        return self::block($matches, 'invoice', 'invoices', fn (Invoice $invoice) => $type ? [
            'text' => trim(($invoice->title ?? '').' - '.$invoice->number, ' -'),
            'title' => $invoice->title,
            'number' => $invoice->number,
            'customer_id' => $invoice->customer_id,
        ] : ['text' => (string) $invoice->number]);
    }
}

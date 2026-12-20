<?php

namespace App\Services;

use App\Enums\AncillaryCostType;
use App\Enums\BankAccountType;
use App\Enums\ChequeType;
use App\Enums\CustomerType;
use App\Enums\EmployeeDutyStatus;
use App\Enums\EmployeeEducationLevel;
use App\Enums\EmployeeEmploymentType;
use App\Enums\EmployeeGender;
use App\Enums\EmployeeInsuranceType;
use App\Enums\EmployeeMaritalStatus;
use App\Enums\EmployeeNationality;
use App\Enums\FiscalYearSection;
use App\Enums\InventoryAdjustmentReason;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentStatus;
use App\Enums\PayrollElementCalcType;
use App\Enums\PayrollElementCategory;
use App\Enums\PayrollElementSystemCode;
use App\Enums\PayrollStatus;
use App\Enums\PersonnelRequestStatus;
use App\Enums\PersonnelRequestType;
use App\Enums\SubjectType;
use App\Enums\ThursdayStatus;
use App\Extensions\Events\FiscalYearCopied;
use App\Models\AncillaryCost;
use App\Models\AncillaryCostItem;
use App\Models\AttendanceLog;
use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\Cheque;
use App\Models\Chequebook;
use App\Models\ChequeHistory;
use App\Models\Comment;
use App\Models\Company;
use App\Models\Config;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\DecreeBenefit;
use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\InventoryAdjustment;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MonthlyAttendance;
use App\Models\MonthlyBudget;
use App\Models\OrganizationUnit;
use App\Models\OrgChart;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\PayrollElement;
use App\Models\PayrollItem;
use App\Models\PayrollStatusHistory;
use App\Models\PersonnelRequest;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\ProductWebsite;
use App\Models\PublicHoliday;
use App\Models\SalaryDecree;
use App\Models\Scopes\FiscalYearScope;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Models\Subject;
use App\Models\TaxSlab;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseProductStock;
use App\Models\WarehouseTransfer;
use App\Models\WorkShift;
use App\Models\WorkSite;
use App\Models\WorkSiteContract;
use Cookie;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use Throwable;

class FiscalYearService
{
    /**
     * Get available sections for copying/exporting with translations.
     */
    public static function getAvailableSections(): array
    {
        return FiscalYearSection::cli();
    }

    public static function getUiSections(): array
    {
        return FiscalYearSection::ui();
    }

    /**
     * Filter an array of section keys to include only valid ones.
     */
    protected static function filterValidSections(array $sections): array
    {
        return array_filter($sections, function ($section) {
            return FiscalYearSection::tryFrom($section) !== null;
        });
    }

    /**
     * Create a new fiscal year with data copied directly from an existing one in the database.
     *
     * @param  array  $newFiscalYearData  Data for the new FiscalYear record.
     * @param  int  $sourceYearId  The source fiscal year (FiscalYear) ID.
     * @param  array  $sectionsToCopy  Sections to copy from source.
     *
     * @throws Exception
     */
    public static function createWithCopiedData(array $newFiscalYearData, int $sourceYearId, array $sectionsToCopy): FiscalYear
    {
        $sectionsToCopy = self::filterValidSections($sectionsToCopy);

        $sourceData = self::fetchSourceData($sourceYearId, $sectionsToCopy);

        return self::importData($sourceData, $newFiscalYearData);
    }

    /**
     * Export data from a specific fiscal year.
     *
     * @param  int  $sourceYearId  The fiscal year ID to export.
     * @param  array|null  $sectionsToExport  Specific sections to export (null for all available).
     * @return array Data structure ready for JSON encoding.
     */
    public static function exportData(int $sourceYearId, ?array $sectionsToExport = null): array
    {
        $sectionsToExport = $sectionsToExport === null ? array_keys(self::getAvailableSections()) : self::filterValidSections($sectionsToExport);

        $exportData = self::fetchSourceData($sourceYearId, $sectionsToExport);

        $sourceFiscalYear = FiscalYear::find($sourceYearId);
        $exportData['meta'] = [
            'source_fiscal_year_id' => $sourceYearId,
            'source_fiscal_year_name' => $sourceFiscalYear->company?->name,
            'exported_at' => now()->toIso8601String(),
            'sections_exported' => $sectionsToExport,
        ];

        return $exportData;
    }

    /**
     * Calculate the total disk size (in bytes) of all document files for a specific fiscal year.
     *
     * @param  int  $fiscalYearId  The unique identifier of the fiscal year.
     * @return int The total size of all existing document files in bytes.
     */
    public static function documentFilesSizeBytes(int $fiscalYearId): int
    {
        $disk = Storage::disk('public');
        $totalBytes = 0;

        foreach (self::getFiscalYearDocumentFiles($fiscalYearId) as $docFile) {
            $path = self::normalizeFilePath($docFile->path);

            if ($disk->exists($path)) {
                // Base64 inflates by 4/3, ZIP deflate compresses
                // Base64 text back by ~15–20%, so net ZIP growth ≈ raw file size.
                $totalBytes += $disk->size($path);
            }
        }

        return $totalBytes;
    }

    /**
     * Embed each document file's content as Base64 directly into the export data array.
     *
     * @param  array  $exportData  Export data array, modified in place.
     */
    public static function documentFilesInBase64(array &$exportData): void
    {
        if (empty($exportData['document_files'])) {
            return;
        }

        $disk = Storage::disk('public');
        $chunkSize = 57 * 1024; // 58,368 bytes — divisible by 3 for clean base64 blocks

        foreach ($exportData['document_files'] as &$docFileData) {
            $path = self::normalizeFilePath($docFileData['path'] ?? '');

            if (! $disk->exists($path)) {
                continue;
            }

            $stream = $disk->readStream($path);
            if (! is_resource($stream)) {
                continue;
            }

            $hash = hash_init('sha256');
            $base64Parts = [];

            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, $chunkSize);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    hash_update($hash, $chunk);
                    $base64Parts[] = base64_encode($chunk);
                }
            } finally {
                fclose($stream);
            }

            $docFileData['document_file'] = [
                'name' => basename($path),
                'mime' => $disk->mimeType($path) ?: 'application/octet-stream',
                'extension' => pathinfo($path, PATHINFO_EXTENSION),
                'size' => $disk->size($path),
                'sha256' => hash_final($hash),
                'content' => implode('', $base64Parts),
            ];
        }

        unset($docFileData);
    }

    /**
     * Fetch all document files for a specific fiscal year in a memory-efficient manner.
     *
     * @param  int  $fiscalYearId  The ID of the fiscal year to retrieve files for.
     * @return LazyCollection<DocumentFile>
     */
    private static function getFiscalYearDocumentFiles(int $fiscalYearId): LazyCollection
    {
        $documentIdsSubquery = Document::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $fiscalYearId)->select('id');

        return DocumentFile::whereIn('document_id', $documentIdsSubquery)->cursor();
    }

    /**
     * Normalize a file path for disk operations.
     *
     * @param  string  $path  The raw file path.
     * @return string The normalized path.
     */
    private static function normalizeFilePath(string $path): string
    {
        return str_starts_with($path, 'storage/') ? substr($path, 8) : $path;
    }

    /**
     * Import data from an array (e.g., decoded JSON) into a new fiscal year.
     *
     * @param  array  $importData  Data structure (from exportData or similar).
     * @param  array  $newFiscalYearData  Data for the new FiscalYear record.
     * @return FiscalYear The newly created FiscalYear.
     *
     * @throws Exception
     */
    public static function importData(array $importData, array $newFiscalYearData): FiscalYear
    {
        self::validateInventoryLossPostings($importData);

        $sectionsToImport = array_intersect(
            array_keys(self::getAvailableSections()),
            array_keys($importData)
        );

        return DB::transaction(function () use ($importData, $newFiscalYearData, $sectionsToImport) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('SET FOREIGN_KEY_CHECKS=0;');
            }
            Model::unguard();

            if (isset($newFiscalYearData['company_id'])) {
                $companyId = $newFiscalYearData['company_id'];
                $year = $newFiscalYearData['year'];
            } else {
                $companyId = Company::create(['name' => $newFiscalYearData['name']])->id;
                $year = $newFiscalYearData['fiscal_year'];
            }

            $newFiscalYear = FiscalYear::create(['company_id' => $companyId, 'year' => $year]);
            $newFiscalYear->users()->attach(Auth::id());
            $targetYearId = $newFiscalYear->id;

            $originalfiscalYearId = getActiveFiscalYear();
            Cookie::expire('active-fiscal-year-id');
            Cookie::queue('active-fiscal-year-id', $targetYearId);

            $idMappings = [];

            try {
                // --- Import Process (Order Matters!) ---
                if (in_array('subjects', $sectionsToImport) && isset($importData['subjects'])) {
                    $idMappings['subjects'] = self::_importSubjects($importData['subjects'], $targetYearId);
                }
                if (! empty($importData['monthly_budgets'])) {
                    $subjectMapping = $idMappings['subjects'] ?? [];

                    if (empty($subjectMapping)) {
                        Log::warning('Skipping monthly budgets import due to missing subject mapping.', ['target_year_id' => $targetYearId]);
                    } else {
                        self::_importMonthlyBudgets($importData['monthly_budgets'], $targetYearId, $subjectMapping);
                    }
                }
                if (in_array('configs', $sectionsToImport) && isset($importData['configs'])) {
                    $subjectMapping = $idMappings['subjects'] ?? [];

                    if (empty($subjectMapping)) {
                        Log::warning('Skipping configs import due to missing subject mapping.', ['target_year_id' => $targetYearId]);
                    } else {
                        self::_importConfigs($importData['configs'], $targetYearId, $subjectMapping);
                    }
                }
                if (in_array('banks', $sectionsToImport)) {
                    if (isset($importData['banks'])) {
                        $idMappings['banks'] = self::_importBanks($importData['banks'], $targetYearId);
                    }

                    if (isset($importData['bank_accounts'])) {
                        $bankMapping = $idMappings['banks'] ?? [];
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($bankMapping) || empty($subjectMapping)) {
                            Log::warning('Skipping customers import due to missing bank or subject mapping.', [
                                'target_year_id' => $targetYearId,
                                'has_bank_mapping' => ! empty($bankMapping),
                                'has_subject_mapping' => ! empty($subjectMapping),
                            ]);
                        } else {
                            $idMappings['bank_accounts'] = self::_importBankAccounts($importData['bank_accounts'], $targetYearId, $bankMapping, $subjectMapping);
                        }
                    }
                }
                if (in_array('customers', $sectionsToImport)) {
                    if (isset($importData['customer_groups'])) {
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($subjectMapping)) {
                            Log::warning('Skipping customer groups import due to missing subject mapping.', ['target_year_id' => $targetYearId]);
                        } else {
                            $idMappings['customer_groups'] = self::_importCustomerGroups($importData['customer_groups'], $targetYearId, $subjectMapping);
                        }
                    }

                    if (isset($importData['customers'])) {
                        $groupMapping = $idMappings['customer_groups'] ?? [];
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($groupMapping) || empty($subjectMapping)) {
                            Log::warning('Skipping customers import due to missing group or subject mapping.', [
                                'target_year_id' => $targetYearId,
                                'has_group_mapping' => ! empty($groupMapping),
                                'has_subject_mapping' => ! empty($subjectMapping),
                            ]);
                        } else {
                            $idMappings['customers'] = self::_importCustomers($importData['customers'], $targetYearId, $groupMapping, $subjectMapping);
                        }
                    }

                    if (isset($importData['comments'])) {
                        $customerMapping = $idMappings['customers'] ?? [];

                        if (empty($customerMapping)) {
                            Log::warning('Skipping comments import due to missing customer mapping.', ['target_year_id' => $targetYearId]);
                        } else {
                            self::_importComments($importData['comments'], $customerMapping);
                        }
                    }
                }
                if ((in_array('warehouses', $sectionsToImport) || in_array('products', $sectionsToImport)) && isset($importData['warehouses'])) {
                    $idMappings['warehouses'] = self::_importWarehouses($importData['warehouses'], $targetYearId);
                }
                if (in_array('products', $sectionsToImport)) {
                    if (isset($importData['product_groups'])) {
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($subjectMapping)) {
                            Log::warning('Skipping product groups import due to missing subject mapping.', ['target_year_id' => $targetYearId]);
                        } else {
                            $idMappings['product_groups'] = self::_importProductGroups($importData['product_groups'], $targetYearId, $subjectMapping);
                        }
                    }

                    if (isset($importData['products'])) {
                        $groupMapping = $idMappings['product_groups'] ?? [];
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($groupMapping) || empty($subjectMapping)) {
                            Log::warning('Skipping products import due to missing group or subject mapping.', [
                                'target_year_id' => $targetYearId,
                                'has_group_mapping' => ! empty($groupMapping),
                                'has_subject_mapping' => ! empty($subjectMapping),
                            ]);
                        } else {
                            $idMappings['products'] = self::_importProducts($importData['products'], $targetYearId, $groupMapping, $subjectMapping, $idMappings['warehouses'] ?? []);
                        }
                    }

                    if (isset($importData['product_websites'])) {
                        $productMapping = $idMappings['products'] ?? [];

                        if (empty($productMapping)) {
                            Log::warning('Skipping product websites import due to missing product mapping.', ['target_year_id' => $targetYearId]);
                        } else {
                            self::_importProductWebsites($importData['product_websites'], $productMapping);
                        }
                    }
                }
                if (in_array('products', $sectionsToImport)) {
                    if (isset($importData['warehouse_product_stocks'])) {
                        self::_importWarehouseProductStocks(
                            $importData['warehouse_product_stocks'],
                            $idMappings['warehouses'] ?? [],
                            $idMappings['products'] ?? []
                        );
                    }

                    if (isset($importData['warehouse_transfers'])) {
                        $idMappings['warehouse_transfers'] = self::_importWarehouseTransfers(
                            $importData['warehouse_transfers'],
                            $idMappings['warehouses'] ?? [],
                            $idMappings['products'] ?? [],
                            $targetYearId
                        );
                    }
                }
                if (in_array('services', $sectionsToImport)) {
                    if (isset($importData['service_groups'])) {
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($subjectMapping)) {
                            Log::warning('Skipping service groups import due to missing subject mapping.', ['target_year_id' => $targetYearId]);
                        } else {
                            $idMappings['service_groups'] = self::_importServiceGroups($importData['service_groups'], $targetYearId, $subjectMapping);
                        }
                    }

                    if (isset($importData['services'])) {
                        $groupMapping = $idMappings['service_groups'] ?? [];
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (empty($groupMapping) || empty($subjectMapping)) {
                            Log::warning('Skipping services import due to missing group or subject mapping.', [
                                'target_year_id' => $targetYearId,
                                'has_group_mapping' => ! empty($groupMapping),
                                'has_subject_mapping' => ! empty($subjectMapping),
                            ]);
                        } else {
                            $idMappings['services'] = self::_importServices($importData['services'], $targetYearId, $groupMapping, $subjectMapping);
                        }
                    }
                }
                if (in_array('documents', $sectionsToImport)) {
                    if (isset($importData['documents'])) {
                        $idMappings['documents'] = self::_importDocuments($importData['documents'], $targetYearId);
                    }
                    if (isset($importData['transactions'])) {
                        $documentMapping = $idMappings['documents'] ?? [];
                        $subjectMapping = $idMappings['subjects'] ?? [];

                        if (! empty($documentMapping) && ! empty($subjectMapping)) {
                            $idMappings['transactions'] = self::_importTransactions($importData['transactions'], $targetYearId, $documentMapping, $subjectMapping);
                        } else {
                            Log::warning('Skipping transactions import due to missing document or subject mappings.', [
                                'target_year_id' => $targetYearId,
                                'has_document_mapping' => ! empty($documentMapping),
                                'has_subject_mapping' => ! empty($subjectMapping),
                            ]);
                        }
                    }
                }
                if (in_array('products', $sectionsToImport) && ! empty($importData['inventory-adjustments'])) {
                    self::_importInventoryAdjustments($importData['inventory-adjustments'], $importData['documents'] ?? [], $idMappings, $targetYearId);
                }
                if (in_array('products', $sectionsToImport)) {
                    WarehouseTransfer::withoutGlobalScopes()->where('fiscal_year_id', $targetYearId)
                        ->whereDoesntHave('inventoryAdjustment', fn ($query) => $query->withoutGlobalScopes())
                        ->eachById(fn (WarehouseTransfer $transfer) => InventoryAdjustmentService::recordWarehouseTransfer($transfer, InventoryAdjustmentReason::DEFECTIVE));
                }
                if (in_array('document_files', $sectionsToImport)) {
                    if (isset($importData['document_files'])) {
                        $documentMapping = $idMappings['documents'] ?? [];

                        if (empty($documentMapping)) {
                            Log::warning('Skipping document files import due to missing document mapping.', ['target_year_id' => $targetYearId]);
                        } else {
                            self::_importDocumentFiles($importData['document_files'], $targetYearId, $documentMapping);
                        }
                    }
                }
                if (in_array('cheques', $sectionsToImport)) {
                    if (isset($importData['chequebooks'])) {
                        $bankAccountMapping = $idMappings['bank_accounts'] ?? [];
                        $idMappings['chequebooks'] = self::_importChequebooks($importData['chequebooks'], $targetYearId, $bankAccountMapping);
                    }

                    if (isset($importData['cheques'])) {
                        $customerMapping = $idMappings['customers'] ?? [];
                        $bankAccountMapping = $idMappings['bank_accounts'] ?? [];
                        $chequebookMapping = $idMappings['chequebooks'] ?? [];
                        $idMappings['cheques'] = self::_importCheques($importData['cheques'], $targetYearId, $customerMapping, $bankAccountMapping, $chequebookMapping);

                        $documentMapping = $idMappings['documents'] ?? [];
                        self::_syncChequeDocuments($importData['documents'], $documentMapping, $idMappings['cheques']);
                    }
                }
                if (in_array('invoices', $sectionsToImport)) {
                    $customerMapping = $idMappings['customers'] ?? [];
                    $documentMapping = $idMappings['documents'] ?? [];
                    $productMapping = $idMappings['products'] ?? [];
                    $serviceMapping = $idMappings['services'] ?? [];
                    $warehouseMapping = $idMappings['warehouses'] ?? [];

                    if (isset($importData['invoices'])) {
                        $idMappings['invoices'] = self::_importInvoices($importData['invoices'], $targetYearId, $documentMapping, $customerMapping, $warehouseMapping);
                    }

                    if (isset($importData['invoice_items'])) {
                        if (! empty($idMappings['invoices']) && ! (empty($productMapping) && empty($serviceMapping))) {
                            self::_importInvoiceItems($importData['invoice_items'], $idMappings['invoices'], $productMapping, $serviceMapping, $warehouseMapping);
                        } else {
                            Log::warning('Skipping invoice item import due to missing invoice or product or service mappings.', [
                                'target_year_id' => $targetYearId,
                                'has_invoice_mapping' => ! empty($idMappings['invoices']),
                                'has_product_mapping' => ! empty($productMapping),
                                'has_service_mapping' => ! empty($serviceMapping),
                            ]);
                        }
                    }

                    if (isset($importData['ancillary_costs'])) {
                        if (! empty($idMappings['invoices']) && ! empty($customerMapping)) {
                            $idMappings['ancillary_costs'] = self::_importAncillaryCosts($importData['ancillary_costs'], $targetYearId, $idMappings['invoices'], $customerMapping, $documentMapping);
                        } else {
                            Log::warning('Skipping ancillary cost import due to missing invoice or customer mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_invoice_mapping' => ! empty($idMappings['invoices']),
                                    'has_customer_mapping' => ! empty($customerMapping),
                                ]);
                        }
                    }

                    if (isset($importData['ancillary_cost_items'])) {
                        if (! empty($idMappings['ancillary_costs']) && ! empty($productMapping)) {
                            self::_importAncillaryCostItems($importData['ancillary_cost_items'], $idMappings['ancillary_costs'], $productMapping);
                        } else {
                            Log::warning('Skipping ancillary cost item import due to missing ancillary cost or product mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_ancillary_costs_mapping' => ! empty($idMappings['ancillary_costs']),
                                    'has_product_mapping' => ! empty($productMapping),
                                ]);
                        }
                    }

                }
                if (isset($importData['payments']) && (in_array('invoices', $sectionsToImport) || in_array('cheques', $sectionsToImport))) {
                    $idMappings['payments'] = self::_importPayments(
                        $importData['payments'],
                        $idMappings['invoices'] ?? [],
                        $idMappings['customers'] ?? [],
                        $idMappings['documents'] ?? [],
                        $idMappings['subjects'] ?? [],
                        $idMappings['cheques'] ?? [],
                    );
                }
                if (in_array('cheques', $sectionsToImport) && isset($importData['cheque_histories'])) {
                    self::_importChequeHistories(
                        $importData['cheque_histories'],
                        $targetYearId,
                        $idMappings['cheques'] ?? [],
                        $idMappings['documents'] ?? [],
                        $idMappings['payments'] ?? [],
                    );
                }
                if (in_array('tax_slabs', $sectionsToImport) && isset($importData['tax_slabs'])) {
                    self::_importTaxSlabs($importData['tax_slabs'], $targetYearId);
                }
                if (in_array('public_holidays', $sectionsToImport) && isset($importData['public_holidays'])) {
                    self::_importPublicHolidays($importData['public_holidays'], $targetYearId);
                }
                if (in_array('employees', $sectionsToImport)) {
                    if (isset($importData['org_charts'])) {
                        $idMappings['org_charts'] = self::_importOrgCharts($importData['org_charts'], $targetYearId);
                    }
                    if (isset($importData['work_sites'])) {
                        $idMappings['work_sites'] = self::_importWorkSites($importData['work_sites'], $targetYearId);
                    }
                    if (isset($importData['work_site_contracts'])) {
                        $workSiteMapping = $idMappings['work_sites'] ?? [];
                        if (! empty($workSiteMapping)) {
                            $idMappings['work_site_contracts'] = self::_importWorkSiteContracts($importData['work_site_contracts'], $workSiteMapping);
                        } else {
                            Log::warning('Skipping work site contract import due to missing work site mapping.', ['target_year_id' => $targetYearId]);
                        }
                    }
                    if (isset($importData['work_shifts'])) {
                        $idMappings['work_shifts'] = self::_importWorkShifts($importData['work_shifts'], $targetYearId);
                    }
                    if (isset($importData['organization_units'])) {
                        $idMappings['organization_units'] = self::_importOrganizationUnits($importData['organization_units'], $targetYearId);
                    }
                    if (isset($importData['employees'])) {
                        $orgChartMapping = $idMappings['org_charts'] ?? [];
                        $workSiteMapping = $idMappings['work_sites'] ?? [];
                        $workShiftMapping = $idMappings['work_shifts'] ?? [];
                        $work_site_contracts = $idMappings['work_site_contracts'] ?? [];
                        $organizationUnitMapping = $idMappings['organization_units'] ?? [];

                        if (! empty($workSiteMapping) && ! empty($workShiftMapping)) {
                            $idMappings['employees'] = self::_importEmployees($importData['employees'], $targetYearId, $orgChartMapping, $workSiteMapping, $workShiftMapping, $work_site_contracts, $organizationUnitMapping);
                        } else {
                            Log::warning('Skipping employee import due to missing work site or work shift mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_work_site_mapping' => ! empty($workSiteMapping),
                                    'has_work_shift_mapping' => ! empty($workShiftMapping),
                                ]);
                        }
                    }
                }
                if (in_array('payrolls', $sectionsToImport)) {
                    if (isset($importData['salary_decrees'])) {
                        $employeeMapping = $idMappings['employees'] ?? [];
                        if (! empty($employeeMapping)) {
                            $idMappings['salary_decrees'] = self::_importSalaryDecrees($importData['salary_decrees'], $targetYearId, $employeeMapping);
                        } else {
                            Log::warning('Skipping salary decree import due to missing employee mapping.', ['target_year_id' => $targetYearId]);
                        }
                    }
                    if (isset($importData['monthly_attendances'])) {
                        $employeeMapping = $idMappings['employees'] ?? [];
                        if (! empty($employeeMapping)) {
                            $idMappings['monthly_attendances'] = self::_importMonthlyAttendances($importData['monthly_attendances'], $targetYearId, $employeeMapping);
                        } else {
                            Log::warning('Skipping monthly attendance import due to missing employee mapping.', ['target_year_id' => $targetYearId]);
                        }
                    }
                    if (isset($importData['attendance_logs'])) {
                        $monthlyAttendanceMapping = $idMappings['monthly_attendances'] ?? [];
                        $employeeMapping = $idMappings['employees'] ?? [];
                        if (! empty($monthlyAttendanceMapping) && ! empty($employeeMapping)) {
                            $idMappings['attendance_logs'] = self::_importAttendanceLogs($importData['attendance_logs'], $targetYearId, $monthlyAttendanceMapping, $employeeMapping);
                        } else {
                            Log::warning('Skipping attendance log import due to missing monthly attendance or employee mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_monthly_attendance_mapping' => ! empty($monthlyAttendanceMapping),
                                    'has_employee_mapping' => ! empty($employeeMapping),
                                ]);
                        }
                    }
                    if (isset($importData['payrolls'])) {
                        $salaryDecreeMapping = $idMappings['salary_decrees'] ?? [];
                        $employeeMapping = $idMappings['employees'] ?? [];
                        $monthlyAttendanceMapping = $idMappings['monthly_attendances'] ?? [];

                        if (! empty($salaryDecreeMapping) && ! empty($employeeMapping) && ! empty($monthlyAttendanceMapping)) {
                            $idMappings['payrolls'] = self::_importPayrolls($importData['payrolls'], $targetYearId, $salaryDecreeMapping, $employeeMapping, $monthlyAttendanceMapping);
                        } else {
                            Log::warning('Skipping payroll import due to missing salary decree or employee or monthly attendance mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_salary_decree_mapping' => ! empty($salaryDecreeMapping),
                                    'has_employee_mapping' => ! empty($employeeMapping),
                                    'has_monthly_attendance_mapping' => ! empty($monthlyAttendanceMapping),
                                ]);
                        }
                    }
                    if (isset($importData['payroll_elements'])) {
                        $idMappings['payroll_elements'] = self::_importPayrollElements($importData['payroll_elements'], $targetYearId);
                    }
                    if (isset($importData['payroll_items'])) {
                        $payrollMapping = $idMappings['payrolls'] ?? [];
                        $payrollElementMapping = $idMappings['payroll_elements'] ?? [];

                        if (! empty($payrollMapping) && ! empty($payrollElementMapping)) {
                            $idMappings['payroll_items'] = self::_importPayrollItems($importData['payroll_items'], $payrollMapping, $payrollElementMapping);
                        } else {
                            Log::warning('Skipping payroll item import due to missing payroll or payroll element mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_payroll_mapping' => ! empty($payrollMapping),
                                    'has_payroll_element_mapping' => ! empty($payrollElementMapping),
                                ]);
                        }
                    }
                    if (isset($importData['decree_benefits'])) {
                        $salaryDecreeMapping = $idMappings['salary_decrees'] ?? [];
                        $payrollElementMapping = $idMappings['payroll_elements'] ?? [];

                        if (! empty($salaryDecreeMapping) && ! empty($payrollElementMapping)) {
                            $idMappings['decree_benefits'] = self::_importDecreeBenefits($importData['decree_benefits'], $salaryDecreeMapping, $payrollElementMapping);
                        } else {
                            Log::warning('Skipping decree benefit import due to missing salary decree or payroll element mapping.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_salary_decree_mapping' => ! empty($salaryDecreeMapping),
                                    'has_payroll_element_mapping' => ! empty($payrollElementMapping),
                                ]);
                        }
                    }
                    if (isset($importData['personnel_requests'])) {
                        $employeeMapping = $idMappings['employees'] ?? [];
                        $payrollMapping = $idMappings['payrolls'] ?? [];

                        if (! empty($employeeMapping) && ! empty($payrollMapping)) {
                            $idMappings['personnel_requests'] = self::_importPersonnelRequests($importData['personnel_requests'], $targetYearId, $employeeMapping, $payrollMapping);
                        } else {
                            Log::warning('Skipping personnel request import due to missing employee or payroll mappings.',
                                [
                                    'target_year_id' => $targetYearId,
                                    'has_employee_mapping' => ! empty($employeeMapping),
                                    'has_payroll_mapping' => ! empty($payrollMapping),
                                ]);
                        }
                    }
                    if (isset($importData['payroll_status_histories'])) {
                        $payrollMapping = $idMappings['payrolls'] ?? [];

                        if (! empty($payrollMapping)) {
                            self::_importPayrollStatusHistories($importData['payroll_status_histories'], $payrollMapping);
                        } else {
                            Log::warning('Skipping payroll status history import due to missing payroll mapping.', ['target_year_id' => $targetYearId]);
                        }
                    }
                }

                return $newFiscalYear;
            } catch (Throwable $e) {
                Log::error('Fiscal Year Import Failed: '.$e->getMessage(), [
                    'exception' => $e,
                    'new_fiscal_year_data' => $newFiscalYearData,
                    'import_data_keys' => array_keys($importData),
                ]);

                if ($e instanceof ValidationException) {
                    throw $e;
                }

                throw ValidationException::withMessages([
                    'import' => [__('Fiscal year import failed: :error', ['error' => $e->getMessage()])],
                ]);
            } finally {
                Cookie::expire('active-fiscal-year-id');
                Cookie::queue('active-fiscal-year-id', $originalfiscalYearId);
                if (DB::getDriverName() === 'mysql') {
                    DB::statement('SET FOREIGN_KEY_CHECKS=1;');
                }
                Model::reguard();
            }
        });
    }

    /**
     * Fetch data for specified sections from the source fiscal year.
     *
     * @return array<string, array>
     */
    protected static function fetchSourceData(int $sourceYearId, array $sections): array
    {
        $sourceData = [];

        if (in_array('subjects', $sections)) {
            $sourceData['subjects'] = Subject::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->orderBy('parent_id') // Ensure parents likely come before children
                ->get()->toArray();

            $sourceData['monthly_budgets'] = MonthlyBudget::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('configs', $sections)) {
            $sourceData['configs'] = Config::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('banks', $sections)) {
            $sourceData['banks'] = Bank::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['bank_accounts'] = BankAccount::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('customers', $sections)) {
            $sourceData['customer_groups'] = CustomerGroup::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['customers'] = Customer::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->orderBy('introducer_id') // Ensure introducer likely come before its introduced customers
                ->get()->toArray();

            $customerIds = collect($sourceData['customers'])->pluck('id')->toArray();
            $sourceData['comments'] = ! empty($customerIds) ? Comment::whereIn('customer_id', $customerIds)->get()->toArray() : [];
        }
        if (in_array('products', $sections)) {
            $sourceData['warehouses'] = Warehouse::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['product_groups'] = ProductGroup::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['products'] = Product::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $productIds = collect($sourceData['products'])->pluck('id')->toArray();
            $sourceData['product_websites'] = ProductWebsite::whereIn('product_id', $productIds)->get()->toArray();

            $warehouseIds = collect($sourceData['warehouses'])->pluck('id')->toArray();
            $sourceData['warehouse_product_stocks'] = ! empty($warehouseIds)
                ? WarehouseProductStock::whereIn('warehouse_id', $warehouseIds)->whereIn('product_id', $productIds)->get()->toArray()
                : [];
            $sourceData['warehouse_transfers'] = ! empty($warehouseIds)
                ? WarehouseTransfer::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $sourceYearId)->whereIn('product_id', $productIds)->get()->toArray()
                : [];
            $sourceData['inventory-adjustments'] = InventoryAdjustment::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)->whereIn('product_id', $productIds)
                ->with(['invoice' => fn ($query) => $query->withoutGlobalScope(FiscalYearScope::class)
                    ->select('id', 'number', 'status', 'date', 'description')
                    ->withCasts(['date' => 'date:Y-m-d'])
                    ->with('items:id,invoice_id,itemable_id,description,unit_price')])
                ->orderBy('id')->get()->makeHidden(['attachment_path', 'attachment_name', 'invoice_id'])->toArray();
        }
        if (in_array('warehouses', $sections) && ! in_array('products', $sections)) {
            $sourceData['warehouses'] = Warehouse::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('services', $sections)) {
            $sourceData['service_groups'] = ServiceGroup::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['services'] = Service::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('documents', $sections)) {
            $sourceData['documents'] = Document::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $documentIds = collect($sourceData['documents'])->pluck('id')->toArray();
            $sourceData['transactions'] = ! empty($documentIds) ? Transaction::whereIn('document_id', $documentIds)->get()->toArray() : [];

            $sourceData['document_files'] = ! empty($documentIds) ? DocumentFile::whereIn('document_id', $documentIds)->get()->toArray() : [];
        }
        if (in_array('document_files', $sections) && ! isset($sourceData['document_files'])) {
            $documentIdsSubquery = Document::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->select('id');

            $sourceData['document_files'] = DocumentFile::whereIn('document_id', $documentIdsSubquery)->get()->toArray();
        }
        if (in_array('invoices', $sections)) {
            $sourceData['invoices'] = Invoice::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->where('invoice_type', '!=', InvoiceType::INVENTORY_ADJUSTMENT)
                ->get()->toArray();

            $invoiceIds = collect($sourceData['invoices'])->pluck('id')->toArray();
            $sourceData['invoice_items'] = ! empty($invoiceIds) ? InvoiceItem::whereIn('invoice_id', $invoiceIds)->get()->toArray() : [];

            $sourceData['ancillary_costs'] = AncillaryCost::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $ancillaryCostIds = collect($sourceData['ancillary_costs'])->pluck('id')->toArray();
            $sourceData['ancillary_cost_items'] = ! empty($ancillaryCostIds) ? AncillaryCostItem::whereIn('ancillary_cost_id', $ancillaryCostIds)->get()->toArray() : [];

            $sourceData['payments'] = ! empty($invoiceIds) ? Payment::whereIn('invoice_id', $invoiceIds)->get()->toArray() : [];
        }
        if (in_array('cheques', $sections)) {
            $sourceData['chequebooks'] = Chequebook::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['cheques'] = Cheque::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $chequeIds = collect($sourceData['cheques'])->pluck('id')->toArray();
            $sourceData['cheque_histories'] = ! empty($chequeIds) ? ChequeHistory::whereIn('cheque_id', $chequeIds)->get()->toArray() : [];

            $invoicePayments = collect($sourceData['payments'] ?? []);
            $chequePayments = ! empty($chequeIds) ? Payment::whereIn('cheque_id', $chequeIds)->get() : collect();
            $sourceData['payments'] = $invoicePayments->concat($chequePayments)->unique('id')->values()->toArray();
        }
        if (in_array('employees', $sections)) {
            $sourceData['employees'] = Employee::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['org_charts'] = OrgChart::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['organization_units'] = OrganizationUnit::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->orderBy('parent_id')
                ->get()->toArray();

            $sourceData['work_sites'] = WorkSite::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $workSiteIds = collect($sourceData['work_sites'])->pluck('id')->toArray();
            $sourceData['work_site_contracts'] = ! empty($workSiteIds) ? WorkSiteContract::whereIn('work_site_id', $workSiteIds)->get()->toArray() : [];

            $sourceData['work_shifts'] = WorkShift::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('payrolls', $sections)) {
            $sourceData['salary_decrees'] = SalaryDecree::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['monthly_attendances'] = MonthlyAttendance::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['payrolls'] = Payroll::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['payroll_elements'] = PayrollElement::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $payrollIds = collect($sourceData['payrolls'])->pluck('id')->toArray();
            $elementIds = collect($sourceData['payroll_elements'])->pluck('id')->toArray();
            $sourceData['payroll_items'] = ! empty($payrollIds) && ! empty($elementIds) ?
                PayrollItem::whereIn('payroll_id', $payrollIds)->whereIn('element_id', $elementIds)->get()->toArray() : [];

            $sourceData['payroll_status_histories'] = ! empty($payrollIds)
                ? PayrollStatusHistory::whereIn('payroll_id', $payrollIds)->get()->toArray()
                : [];

            $salaryDecreeIds = collect($sourceData['salary_decrees'])->pluck('id')->toArray();
            $sourceData['decree_benefits'] = ! empty($salaryDecreeIds) && ! empty($elementIds) ?
                DecreeBenefit::whereIn('decree_id', $salaryDecreeIds)->whereIn('element_id', $elementIds)->get()->toArray() : [];

            $sourceData['attendance_logs'] = AttendanceLog::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();

            $sourceData['personnel_requests'] = PersonnelRequest::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('tax_slabs', $sections)) {
            $sourceData['tax_slabs'] = TaxSlab::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }
        if (in_array('public_holidays', $sections)) {
            $sourceData['public_holidays'] = PublicHoliday::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $sourceYearId)
                ->get()->toArray();
        }

        self::validateInventoryLossPostings($sourceData);

        return $sourceData;
    }

    private static function validateInventoryLossPostings(array $data): void
    {
        $losses = collect($data['inventory-adjustments'] ?? [])
            ->where('destination', InventoryAdjustmentReason::LOSS->value)->whereNotNull('approved_at')->keyBy('id');
        $documents = collect($data['documents'] ?? [])->where('documentable_type', InventoryAdjustment::class);
        if ($losses->isEmpty() && $documents->isEmpty()) {
            return;
        }

        $error = __('Include Subjects, Products, and Documents together to preserve approved inventory loss postings.');
        $fields = ['tables_to_copy' => $error];
        if (! isset($data['subjects'], $data['products'], $data['documents'])
            || $documents->contains(fn (array $document) => ! $losses->has($document['documentable_id']))) {
            throw ValidationException::withMessages($fields);
        }

        $subjectIds = collect($data['subjects'])->keyBy('id');
        $transactions = collect($data['transactions'] ?? [])->groupBy('document_id');
        $lossInvoices = $losses->groupBy(fn (array $loss) => isset($loss['invoice']['id'])
            ? 'invoice:'.$loss['invoice']['id']
            : 'adjustment:'.$loss['id']);
        $documentsByLoss = $documents->groupBy('documentable_id');

        foreach ($lossInvoices as $lines) {
            $postings = $lines->flatMap(fn (array $line) => $documentsByLoss->get($line['id'], []));
            if ($postings->count() !== 1) {
                throw ValidationException::withMessages($fields);
            }

            $entries = $transactions->get($postings->first()['id'], collect());
            if ($entries->count() < 2 * $lines->count()
                || $entries->contains(fn (array $entry) => ! $subjectIds->has($entry['subject_id']))) {
                throw ValidationException::withMessages($fields);
            }
        }
    }

    /**
     * Sync documents morph relation.
     *
     * @param  array  $mapping  Mapping old object ID to new object ID.
     * @param  string  $type  Type of related object: invoice or ancillaryCost.
     */
    protected static function _syncDocumentsRelation(array $mapping, string $type): void
    {
        foreach ($mapping as $id) {
            $model = match ($type) {
                'invoice' => Invoice::withoutGlobalScope(FiscalYearScope::class)->find($id),
                'ancillaryCost' => AncillaryCost::withoutGlobalScope(FiscalYearScope::class)->find($id),
            };
            if ($model?->document_id === null) {
                continue; // Not approved invoice or ancillary cost
            }
            $document = Document::withoutGlobalScope(FiscalYearScope::class)->find($model->document_id);
            if ($document === null) {
                continue;
            }
            if ($document->documentable_type !== $model->getMorphClass() || $document->documentable_id !== $id) {
                $document->documentable()->associate($model);
                if ($document->isDirty(['documentable_id', 'documentable_type'])) {
                    $document->save();
                }
            }
        }
    }

    /**
     * Import OrgCharts.
     *
     * @param  array  $orgChartsData  Array of orgCharts data from import.
     * @return array<int, int> Mapping of old OrgChart ID to new OrgChart ID.
     */
    protected static function _importOrgCharts(array $orgChartsData, int $targetYearId): array
    {
        $mapping = [];
        $orgChartsByOldParentId = collect($orgChartsData)->groupBy('parent_id');

        $rootOrgCharts = $orgChartsByOldParentId->get(null, collect())->merge($orgChartsByOldParentId->get(0, collect()));
        foreach ($rootOrgCharts as $orgChartData) {
            $newOrgChart = self::_createOrgChart($orgChartData, $targetYearId, $mapping);
            $mapping[$orgChartData['id']] = $newOrgChart->id;
            self::_processOrgChartChildren($orgChartData['id'], $orgChartsByOldParentId, $targetYearId, $mapping);
        }

        return $mapping;
    }

    protected static function _createOrgChart(array $orgChartData, int $targetYearId, array &$mapping): OrgChart
    {
        $newOrgChart = new OrgChart;
        $newOrgChart->fill(collect($orgChartData)->except(['id', 'parent_id', 'fiscal_year_id', '_lft', '_rgt'])->toArray());
        $newOrgChart->fiscal_year_id = $targetYearId;
        $newOrgChart->parent_id = ($orgChartData['parent_id'] == 0) ? null : $mapping[$orgChartData['parent_id']];
        $newOrgChart->save();

        return $newOrgChart;
    }

    protected static function _processOrgChartChildren($oldParentId, $orgChartsByOldParentId, int $targetYearId, array &$mapping): void
    {
        $children = $orgChartsByOldParentId->get($oldParentId, collect());
        foreach ($children as $childData) {
            if (! isset($mapping[$childData['id']])) {
                $newOrgChart = self::_createOrgChart($childData, $targetYearId, $mapping);
                $mapping[$childData['id']] = $newOrgChart->id;
                if ($orgChartsByOldParentId->has($childData['id'])) {
                    self::_processOrgChartChildren($childData['id'], $orgChartsByOldParentId, $targetYearId, $mapping);
                }
            }
        }
    }

    /**
     * Import OrganizationUnits, handling parent-child relationships and returning ID mapping.
     *
     * @param  array  $orgUnitsData  Array of organization unit data from import.
     * @return array<int, int> Mapping of old OrganizationUnit ID to new OrganizationUnit ID.
     */
    protected static function _importOrganizationUnits(array $orgUnitsData, int $targetYearId): array
    {
        $mapping = [];
        $orgUnitsByOldParentId = collect($orgUnitsData)->groupBy('parent_id');

        $rootOrgUnits = $orgUnitsByOldParentId->get(null, collect())->merge($orgUnitsByOldParentId->get(0, collect()));
        foreach ($rootOrgUnits as $orgUnitData) {
            $newOrgUnit = self::_createOrganizationUnit($orgUnitData, $targetYearId, $mapping);
            $mapping[$orgUnitData['id']] = $newOrgUnit->id;
            self::_processOrganizationUnitChildren($orgUnitData['id'], $orgUnitsByOldParentId, $targetYearId, $mapping);
        }

        return $mapping;
    }

    protected static function _createOrganizationUnit(array $orgUnitData, int $targetYearId, array &$mapping): OrganizationUnit
    {
        $newOrgUnit = new OrganizationUnit;
        $newOrgUnit->fill(collect($orgUnitData)->except(['id', 'parent_id', 'fiscal_year_id'])->toArray());
        $newOrgUnit->fiscal_year_id = $targetYearId;
        $newOrgUnit->parent_id = ($orgUnitData['parent_id'] == 0 || $orgUnitData['parent_id'] === null) ? null : ($mapping[$orgUnitData['parent_id']] ?? null);
        $newOrgUnit->save();

        return $newOrgUnit;
    }

    protected static function _processOrganizationUnitChildren($oldParentId, $orgUnitsByOldParentId, int $targetYearId, array &$mapping): void
    {
        $children = $orgUnitsByOldParentId->get($oldParentId, collect());
        foreach ($children as $childData) {
            if (! isset($mapping[$childData['id']])) {
                $newOrgUnit = self::_createOrganizationUnit($childData, $targetYearId, $mapping);
                $mapping[$childData['id']] = $newOrgUnit->id;
                if ($orgUnitsByOldParentId->has($childData['id'])) {
                    self::_processOrganizationUnitChildren($childData['id'], $orgUnitsByOldParentId, $targetYearId, $mapping);
                }
            }
        }
    }

    /**
     * Import PersonnelRequests.
     *
     * @param  array  $payrollMapping  Mapping of old payroll ID to new payroll ID.
     * @param  array  $employeeMapping  Mapping of old employee ID to new employee ID.
     * @return array<int, int> Mapping of old personnel request ID to new personnel request ID.
     */
    protected static function _importPersonnelRequests(array $personnelRequestsData, int $targetYearId, array $employeeMapping, $payrollMapping): array
    {
        $mapping = [];
        foreach ($personnelRequestsData as $pr) {
            $oldEmployeeId = $pr['employee_id'] ?? null;
            if ($oldEmployeeId === null || ! isset($employeeMapping[$oldEmployeeId])) {
                Log::warning('Skipping personnel request import due to missing employee mapping.', ['old_personnel_request_id' => $pr['id'] ?? 'N/A', 'old_employee_id' => $oldEmployeeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldPayrollId = $pr['payroll_id'] ?? null;
            if ($oldPayrollId === null || ! isset($payrollMapping[$oldPayrollId])) {
                Log::warning('Skipping personnel request import due to missing payroll mapping.', ['old_personnel_request_id' => $pr['id'] ?? 'N/A', 'old_payroll_id' => $oldPayrollId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $pr = self::_normalizeEnumAttributes($pr, [
                'request_type' => PersonnelRequestType::class,
                'status' => PersonnelRequestStatus::class,
            ]);
            $newPr = new PersonnelRequest;
            $newPr->fill(collect($pr)->except(['id', 'payroll_id', 'employee_id'])->toArray());
            $newPr->employee_id = $employeeMapping[$oldEmployeeId];
            $newPr->payroll_id = $payrollMapping[$oldPayrollId];
            $newPr->fiscal_year_id = $targetYearId;
            $newPr->save();
            $mapping[$pr['id']] = $newPr->id;
        }

        return $mapping;
    }

    /**
     * Import Payrolls.
     *
     * @param  array  $salaryDecreeMapping  Mapping of old salary decree ID to new salary decree ID.
     * @param  array  $employeeMapping  Mapping of old employee ID to new employee ID.
     * @param  array  $monthlyAttendanceMapping  Mapping of old monthly attendance ID to new monthly attendance ID.
     * @return array<int, int> Mapping of old payroll ID to new payroll ID.
     */
    protected static function _importPayrolls(array $payrollsData, int $targetYearId, array $salaryDecreeMapping, array $employeeMapping, $monthlyAttendanceMapping): array
    {
        $mapping = [];
        foreach ($payrollsData as $p) {
            $oldEmployeeId = $p['employee_id'] ?? null;
            if ($oldEmployeeId === null || ! isset($employeeMapping[$oldEmployeeId])) {
                Log::warning('Skipping payroll item import due to missing employee mapping.', ['old_payroll_id' => $p['id'] ?? 'N/A', 'old_employee_id' => $oldEmployeeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldDecreeId = $p['decree_id'] ?? null;
            if ($oldDecreeId === null || ! isset($salaryDecreeMapping[$oldDecreeId])) {
                Log::warning('Skipping payroll import due to missing salary decree mapping.', ['old_payroll_id' => $p['id'] ?? 'N/A', 'old_decree_id' => $oldDecreeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldMonthlyAttendanceId = $p['monthly_attendance_id'] ?? null;
            if ($oldMonthlyAttendanceId === null || ! isset($monthlyAttendanceMapping[$oldMonthlyAttendanceId])) {
                Log::warning('Skipping payroll import due to missing monthly attendance mapping.', ['old_payroll_id' => $p['id'] ?? 'N/A', 'old_monthly_attendance_id' => $oldMonthlyAttendanceId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $p = self::_normalizeEnumAttributes($p, ['status' => PayrollStatus::class]);
            $newP = new Payroll;
            $newP->fill(collect($p)->except(['id', 'decree_id', 'employee_id'])->toArray());
            $newP->employee_id = $employeeMapping[$oldEmployeeId];
            $newP->decree_id = $salaryDecreeMapping[$oldDecreeId];
            $newP->monthly_attendance_id = $monthlyAttendanceMapping[$oldMonthlyAttendanceId];
            $newP->fiscal_year_id = $targetYearId;
            $newP->save();
            $mapping[$p['id']] = $newP->id;
        }

        return $mapping;
    }

    /**
     * Import PayrollItems.
     *
     * @param  array  $payrollMapping  Mapping of old payroll ID to new payroll ID.
     * @param  array  $payrollElementMapping  Mapping of old payroll element ID to new payroll element ID.
     * @return array<int, int> Mapping of old payroll item ID to new payroll item ID.
     */
    protected static function _importPayrollItems(array $payrollItemsData, array $payrollMapping, array $payrollElementMapping): array
    {
        $mapping = [];
        foreach ($payrollItemsData as $pi) {
            $oldPayrollId = $pi['payroll_id'] ?? null;
            if ($oldPayrollId === null || ! isset($payrollMapping[$oldPayrollId])) {
                Log::warning('Skipping payroll item import due to missing payroll mapping.', ['old_payroll_item_id' => $pi['id'] ?? 'N/A', 'old_payroll_id' => $oldPayrollId]);

                continue;
            }

            $oldElementId = $pi['element_id'] ?? null;
            if ($oldElementId === null || ! isset($payrollElementMapping[$oldElementId])) {
                Log::warning('Skipping payroll item import due to missing payroll element mapping.', ['old_payroll_item_id' => $pi['id'] ?? 'N/A', 'old_element_id' => $oldElementId]);

                continue;
            }

            $newPi = new PayrollItem;
            $newPi->fill(collect($pi)->except(['id', 'decree_id', 'element_id'])->toArray());
            $newPi->payroll_id = $payrollMapping[$oldPayrollId];
            $newPi->element_id = $payrollElementMapping[$oldElementId];
            $newPi->save();
            $mapping[$pi['id']] = $newPi->id;
        }

        return $mapping;
    }

    /**
     * Import PayrollStatusHistories.
     *
     * @param  array  $payrollMapping  Mapping of old payroll ID to new payroll ID.
     */
    protected static function _importPayrollStatusHistories(array $payrollStatusHistoriesData, array $payrollMapping): void
    {
        foreach ($payrollStatusHistoriesData as $psh) {
            $oldPayrollId = $psh['payroll_id'] ?? null;
            if ($oldPayrollId === null || ! isset($payrollMapping[$oldPayrollId])) {
                Log::warning('Skipping payroll status history import due to missing payroll mapping.', ['old_payroll_id' => $oldPayrollId]);

                continue;
            }

            $psh = self::_normalizeEnumAttributes($psh, [
                'from_status' => PayrollStatus::class,
                'to_status' => PayrollStatus::class,
            ]);
            $newPsh = new PayrollStatusHistory;
            $newPsh->fill(collect($psh)->except(['id', 'payroll_id'])->toArray());
            $newPsh->payroll_id = $payrollMapping[$oldPayrollId];
            $newPsh->save();
        }
    }

    /**
     * Import DecreeBenefits.
     *
     * @param  array  $salaryDecreeMapping  Mapping of old salary decree ID to new salary decree ID.
     * @param  array  $payrollElementMapping  Mapping of old payroll element ID to new payroll element ID.
     * @return array<int, int> Mapping of old decree benefit ID to new decree benefit ID.
     */
    protected static function _importDecreeBenefits(array $decreeBenefitsData, array $salaryDecreeMapping, array $payrollElementMapping): array
    {
        $mapping = [];
        foreach ($decreeBenefitsData as $db) {
            $oldDecreeId = $db['decree_id'] ?? null;
            if ($oldDecreeId === null || ! isset($salaryDecreeMapping[$oldDecreeId])) {
                Log::warning('Skipping decree benefit import due to missing salary decree mapping.', ['old_decree_benefit_id' => $db['id'] ?? 'N/A', 'old_decree_id' => $oldDecreeId]);

                continue;
            }

            $oldElementId = $db['element_id'] ?? null;
            if ($oldElementId === null || ! isset($payrollElementMapping[$oldElementId])) {
                Log::warning('Skipping decree benefit import due to missing payroll element mapping.', ['old_decree_benefit_id' => $db['id'] ?? 'N/A', 'old_element_id' => $oldElementId]);

                continue;
            }

            $newDb = new DecreeBenefit;
            $newDb->fill(collect($db)->except(['id', 'decree_id', 'element_id'])->toArray());
            $newDb->decree_id = $salaryDecreeMapping[$oldDecreeId];
            $newDb->element_id = $payrollElementMapping[$oldElementId];
            $newDb->save();
            $mapping[$db['id']] = $newDb->id;
        }

        return $mapping;
    }

    /**
     * Import AttendanceLogs.
     *
     * @param  array  $monthlyAttendanceMapping  Mapping of old monthly attendance ID to new monthly attendance ID.
     * @param  array  $employeeMapping  Mapping of old employee ID to new employee ID.
     * @return array<int, int> Mapping of old attendance log ID to new attendance log ID.
     */
    protected static function _importAttendanceLogs(array $attendanceLogsData, int $targetYearId, array $monthlyAttendanceMapping, array $employeeMapping): array
    {
        $mapping = [];
        foreach ($attendanceLogsData as $al) {
            $oldMonthlyAttendanceId = $al['monthly_attendance_id'] ?? null;
            if ($oldMonthlyAttendanceId === null || ! isset($monthlyAttendanceMapping[$oldMonthlyAttendanceId])) {
                Log::warning('Skipping attendance log import due to missing monthly attendance mapping.', ['old_attendance_log_id' => $al['id'] ?? 'N/A', 'old_monthly_attendance_id' => $oldMonthlyAttendanceId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldEmployeeId = $al['employee_id'] ?? null;
            if ($oldEmployeeId === null || ! isset($employeeMapping[$oldEmployeeId])) {
                Log::warning('Skipping attendance log import due to missing employee mapping.', ['old_attendance_log_id' => $al['id'] ?? 'N/A', 'old_employee_id' => $oldEmployeeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newAl = new AttendanceLog;
            $newAl->fill(collect($al)->except(['id', 'employee_id', 'monthly_attendance_id', 'approved_overtime'])->toArray());
            $newAl->fiscal_year_id = $targetYearId;
            $newAl->employee_id = $employeeMapping[$oldEmployeeId];
            $newAl->monthly_attendance_id = $monthlyAttendanceMapping[$oldMonthlyAttendanceId];
            $newAl->save();
            $mapping[$al['id']] = $newAl->id;
        }

        return $mapping;
    }

    /**
     * Import MonthlyAttendances.
     *
     * @param  array  $employeeMapping  Mapping of old employee ID to new employee ID.
     * @return array<int, int> Mapping of old monthly attendance ID to new monthly attendance ID.
     */
    protected static function _importMonthlyAttendances(array $monthlyAttendancesData, int $targetYearId, array $employeeMapping): array
    {
        $mapping = [];
        foreach ($monthlyAttendancesData as $ma) {
            $oldEmployeeId = $ma['employee_id'] ?? null;
            if ($oldEmployeeId === null || ! isset($employeeMapping[$oldEmployeeId])) {
                Log::warning('Skipping monthly attendance import due to missing employee mapping.', ['old_monthly_attendance_id' => $ma['id'] ?? 'N/A', 'old_employee_id' => $oldEmployeeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newMa = new MonthlyAttendance;
            $newMa->fill(collect($ma)->except(['id', 'employee_id'])->toArray());
            $newMa->fiscal_year_id = $targetYearId;
            $newMa->employee_id = $employeeMapping[$oldEmployeeId];
            $newMa->save();
            $mapping[$ma['id']] = $newMa->id;
        }

        return $mapping;
    }

    /**
     * Import SalaryDecrees.
     *
     * @param  array  $employeeMapping  Mapping of old employee ID to new employee ID.
     * @return array<int, int> Mapping of old salary decree ID to new salary decree ID.
     */
    protected static function _importSalaryDecrees(array $salaryDecreesData, int $targetYearId, array $employeeMapping): array
    {
        $mapping = [];
        foreach ($salaryDecreesData as $sd) {
            $oldEmployeeId = $sd['employee_id'] ?? null;
            if ($oldEmployeeId === null || ! isset($employeeMapping[$oldEmployeeId])) {
                Log::warning('Skipping salary decree import due to missing employee mapping.', ['old_salary_decree_id' => $sd['id'] ?? 'N/A', 'old_employee_id' => $oldEmployeeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newSd = new SalaryDecree;
            $newSd->fill(collect($sd)->only(['name', 'start_date', 'end_date', 'daily_wage', 'description', 'is_active'])->toArray());

            $newSd->fiscal_year_id = $targetYearId;
            $newSd->employee_id = $employeeMapping[$oldEmployeeId];
            $newSd->save();
            $mapping[$sd['id']] = $newSd->id;
        }

        return $mapping;
    }

    /**
     * Import PublicHolidays.
     */
    protected static function _importPublicHolidays(array $publicHolidaysData, int $targetYearId): void
    {
        foreach ($publicHolidaysData as $ph) {
            $newPh = new PublicHoliday;
            $newPh->fill(collect($ph)->except(['id'])->toArray());
            $newPh->fiscal_year_id = $targetYearId;
            $newPh->save();
        }
    }

    /**
     * Import TaxSlabs.
     */
    protected static function _importTaxSlabs(array $taxSlabsData, int $targetYearId): void
    {
        foreach ($taxSlabsData as $ts) {
            $ts = self::_normalizeEnumAttributes($ts, ['calc_type' => PayrollElementCalcType::class]);
            $newTs = new TaxSlab;
            $newTs->fill(collect($ts)->except(['id'])->toArray());
            $newTs->fiscal_year_id = $targetYearId;
            $newTs->save();
        }
    }

    /**
     * Import WorkSiteContracts.
     *
     * @param  array  $workSiteMapping  Mapping of old work site ID to new work site ID.
     * @return array<int, int> Mapping of old work site contract ID to new work site contract ID.
     */
    protected static function _importWorkSiteContracts(array $WorkSiteContractsData, array $workSiteMapping): array
    {
        $mapping = [];
        foreach ($WorkSiteContractsData as $wsc) {
            $oldWorkSiteId = $wsc['work_site_id'] ?? null;
            if ($oldWorkSiteId === null || ! isset($workSiteMapping[$oldWorkSiteId])) {
                Log::warning('Skipping work site contract import due to missing work site mapping.', ['old_work_site_contract_id' => $wsc['id'] ?? 'N/A', 'old_work_site_id' => $oldWorkSiteId]);

                continue;
            }

            $newWsc = new WorkSiteContract;
            $newWsc->fill(collect($wsc)->except(['id'])->toArray());
            $newWsc->work_site_id = $workSiteMapping[$oldWorkSiteId];
            $newWsc->save();
            $mapping[$wsc['id']] = $newWsc->id;
        }

        return $mapping;
    }

    /**
     * Import WorkShift.
     *
     * @return array<int, int> Mapping of old work shift ID to new work shift ID.
     */
    protected static function _importWorkShifts(array $workShiftsData, int $targetYearId): array
    {
        $mapping = [];
        foreach ($workShiftsData as $ws) {
            $ws = self::_normalizeEnumAttributes($ws, ['thursday_status' => ThursdayStatus::class]);
            $newWs = new WorkShift;
            $newWs->fill(collect($ws)->except(['id'])->toArray());
            $newWs->fiscal_year_id = $targetYearId;
            $newWs->save();
            $mapping[$ws['id']] = $newWs->id;
        }

        return $mapping;
    }

    /**
     * Import WorkSites.
     *
     * @return array<int, int> Mapping of old work site ID to new work site ID.
     */
    protected static function _importWorkSites(array $workSitesData, int $targetYearId): array
    {
        $mapping = [];
        foreach ($workSitesData as $ws) {
            $newWs = new WorkSite;
            $newWs->fill(collect($ws)->except(['id'])->toArray());
            $newWs->fiscal_year_id = $targetYearId;
            $newWs->save();
            $mapping[$ws['id']] = $newWs->id;
        }

        return $mapping;
    }

    /**
     * Import Payroll Elements.
     *
     * @return array<int, int> Mapping of old payroll element ID to new payroll element ID.
     */
    protected static function _importPayrollElements(array $payrollElementsData, int $targetYearId): array
    {
        $mapping = [];
        foreach ($payrollElementsData as $pe) {
            $pe = self::_normalizeEnumAttributes($pe, [
                'system_code' => PayrollElementSystemCode::class,
                'category' => PayrollElementCategory::class,
                'calc_type' => PayrollElementCalcType::class,
            ]);
            $newPe = new PayrollElement;
            $newPe->fill(collect($pe)->except(['id'])->toArray());
            $newPe->fiscal_year_id = $targetYearId;
            $newPe->save();
            $mapping[$pe['id']] = $newPe->id;
        }

        return $mapping;
    }

    /**
     * Import Employees.
     *
     * @param  array  $orgChartMapping  Mapping of old org chart ID to new org chart ID.
     * @param  array  $workSiteMapping  Mapping of old work site ID to new work site ID.
     * @param  array  $workShiftMapping  Mapping of old work shift ID to new work shift ID.
     * @param  array  $work_site_contracts  Mapping of old contract framwork ID to new contract framwork ID.
     * @return array<int, int> Mapping of old employee ID to new employee ID.
     */
    protected static function _importEmployees(array $employeesData, int $targetYearId, array $orgChartMapping, array $workSiteMapping, array $workShiftMapping, array $work_site_contracts, array $organizationUnitMapping = []): array
    {
        $mapping = [];
        foreach ($employeesData as $employeeData) {
            $oldOrgChartId = $employeeData['org_chart_id'] ?? null;
            $oldWorkSiteId = $employeeData['work_site_id'] ?? null;
            $oldWorkShiftId = $employeeData['work_shift_id'] ?? null;
            $oldContractFrameworkId = $employeeData['contract_framework_id'] ?? null;
            $oldOrganizationUnitId = $employeeData['organization_unit_id'] ?? null;

            // if ($oldOrgChartId === null || ! isset($orgChartMapping[$oldOrgChartId])) {
            //     Log::warning('Skipping employee import due to missing org chart mapping.', ['old_employee_id' => $employeeData['id'] ?? 'N/A', 'old_org_chart_id' => $oldOrgChartId, 'target_year_id' => $targetYearId]);

            //     continue;
            // }
            // if ($oldWorkSiteId === null || ! isset($workSiteMapping[$oldWorkSiteId])) {
            //     Log::warning('Skipping employee import due to missing work site mapping.', ['old_employee_id' => $employeeData['id'] ?? 'N/A', 'old_work_site_id' => $oldWorkSiteId, 'target_year_id' => $targetYearId]);

            //     continue;
            // }
            // if ($oldWorkShiftId === null || ! isset($workShiftMapping[$oldWorkShiftId])) {
            //     Log::warning('Skipping employee import due to missing work shift mapping.', ['old_employee_id' => $employeeData['id'] ?? 'N/A', 'old_work_shift_id' => $oldWorkShiftId, 'target_year_id' => $targetYearId]);

            //     continue;
            // }
            // if ($oldContractFrameworkId === null || ! isset($work_site_contracts[$oldContractFrameworkId])) {
            //     Log::warning('Skipping employee import due to missing contract framework mapping.', ['old_employee_id' => $employeeData['id'] ?? 'N/A', 'old_contract_framework_id' => $oldContractFrameworkId, 'target_year_id' => $targetYearId]);

            //     continue;
            // }

            $newEmp = new Employee;
            $employeeData = self::_normalizeEmployeeEnumAttributes($employeeData);
            $newEmp->fill(collect($employeeData)->except(['id', 'org_chart_id', 'organization_unit_id', 'work_site_id', 'work_shift_id', 'contract_framework_id'])->toArray());
            $newEmp->fiscal_year_id = $targetYearId;
            $newEmp->org_chart_id = $orgChartMapping[$oldOrgChartId] ?? null;
            $newEmp->organization_unit_id = $oldOrganizationUnitId ? ($organizationUnitMapping[$oldOrganizationUnitId] ?? null) : null;
            $newEmp->work_site_id = $workSiteMapping[$oldWorkSiteId] ?? null;
            $newEmp->work_shift_id = $workShiftMapping[$oldWorkShiftId] ?? null;
            $newEmp->contract_framework_id = $work_site_contracts[$oldContractFrameworkId] ?? null;
            $newEmp->save();

            $mapping[$employeeData['id']] = $newEmp->id;
        }

        return $mapping;
    }

    private static function _normalizeEmployeeEnumAttributes(array $employeeData): array
    {
        foreach ([
            'nationality' => EmployeeNationality::class,
            'gender' => EmployeeGender::class,
            'marital_status' => EmployeeMaritalStatus::class,
            'duty_status' => EmployeeDutyStatus::class,
            'insurance_type' => EmployeeInsuranceType::class,
            'education_level' => EmployeeEducationLevel::class,
            'employment_type' => EmployeeEmploymentType::class,
        ] as $attribute => $enumClass) {
            if (! array_key_exists($attribute, $employeeData) || $employeeData[$attribute] === null) {
                continue;
            }

            if ($employeeData[$attribute] === '') {
                $employeeData[$attribute] = null;

                continue;
            }

            $employeeData[$attribute] = $enumClass::fromName($employeeData[$attribute]);
        }

        return $employeeData;
    }

    private static function _normalizeEnumAttributes(array $data, array $enumAttributes): array
    {
        foreach ($enumAttributes as $attribute => $enumClass) {
            if (! array_key_exists($attribute, $data) || $data[$attribute] === null) {
                continue;
            }

            if ($data[$attribute] === '') {
                unset($data[$attribute]);

                continue;
            }

            // Older archives used payment states for approved invoices and ancillary costs.
            if ($enumClass === InvoiceStatus::class && in_array($data[$attribute], [8, 9, '8', '9', 'partially_paid', 'paid', 'PARTIALLY_PAID', 'PAID'], true)) {
                $data[$attribute] = InvoiceStatus::APPROVED;

                continue;
            }

            $data[$attribute] = $enumClass::fromName($data[$attribute]);
        }

        return $data;
    }

    /**
     * Import Subjects, handling parent-child relationships and returning ID mapping.
     *
     * @param  array  $subjectsData  Array of subject data from import.
     * @return array<int, int> Mapping of old subject ID to new subject ID.
     */
    protected static function _importSubjects(array $subjectsData, int $targetYearId): array
    {
        $mapping = [];
        $subjectsByOldParentId = collect($subjectsData)->groupBy('parent_id');

        $rootSubjects = $subjectsByOldParentId->get(null, collect())->merge($subjectsByOldParentId->get(0, collect()));
        foreach ($rootSubjects as $subjectData) {
            $newSubject = self::_createSubject($subjectData, $targetYearId, $mapping);
            $mapping[$subjectData['id']] = $newSubject->id;
            self::_processSubjectChildren($subjectData['id'], $subjectsByOldParentId, $targetYearId, $mapping);
        }

        return $mapping;
    }

    protected static function _createSubject(array $subjectData, int $targetYearId, array &$mapping): Subject
    {
        $newSubject = new Subject;
        if (array_key_exists('type', $subjectData) && $subjectData['type'] !== null) {
            $subjectData['type'] = $subjectData['type'] === ''
                ? SubjectType::BOTH
                : SubjectType::fromName($subjectData['type']);
        }
        $newSubject->fill(collect($subjectData)->except(['id', 'parent_id', 'fiscal_year_id', '_lft', '_rgt', 'subjectable_type', 'subjectable_id'])->toArray());
        $newSubject->fiscal_year_id = $targetYearId;
        $newSubject->parent_id = ($subjectData['parent_id'] == 0) ? null : $mapping[$subjectData['parent_id']];
        $newSubject->subjectable_type = null;
        $newSubject->subjectable_id = null;
        $newSubject->save();

        return $newSubject;
    }

    protected static function _processSubjectChildren($oldParentId, $subjectsByOldParentId, $targetYearId, array &$mapping): void
    {
        $children = $subjectsByOldParentId->get($oldParentId, collect());
        foreach ($children as $childData) {
            if (! isset($mapping[$childData['id']])) {
                $newSubject = self::_createSubject($childData, $targetYearId, $mapping);
                $mapping[$childData['id']] = $newSubject->id;
                if ($subjectsByOldParentId->has($childData['id'])) {
                    self::_processSubjectChildren($childData['id'], $subjectsByOldParentId, $targetYearId, $mapping);
                }
            }
        }
    }

    /**
     * Import monthly budgets with their subject IDs remapped to the target fiscal year.
     *
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     */
    protected static function _importMonthlyBudgets(array $monthlyBudgetsData, int $targetYearId, array $subjectMapping): void
    {
        foreach ($monthlyBudgetsData as $monthlyBudgetData) {
            $oldSubjectId = $monthlyBudgetData['subject_id'] ?? null;
            if ($oldSubjectId === null || ! isset($subjectMapping[$oldSubjectId])) {
                Log::warning('Skipping monthly budget import due to missing subject mapping.', ['old_monthly_budget_id' => $monthlyBudgetData['id'] ?? 'N/A', 'old_subject_id' => $oldSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newMonthlyBudget = new MonthlyBudget;
            $newMonthlyBudget->fill(collect($monthlyBudgetData)->except(['id', 'fiscal_year_id', 'subject_id'])->toArray());
            $newMonthlyBudget->fiscal_year_id = $targetYearId;
            $newMonthlyBudget->subject_id = $subjectMapping[$oldSubjectId];
            $newMonthlyBudget->save();
        }
    }

    /**
     * Import Configs.
     *
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     */
    protected static function _importConfigs(array $configsData, int $targetYearId, array $subjectMapping): void
    {
        foreach ($configsData as $configData) {
            $newConfig = new Config;
            $newConfig->fill(collect($configData)->except(['id'])->toArray());
            $newConfig->fiscal_year_id = $targetYearId;

            $oldValue = $configData['value'] ?? null;
            if ($oldValue !== null && isset($subjectMapping[$oldValue])) {
                $newConfig->value = $subjectMapping[$oldValue];
            } else {
                $newConfig->value = $oldValue; // Keep original value otherwise
            }

            config(['amir.'.$newConfig->key => $newConfig->value]);

            $newConfig->save();
        }
    }

    /**
     * Import Banks.
     *
     * @return array<int, int> Mapping of old bank ID to new bank ID.
     */
    protected static function _importBanks(array $banksData, int $targetYearId): array
    {
        $mapping = [];
        foreach ($banksData as $bankData) {
            $newBank = new Bank;
            $newBank->fill(collect($bankData)->except(['id'])->toArray());
            $newBank->fiscal_year_id = $targetYearId;
            $newBank->save();
            $mapping[$bankData['id']] = $newBank->id;
        }

        return $mapping;
    }

    /**
     * Import Bank Accounts.
     *
     * @param  array  $bankMapping  Mapping of old bank ID to new bank ID.
     * @return array<int, int> Mapping of old bank account ID to new bank account ID.
     */
    protected static function _importBankAccounts(array $bankAccountsData, int $targetYearId, array $bankMapping, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($bankAccountsData as $accountData) {
            $oldBankId = $accountData['bank_id'] ?? null;
            if ($oldBankId === null || ! isset($bankMapping[$oldBankId])) {
                Log::warning('Skipping bank account import due to missing bank mapping.', ['old_bank_account_id' => $accountData['id'] ?? 'N/A', 'old_bank_id' => $oldBankId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldSubjectId = $accountData['subject_id'] ?? null;
            if ($oldSubjectId === null || ! isset($subjectMapping[$oldSubjectId])) {
                Log::warning('Skipping bank account import due to missing subject mapping.', ['old_bank_account_id' => $accountData['id'] ?? 'N/A', 'old_subject_id' => $oldSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $accountData = self::_normalizeEnumAttributes($accountData, ['type' => BankAccountType::class]);
            $newAccount = new BankAccount;
            $newAccount->fill(collect($accountData)->except(['id'])->toArray());
            $newAccount->bank_id = $bankMapping[$oldBankId];
            $newAccount->fiscal_year_id = $targetYearId;
            $newAccount->subject_id = $subjectMapping[$oldSubjectId];
            $newAccount->saveQuietly();

            $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($newAccount->subject_id);
            $subject->subjectable()->associate($newAccount);
            if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                $subject->save();
            }

            $mapping[$accountData['id']] = $newAccount->id;
        }

        return $mapping;
    }

    /**
     * Import Customer Groups.
     *
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old group ID to new group ID.
     */
    protected static function _importCustomerGroups(array $groupsData, int $targetYearId, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($groupsData as $groupData) {
            $newGroup = new CustomerGroup;
            $newGroup->fill(collect($groupData)->except(['id'])->toArray());
            $newGroup->fiscal_year_id = $targetYearId;

            $oldSubjectId = $groupData['subject_id'] ?? null;
            $newGroup->subject_id = ($oldSubjectId && isset($subjectMapping[$oldSubjectId])) ? $subjectMapping[$oldSubjectId] : null;
            $newGroup->save();

            $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($newGroup->subject_id);
            $subject->subjectable()->associate($newGroup);
            if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                $subject->save();
            }

            $mapping[$groupData['id']] = $newGroup->id;
        }

        return $mapping;
    }

    /**
     * Import Customers.
     *
     * @param  array  $groupMapping  Mapping of old customer group ID to new group ID.
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old customer ID to new customer ID.
     */
    protected static function _importCustomers(array $customersData, int $targetYearId, array $groupMapping, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($customersData as $customerData) {
            $oldGroupId = $customerData['group_id'] ?? null;
            if ($oldGroupId === null || ! isset($groupMapping[$oldGroupId])) {
                Log::warning('Skipping customer import due to missing group mapping.', ['old_customer_id' => $customerData['id'] ?? 'N/A', 'old_group_id' => $oldGroupId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldSubjectId = $customerData['subject_id'] ?? null;
            if ($oldSubjectId === null || ! isset($subjectMapping[$oldSubjectId])) {
                Log::warning('Skipping customer import due to missing subject mapping.', ['old_customer_id' => $customerData['id'] ?? 'N/A', 'old_subject_id' => $oldSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldIntroducerId = $customerData['introducer_id'] ?? null;

            $customerData = self::_normalizeEnumAttributes($customerData, ['type' => CustomerType::class]);

            $newCustomer = new Customer;
            $newCustomer->fill(collect($customerData)->except(['id', 'group_id', 'subject_id', 'fiscal_year_id', 'introducer_id'])->toArray());
            $newCustomer->fiscal_year_id = $targetYearId;
            $newCustomer->introducer_id = $oldIntroducerId ? $mapping[$oldIntroducerId] : null;
            $newCustomer->group_id = $groupMapping[$oldGroupId];
            $newCustomer->subject_id = $subjectMapping[$oldSubjectId];
            $newCustomer->saveQuietly();

            $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($newCustomer->subject_id);
            $subject->subjectable()->associate($newCustomer);
            if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                $subject->save();
            }

            $mapping[$customerData['id']] = $newCustomer->id;
        }

        return $mapping;
    }

    /**
     * Import Comments.
     *
     * @param  array  $customerMapping  Mapping of old customer ID to new customer ID.
     */
    protected static function _importComments(array $commentsData, array $customerMapping): void
    {
        foreach ($commentsData as $commentData) {
            $oldCustomerId = $commentData['customer_id'] ?? null;
            if ($oldCustomerId === null || ! isset($customerMapping[$oldCustomerId])) {
                Log::warning('Skipping comment import due to missing customer mapping.', ['old_comment_id' => $commentData['id'] ?? 'N/A', 'old_customer_id' => $oldCustomerId]);

                continue;
            }

            $newComment = new Comment;
            $newComment->fill(collect($commentData)->except(['id', 'customer_id'])->toArray());
            $newComment->customer_id = $customerMapping[$oldCustomerId];
            $newComment->save();
        }
    }

    /**
     * Import Service Groups.
     *
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old group ID to new group ID.
     */
    protected static function _importServiceGroups(array $groupsData, int $targetYearId, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($groupsData as $groupData) {
            $oldSubjectId = $groupData['subject_id'] ?? null;
            $oldCogsSubjectId = $groupData['cogs_subject_id'] ?? null;
            $oldSalesReturnsSubjectId = $groupData['sales_returns_subject_id'] ?? null;

            if ($oldSubjectId === null || ! isset($subjectMapping[$oldSubjectId])) {
                Log::warning('Skipping service group import due to missing subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_subject_id' => $oldSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldCogsSubjectId === null || ! isset($subjectMapping[$oldCogsSubjectId])) {
                Log::warning('Skipping service group import due to missing Cogs subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_cogs_subject_id' => $oldCogsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldSalesReturnsSubjectId === null || ! isset($subjectMapping[$oldSalesReturnsSubjectId])) {
                Log::warning('Skipping service group import due to missing sales returns subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_sales_returns_subject_id' => $oldSalesReturnsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newGroup = new ServiceGroup;
            $newGroup->fill(collect($groupData)->except(['id', 'subject_id', 'cogs_subject_id', 'sales_returns_subject_id'])->toArray());
            $newGroup->fiscal_year_id = $targetYearId;
            $newGroup->subject_id = $subjectMapping[$oldSubjectId];
            $newGroup->cogs_subject_id = $subjectMapping[$oldCogsSubjectId];
            $newGroup->sales_returns_subject_id = $subjectMapping[$oldSalesReturnsSubjectId];
            $newGroup->save();

            $subjectsArray = [$newGroup->subject_id, $newGroup->cogs_subject_id, $newGroup->sales_returns_subject_id];
            foreach ($subjectsArray as $subjId) {
                $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($subjId);
                $subject->subjectable()->associate($newGroup);
                if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                    $subject->save();
                }
            }

            $mapping[$groupData['id']] = $newGroup->id;
        }

        return $mapping;
    }

    /**
     * Import Services.
     *
     * @param  array  $groupMapping  Mapping of old service group ID to new group ID.
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old service ID to new service ID.
     */
    protected static function _importServices(array $servicesData, int $targetYearId, array $groupMapping, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($servicesData as $serviceData) {
            $oldGroupId = $serviceData['group'] ?? null;
            if ($oldGroupId === null || ! isset($groupMapping[$oldGroupId])) {
                Log::warning('Skipping service import due to missing group mapping.', ['old_service_id' => $serviceData['id'] ?? 'N/A', 'old_group_id' => $oldGroupId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldSubjectId = $serviceData['subject_id'] ?? null;
            $oldCogsSubjectId = $serviceData['cogs_subject_id'] ?? null;
            $oldSalesReturnsSubjectId = $serviceData['sales_returns_subject_id'] ?? null;

            if ($oldSubjectId === null || ! isset($subjectMapping[$oldSubjectId])) {
                Log::warning('Skipping service import due to missing subject mapping.', ['old_service_id' => $serviceData['id'] ?? 'N/A', 'old_subject_id' => $oldSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldCogsSubjectId === null || ! isset($subjectMapping[$oldCogsSubjectId])) {
                Log::warning('Skipping service import due to missing Cogs subject mapping.', ['old_service_id' => $serviceData['id'] ?? 'N/A', 'old_cogs_subject_id' => $oldCogsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldSalesReturnsSubjectId === null || ! isset($subjectMapping[$oldSalesReturnsSubjectId])) {
                Log::warning('Skipping service import due to missing sales returns subject mapping.', ['old_service_id' => $serviceData['id'] ?? 'N/A', 'old_sales_returns_subject_id' => $oldSalesReturnsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newService = new Service;
            $newService->fill(collect($serviceData)->except(['id', 'group', 'subject_id', 'cogs_subject_id', 'sales_returns_subject_id'])->toArray());
            $newService->group = $groupMapping[$oldGroupId];
            $newService->subject_id = $subjectMapping[$oldSubjectId];
            $newService->cogs_subject_id = $subjectMapping[$oldCogsSubjectId];
            $newService->sales_returns_subject_id = $subjectMapping[$oldSalesReturnsSubjectId];
            $newService->fiscal_year_id = $targetYearId;
            $newService->save();

            $subjectsArray = [$newService->subject_id, $newService->cogs_subject_id, $newService->sales_returns_subject_id];
            foreach ($subjectsArray as $subjId) {
                $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($subjId);
                $subject->subjectable()->associate($newService);
                if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                    $subject->save();
                }
            }

            $mapping[$serviceData['id']] = $newService->id;
        }

        return $mapping;
    }

    /**
     * Import Product Groups.
     *
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old group ID to new group ID.
     */
    protected static function _importProductGroups(array $groupsData, int $targetYearId, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($groupsData as $groupData) {
            $oldSalesReturnsSubjectId = $groupData['sales_returns_subject_id'] ?? null;
            $oldIncomeSubjectId = $groupData['income_subject_id'] ?? null;
            $oldCogsSubjectId = $groupData['cogs_subject_id'] ?? null;
            $oldInventorySubjectId = $groupData['inventory_subject_id'] ?? null;

            if ($oldSalesReturnsSubjectId === null || ! isset($subjectMapping[$oldSalesReturnsSubjectId])) {
                Log::warning('Skipping product group import due to missing sales returns subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_sales_returns_subject_id' => $oldSalesReturnsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldIncomeSubjectId === null || ! isset($subjectMapping[$oldIncomeSubjectId])) {
                Log::warning('Skipping product group import due to missing income subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_income_subject_id' => $oldIncomeSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldCogsSubjectId === null || ! isset($subjectMapping[$oldCogsSubjectId])) {
                Log::warning('Skipping product group import due to missing Cogs subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_cogs_subject_id' => $oldCogsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldInventorySubjectId === null || ! isset($subjectMapping[$oldInventorySubjectId])) {
                Log::warning('Skipping product group import due to missing inventory subject mapping.', ['old_group_id' => $groupData['id'] ?? 'N/A', 'old_inventory_subject_id' => $oldInventorySubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newGroup = new ProductGroup;
            $newGroup->fill(collect($groupData)->except(['id', 'sales_returns_subject_id', 'income_subject_id', 'cogs_subject_id', 'inventory_subject_id'])->toArray());
            $newGroup->fiscal_year_id = $targetYearId;
            $newGroup->sales_returns_subject_id = $subjectMapping[$oldSalesReturnsSubjectId];
            $newGroup->income_subject_id = $subjectMapping[$oldIncomeSubjectId];
            $newGroup->cogs_subject_id = $subjectMapping[$oldCogsSubjectId];
            $newGroup->inventory_subject_id = $subjectMapping[$oldInventorySubjectId];
            $newGroup->save();

            $subjectsArray = [$newGroup->sales_returns_subject_id, $newGroup->income_subject_id, $newGroup->cogs_subject_id, $newGroup->inventory_subject_id];
            foreach ($subjectsArray as $subjId) {
                $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($subjId);
                $subject->subjectable()->associate($newGroup);
                if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                    $subject->save();
                }
            }

            $mapping[$groupData['id']] = $newGroup->id;
        }

        return $mapping;
    }

    /**
     * Import Products.
     *
     * @param  array  $groupMapping  Mapping of old product group ID to new group ID.
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old product ID to new product ID.
     */
    protected static function _importProducts(array $productsData, int $targetYearId, array $groupMapping, array $subjectMapping, array $warehouseMapping = []): array
    {
        $mapping = [];
        foreach ($productsData as $productData) {
            $oldGroupId = $productData['group'] ?? null;
            if ($oldGroupId === null || ! isset($groupMapping[$oldGroupId])) {
                Log::warning('Skipping product import due to missing group mapping.', ['old_product_id' => $productData['id'] ?? 'N/A', 'old_group_id' => $oldGroupId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldSalesReturnsSubjectId = $productData['sales_returns_subject_id'] ?? null;
            $oldIncomeSubjectId = $productData['income_subject_id'] ?? null;
            $oldCogsSubjectId = $productData['cogs_subject_id'] ?? null;
            $oldInventorySubjectId = $productData['inventory_subject_id'] ?? null;

            if ($oldSalesReturnsSubjectId === null || ! isset($subjectMapping[$oldSalesReturnsSubjectId])) {
                Log::warning('Skipping product import due to missing sales returns subject mapping.', ['old_product_id' => $productData['id'] ?? 'N/A', 'old_sales_returns_subject_id' => $oldSalesReturnsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldIncomeSubjectId === null || ! isset($subjectMapping[$oldIncomeSubjectId])) {
                Log::warning('Skipping product import due to missing income subject mapping.', ['old_product_id' => $productData['id'] ?? 'N/A', 'old_income_subject_id' => $oldIncomeSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldCogsSubjectId === null || ! isset($subjectMapping[$oldCogsSubjectId])) {
                Log::warning('Skipping product import due to missing Cogs subject mapping.', ['old_product_id' => $productData['id'] ?? 'N/A', 'old_cogs_subject_id' => $oldCogsSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldInventorySubjectId === null || ! isset($subjectMapping[$oldInventorySubjectId])) {
                Log::warning('Skipping product import due to missing inventory subject mapping.', ['old_product_id' => $productData['id'] ?? 'N/A', 'old_inventory_subject_id' => $oldInventorySubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newProduct = new Product;
            $newProduct->fill(collect($productData)->except(['id', 'group', 'warehouse_id', 'sales_returns_subject_id', 'income_subject_id', 'cogs_subject_id', 'inventory_subject_id'])->toArray());
            $newProduct->group = $groupMapping[$oldGroupId];
            $oldWarehouseId = $productData['warehouse_id'] ?? null;
            if ($oldWarehouseId !== null && isset($warehouseMapping[$oldWarehouseId])) {
                $newProduct->warehouse_id = $warehouseMapping[$oldWarehouseId];
            }
            $newProduct->sales_returns_subject_id = $subjectMapping[$oldSalesReturnsSubjectId];
            $newProduct->income_subject_id = $subjectMapping[$oldIncomeSubjectId];
            $newProduct->cogs_subject_id = $subjectMapping[$oldCogsSubjectId];
            $newProduct->inventory_subject_id = $subjectMapping[$oldInventorySubjectId];
            $newProduct->fiscal_year_id = $targetYearId;
            $newProduct->save();

            $subjectsArray = [$newProduct->sales_returns_subject_id, $newProduct->income_subject_id, $newProduct->cogs_subject_id, $newProduct->inventory_subject_id];
            foreach ($subjectsArray as $subjId) {
                $subject = Subject::withoutGlobalScope(FiscalYearScope::class)->find($subjId);
                $subject->subjectable()->associate($newProduct);
                if ($subject->isDirty(['subjectable_id', 'subjectable_type'])) {
                    $subject->save();
                }
            }

            $mapping[$productData['id']] = $newProduct->id;
        }

        return $mapping;
    }

    protected static function _importWarehouses(array $warehousesData, int $targetYearId): array
    {
        $mapping = [];

        foreach ($warehousesData as $warehouseData) {
            $warehouse = new Warehouse;
            $warehouse->fill(collect($warehouseData)->except(['id', 'fiscal_year_id'])->toArray());
            $warehouse->fiscal_year_id = $targetYearId;
            $warehouse->save();
            $mapping[$warehouseData['id']] = $warehouse->id;
        }

        return $mapping;
    }

    protected static function _importWarehouseProductStocks(array $stocksData, array $warehouseMapping, array $productMapping): void
    {
        foreach ($stocksData as $stockData) {
            $oldWarehouseId = $stockData['warehouse_id'] ?? null;
            $oldProductId = $stockData['product_id'] ?? null;
            if (! isset($warehouseMapping[$oldWarehouseId], $productMapping[$oldProductId])) {
                continue;
            }

            $stock = new WarehouseProductStock;
            $stock->fill(collect($stockData)->except(['id', 'warehouse_id', 'product_id'])->toArray());
            $stock->warehouse_id = $warehouseMapping[$oldWarehouseId];
            $stock->product_id = $productMapping[$oldProductId];
            $stock->save();
        }
    }

    protected static function _importWarehouseTransfers(array $transfersData, array $warehouseMapping, array $productMapping, int $targetYearId): array
    {
        $mapping = [];
        foreach ($transfersData as $transferData) {
            $oldProductId = $transferData['product_id'] ?? null;
            $oldFromWarehouseId = $transferData['from_warehouse_id'] ?? null;
            $oldToWarehouseId = $transferData['to_warehouse_id'] ?? null;
            if (! isset($productMapping[$oldProductId], $warehouseMapping[$oldFromWarehouseId], $warehouseMapping[$oldToWarehouseId])) {
                continue;
            }

            $transfer = new WarehouseTransfer;
            $transfer->fill(collect($transferData)->except(['id', 'fiscal_year_id', 'product_id', 'from_warehouse_id', 'to_warehouse_id', 'transferred_by'])->toArray());
            $transfer->fiscal_year_id = $targetYearId;
            $transfer->product_id = $productMapping[$oldProductId];
            $transfer->from_warehouse_id = $warehouseMapping[$oldFromWarehouseId];
            $transfer->to_warehouse_id = $warehouseMapping[$oldToWarehouseId];
            $transfer->transferred_by = Auth::id();
            $transfer->forceFill(collect($transferData)->only(['created_at', 'updated_at'])->all());
            $transfer->save();
            if (isset($transferData['id'])) {
                $mapping[$transferData['id']] = $transfer->id;
            }
        }

        return $mapping;
    }

    protected static function _importInventoryAdjustments(array $adjustmentsData, array $documentsData, array $mappings, int $targetYearId): void
    {
        $documentsByAdjustment = collect($documentsData)->where('documentable_type', InventoryAdjustment::class)
            ->keyBy('documentable_id');

        $invoices = [];
        foreach ($adjustmentsData as $data) {
            $product = $mappings['products'][$data['product_id']] ?? null;
            $warehouse = $mappings['warehouses'][$data['warehouse_id']] ?? null;
            $transfer = $mappings['warehouse_transfers'][$data['warehouse_transfer_id'] ?? null] ?? null;
            if ($product === null || $warehouse === null || (! empty($data['warehouse_transfer_id']) && $transfer === null)) {
                continue;
            }

            $adjustment = new InventoryAdjustment;
            $adjustment->forceFill(collect($data)->only([
                'reason', 'destination', 'quantity', 'unit_cost', 'stock_before', 'product_cost_before',
                'source_stock_before', 'destination_stock_before', 'source_cost_before', 'destination_cost_before',
                'approved_at', 'created_at', 'updated_at',
            ])->all());
            $adjustment->manual_unit_cost = array_key_exists('manual_unit_cost', $data)
                ? $data['manual_unit_cost'] : (isset($data['unit_cost']) ? null : false);
            $adjustment->fiscal_year_id = $targetYearId;
            $adjustment->product_id = $product;
            $adjustment->warehouse_id = $warehouse;
            $adjustment->destination_warehouse_id = $mappings['warehouses'][$data['destination_warehouse_id'] ?? null] ?? null;
            $adjustment->expense_subject_id = $mappings['subjects'][$data['expense_subject_id'] ?? null] ?? null;
            $adjustment->warehouse_transfer_id = $transfer;

            $source = $data['invoice'] ?? [];
            $invoiceKey = isset($source['id']) ? 'invoice:'.$source['id'] : 'adjustment:'.$data['id'];
            if (! isset($invoices[$invoiceKey])) {
                $invoice = new Invoice([
                    'number' => $source['number'] ?? $data['id'],
                    'invoice_type' => InvoiceType::INVENTORY_ADJUSTMENT,
                    'fiscal_year_id' => $targetYearId,
                    'warehouse_id' => $warehouse,
                    'date' => $source['date'] ?? Carbon::parse($adjustment->approved_at ?? $adjustment->created_at)->toDateString(),
                    'description' => $source['description'] ?? null,
                    'status' => InvoiceStatus::tryFromName($source['status'] ?? null)
                        ?? ($adjustment->approved_at ? InvoiceStatus::APPROVED : InvoiceStatus::PENDING),
                    'vat' => 0,
                ]);
                $invoice->saveQuietly();
                $invoices[$invoiceKey] = $invoice;
            }
            $invoice = $invoices[$invoiceKey];
            $adjustment->invoice()->associate($invoice);
            $adjustment->save();

            $sourceItem = collect($source['items'] ?? [])->firstWhere('itemable_id', $data['product_id']);
            InventoryAdjustmentService::createItem(
                $invoice, $adjustment, $sourceItem['description'] ?? null,
                (float) ($sourceItem['unit_price'] ?? $adjustment->unit_cost ?? 0),
            );

            $oldDocumentId = $documentsByAdjustment->get($data['id'])['id'] ?? null;
            if ($documentId = $mappings['documents'][$oldDocumentId] ?? null) {
                $invoice->update(['document_id' => $documentId]);
                Document::withoutGlobalScope(FiscalYearScope::class)->where('fiscal_year_id', $targetYearId)
                    ->whereKey($documentId)
                    ->update(['documentable_type' => InventoryAdjustment::class, 'documentable_id' => $adjustment->id]);
            }
        }

        foreach ($invoices as $invoice) {
            $invoice->update(['amount' => $invoice->items()->sum('amount')]);
        }
    }

    /**
     * Import Product websites.
     *
     * @param  array  $productMapping  Mapping of old product ID to new product ID.
     */
    protected static function _importProductWebsites(array $productWebsitesData, array $productMapping): void
    {
        foreach ($productWebsitesData as $productWebsiteData) {
            $oldProductId = $productWebsiteData['product_id'] ?? null;
            if ($oldProductId === null || ! isset($productMapping[$oldProductId])) {
                Log::warning('Skipping product website import due to missing product mapping.', ['old_product_website_id' => $productWebsiteData['id'] ?? 'N/A', 'old_product_id' => $oldProductId]);

                continue;
            }

            $newProductWebsite = new ProductWebsite;
            $newProductWebsite->fill(collect($productWebsiteData)->except(['id', 'product_id'])->toArray());
            $newProductWebsite->product_id = $productMapping[$oldProductId];
            $newProductWebsite->save();
        }
    }

    /**
     * Import Documents.
     *
     * @return array<int, int> Mapping of old document ID to new document ID.
     */
    protected static function _importDocuments(array $documentsData, int $targetYearId): array
    {
        $mapping = [];
        foreach ($documentsData as $docData) {
            $newDoc = new Document;
            $newDoc->fill(collect($docData)->except(['id'])->toArray());
            if ($newDoc->documentable_type === InventoryAdjustment::class) {
                $newDoc->documentable()->dissociate();
            }
            $newDoc->fiscal_year_id = $targetYearId;
            $newDoc->save();
            $mapping[$docData['id']] = $newDoc->id;
        }

        return $mapping;
    }

    /**
     * Import Transactions.
     *
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @return array<int, int> Mapping of old transaction ID to new transaction ID.
     */
    protected static function _importTransactions(array $transactionsData, int $targetYearId, array $documentMapping, array $subjectMapping): array
    {
        $mapping = [];
        foreach ($transactionsData as $transData) {
            $oldDocId = $transData['document_id'] ?? null;
            $oldSubjectId = $transData['subject_id'] ?? null;
            $oldUserId = $transData['user_id'] ?? null; // Assumed global

            if ($oldDocId === null || ! isset($documentMapping[$oldDocId])) {
                Log::warning('Skipping transaction import due to missing document mapping.', ['old_transaction_id' => $transData['id'] ?? 'N/A', 'old_document_id' => $oldDocId, 'target_year_id' => $targetYearId]);

                continue;
            }
            if ($oldSubjectId === null || ! isset($subjectMapping[$oldSubjectId])) {
                Log::warning('Skipping transaction import due to missing subject mapping.', ['old_transaction_id' => $transData['id'] ?? 'N/A', 'old_subject_id' => $oldSubjectId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newTrans = new Transaction;
            $newTrans->fill(collect($transData)->except(['id'])->toArray());
            $newTrans->document_id = $documentMapping[$oldDocId];
            $newTrans->subject_id = $subjectMapping[$oldSubjectId];
            $newTrans->user_id = $oldUserId; // Keep original user ID
            $newTrans->save();

            $mapping[$transData['id']] = $newTrans->id;
        }

        return $mapping;
    }

    /**
     * Import Document files.
     *
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     */
    protected static function _importDocumentFiles(array $documentFilesData, int $targetYearId, array $documentMapping): void
    {
        $disk = Storage::disk('public');
        // 77,824 = 4/3 × 58 368 — each chunk is a multiple of 4 base64 chars for clean decoding
        $decodeChunkSize = 77824;

        foreach ($documentFilesData as $documentFileData) {
            $oldDocFileId = $documentFileData['document_id'] ?? null;
            $oldUserId = $documentFileData['user_id'] ?? null;

            if ($oldDocFileId === null || ! isset($documentMapping[$oldDocFileId])) {
                Log::warning('Skipping document file import due to missing document mapping.', ['old_document_file_id' => $documentFileData['id'] ?? 'N/A', 'old_document_id' => $oldDocFileId, 'target_year_id' => $targetYearId]);

                continue;
            }

            // Entries without embedded Base64 content are skipped entirely
            if (! isset($documentFileData['document_file']['content'])) {
                continue;
            }

            $newDocumentId = $documentMapping[$oldDocFileId];
            $fileData = $documentFileData['document_file'];
            $base64Content = $fileData['content'];
            $expectedSha256 = $fileData['sha256'] ?? null;
            $fileName = basename($fileData['name'] ?? ($documentFileData['name'] ?? 'file'));
            $newRelPath = 'documents/'.$newDocumentId.'/'.$fileName;

            $tempPath = tempnam(sys_get_temp_dir(), 'docfile_import_');
            $tempHandle = fopen($tempPath, 'wb');
            $hash = hash_init('sha256');
            $length = strlen($base64Content);

            try {
                for ($offset = 0; $offset < $length; $offset += $decodeChunkSize) {
                    $chunk = substr($base64Content, $offset, $decodeChunkSize);
                    $decoded = base64_decode($chunk, true);

                    if ($decoded === false) {
                        throw new \RuntimeException("Invalid Base64 data in document file: {$fileName}");
                    }

                    hash_update($hash, $decoded);
                    fwrite($tempHandle, $decoded);
                }

                if (is_resource($tempHandle)) {
                    fclose($tempHandle);
                }

                if ($expectedSha256 !== null && hash_final($hash) !== $expectedSha256) {
                    throw new \RuntimeException("SHA-256 checksum mismatch for document file: {$fileName}");
                }

                $fileStream = fopen($tempPath, 'rb');
                $disk->writeStream($newRelPath, $fileStream);
                fclose($fileStream);
            } finally {
                if (is_resource($tempHandle)) {
                    fclose($tempHandle);
                }
                @unlink($tempPath);
            }

            $newFile = new DocumentFile;
            $newFile->fill(collect($documentFileData)->except(['id', 'document_id', 'user_id', 'document_file'])->toArray());
            $newFile->document_id = $newDocumentId;
            $newFile->user_id = $oldUserId;
            $newFile->path = $newRelPath;
            $newFile->save();
        }
    }

    /**
     * Import chequebooks and remap their bank accounts.
     *
     * @return array<int, int> Mapping of old chequebook ID to new chequebook ID.
     */
    protected static function _importChequebooks(array $chequebooksData, int $targetYearId, array $bankAccountMapping): array
    {
        $mapping = [];
        foreach ($chequebooksData as $chequebookData) {
            $oldBankAccountId = $chequebookData['bank_account_id'] ?? null;
            if ($oldBankAccountId === null || ! isset($bankAccountMapping[$oldBankAccountId])) {
                Log::warning('Skipping chequebook import due to missing bank account mapping.', ['old_chequebook_id' => $chequebookData['id'] ?? 'N/A', 'old_bank_account_id' => $oldBankAccountId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $newChequebook = new Chequebook;
            $newChequebook->fill(collect($chequebookData)->except(['id', 'fiscal_year_id', 'bank_account_id'])->toArray());
            $newChequebook->fiscal_year_id = $targetYearId;
            $newChequebook->bank_account_id = $bankAccountMapping[$oldBankAccountId];
            $newChequebook->saveQuietly();

            $mapping[$chequebookData['id']] = $newChequebook->id;
        }

        return $mapping;
    }

    /**
     * Import cheques and remap their account side, bank account, and optional chequebook.
     *
     * @return array<int, int> Mapping of old cheque ID to new cheque ID.
     */
    protected static function _importCheques(array $chequesData, int $targetYearId, array $customerMapping, array $bankAccountMapping, array $chequebookMapping = []): array
    {
        $mapping = [];
        foreach ($chequesData as $chequeData) {
            $oldCustomerId = $chequeData['customer_id'] ?? null;
            $oldEndorsedToId = $chequeData['endorsed_to_id'] ?? null;
            $oldBankAccountId = $chequeData['bank_account_id'] ?? null;
            $oldChequebookId = $chequeData['chequebook_id'] ?? null;

            if ($oldCustomerId === null || ! isset($customerMapping[$oldCustomerId])) {
                Log::warning('Skipping cheque import due to missing customer mapping.', ['old_cheque_id' => $chequeData['id'] ?? 'N/A', 'old_customer_id' => $oldCustomerId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldEndorsedToId !== null && ! isset($customerMapping[$oldEndorsedToId])) {
                Log::warning('Skipping cheque import due to missing endorsed customer mapping.', ['old_cheque_id' => $chequeData['id'] ?? 'N/A', 'old_endorsed_to_id' => $oldEndorsedToId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldBankAccountId !== null && ! isset($bankAccountMapping[$oldBankAccountId])) {
                Log::warning('Skipping cheque import due to missing bank account mapping.', ['old_cheque_id' => $chequeData['id'] ?? 'N/A', 'old_bank_account_id' => $oldBankAccountId, 'target_year_id' => $targetYearId]);

                continue;
            }

            if ($oldChequebookId !== null && ! isset($chequebookMapping[$oldChequebookId])) {
                Log::warning('Skipping cheque import due to missing chequebook mapping.', ['old_cheque_id' => $chequeData['id'] ?? 'N/A', 'old_chequebook_id' => $oldChequebookId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $chequeData = self::_normalizeEnumAttributes($chequeData, [
                'direction' => ChequeType::class,
                'purpose' => ChequeType::class,
                'status' => ChequeType::class,
            ]);
            $newCheque = new Cheque;
            $newCheque->fill(collect($chequeData)->except(['id', 'fiscal_year_id', 'customer_id', 'endorsed_to_id', 'bank_account_id', 'chequebook_id'])->toArray());
            $newCheque->fiscal_year_id = $targetYearId;
            $newCheque->customer_id = $customerMapping[$oldCustomerId];
            $newCheque->endorsed_to_id = $oldEndorsedToId !== null ? $customerMapping[$oldEndorsedToId] : null;
            $newCheque->bank_account_id = $oldBankAccountId !== null ? $bankAccountMapping[$oldBankAccountId] : null;
            $newCheque->chequebook_id = $oldChequebookId !== null ? $chequebookMapping[$oldChequebookId] : null;
            $newCheque->saveQuietly();

            $mapping[$chequeData['id']] = $newCheque->id;
        }

        return $mapping;
    }

    /**
     * Remap accounting documents whose polymorphic owner is a cheque.
     *
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     * @param  array  $chequeMapping  Mapping of old cheque ID to new cheque ID.
     */
    protected static function _syncChequeDocuments(array $documentsData, array $documentMapping, array $chequeMapping): void
    {
        foreach ($documentsData as $documentData) {
            if (($documentData['documentable_type'] ?? null) !== Cheque::class) {
                continue;
            }

            $oldDocumentId = $documentData['id'] ?? null;
            $oldChequeId = $documentData['documentable_id'] ?? null;
            if (! isset($documentMapping[$oldDocumentId], $chequeMapping[$oldChequeId])) {
                continue;
            }

            app(ActivityLogService::class)->updateModels(
                Document::withoutGlobalScope(FiscalYearScope::class)
                    ->whereKey($documentMapping[$oldDocumentId]),
                ['documentable_id' => $chequeMapping[$oldChequeId]]
            );
        }
    }

    /**
     * Import Cheque Histories.
     *
     * @param  array  $chequeMapping  Mapping of old cheque ID to new cheque ID.
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     * @param  array  $paymentMapping  Mapping of old payment ID to new payment ID.
     */
    protected static function _importChequeHistories(array $chequeHistoriesData, int $targetYearId, array $chequeMapping, array $documentMapping, array $paymentMapping): void
    {
        foreach ($chequeHistoriesData as $chequeHistoryData) {
            $oldChequeId = $chequeHistoryData['cheque_id'] ?? null;

            if ($oldChequeId === null || ! isset($chequeMapping[$oldChequeId])) {
                Log::warning('Skipping cheque history import due to missing cheque mapping.', ['old_cheque_history_id' => $chequeHistoryData['id'] ?? 'N/A', 'old_cheque_id' => $oldChequeId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldDocumentId = $chequeHistoryData['document_id'] ?? null;
            $oldPaymentId = $chequeHistoryData['payment_id'] ?? null;
            $chequeHistoryData = self::_normalizeEnumAttributes($chequeHistoryData, [
                'from_status' => ChequeType::class,
                'to_status' => ChequeType::class,
            ]);
            $newChequeHistory = new ChequeHistory;
            $newChequeHistory->fill(collect($chequeHistoryData)->except(['id', 'cheque_id', 'document_id', 'payment_id'])->toArray());
            $newChequeHistory->cheque_id = $chequeMapping[$oldChequeId];
            $newChequeHistory->document_id = $oldDocumentId !== null ? ($documentMapping[$oldDocumentId] ?? null) : null;
            $newChequeHistory->payment_id = $oldPaymentId !== null ? ($paymentMapping[$oldPaymentId] ?? null) : null;
            $newChequeHistory->save();
        }
    }

    /**
     * Import Invoices.
     *
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     * @param  array  $customerMapping  Mapping of old customer ID to new customer ID.
     * @return array<int, int> Mapping of old invoice ID to new invoice ID.
     */
    protected static function _importInvoices(array $invoicesData, int $targetYearId, array $documentMapping, array $customerMapping, array $warehouseMapping): array
    {
        $mapping = [];
        $errors = [];

        foreach ($invoicesData as $invoiceData) {
            try {
                if (($invoiceData['returned_invoice_id'] ?? null) !== null) { // skip returned invoices in first loops
                    continue;
                }

                $oldCustomerId = $invoiceData['customer_id'] ?? null;
                $isBeginningInventory = InvoiceType::tryFromName($invoiceData['invoice_type'] ?? null)?->isBeginningInventory() ?? false;
                if (! $isBeginningInventory && ($oldCustomerId === null || ! isset($customerMapping[$oldCustomerId]))) {
                    throw new \RuntimeException(__('Customer ID :customer_id has no imported mapping.', [
                        'customer_id' => $oldCustomerId ?? 'N/A',
                    ]));
                }
                $oldDocumentId = $invoiceData['document_id'] ?? null;

                $invoiceData = self::_normalizeEnumAttributes($invoiceData, [
                    'invoice_type' => InvoiceType::class,
                    'status' => InvoiceStatus::class,
                ]);
                $newInvoice = new Invoice;
                $newInvoice->fill(collect($invoiceData)->except(['id', 'customer_id', 'document_id', 'warehouse_id'])->toArray());
                $newInvoice->customer_id = $isBeginningInventory ? null : $customerMapping[$oldCustomerId];
                $newInvoice->document_id = $oldDocumentId ? ($documentMapping[$oldDocumentId] ?? null) : null;
                $newInvoice->fiscal_year_id = $targetYearId;
                $newInvoice->warehouse_id = $warehouseMapping[$invoiceData['warehouse_id'] ?? null] ?? null;
                $newInvoice->saveQuietly();

                $mapping[$invoiceData['id']] = $newInvoice->id;
            } catch (Throwable $e) {
                $errors[] = self::_invoiceImportError($invoiceData, $e);
            }
        }

        foreach ($invoicesData as $invoiceData) {
            try {
                if (($invoiceData['returned_invoice_id'] ?? null) === null) { // this loop is for returned invoices
                    continue;
                }
                $oldDocumentId = $invoiceData['document_id'] ?? null;
                $oldCustomerId = $invoiceData['customer_id'] ?? null;
                $oldReturnedInvoiceId = $invoiceData['returned_invoice_id'];

                if ($oldCustomerId === null || ! isset($customerMapping[$oldCustomerId])) {
                    throw new \RuntimeException(__('Customer ID :customer_id has no imported mapping.', [
                        'customer_id' => $oldCustomerId ?? 'N/A',
                    ]));
                }

                if (! isset($mapping[$oldReturnedInvoiceId])) {
                    Log::warning('Skipping returned invoice import due to missing related invoice mapping.', ['old_invoice_id' => $invoiceData['id'] ?? 'N/A', 'old_returned_invoice_id' => $oldReturnedInvoiceId, 'target_year_id' => $targetYearId]);

                    continue;
                }

                $invoiceData = self::_normalizeEnumAttributes($invoiceData, [
                    'invoice_type' => InvoiceType::class,
                    'status' => InvoiceStatus::class,
                ]);
                $newInvoice = new Invoice;
                $newInvoice->fill(collect($invoiceData)->except(['id', 'customer_id', 'document_id', 'returned_invoice_id', 'warehouse_id'])->toArray());
                $newInvoice->customer_id = $customerMapping[$oldCustomerId];
                $newInvoice->returned_invoice_id = $mapping[$oldReturnedInvoiceId];
                $newInvoice->document_id = $oldDocumentId ? ($documentMapping[$oldDocumentId] ?? null) : null;
                $newInvoice->fiscal_year_id = $targetYearId;
                $newInvoice->warehouse_id = $warehouseMapping[$invoiceData['warehouse_id'] ?? null] ?? null;
                $newInvoice->saveQuietly();

                $mapping[$invoiceData['id']] = $newInvoice->id;
            } catch (Throwable $e) {
                $errors[] = self::_invoiceImportError($invoiceData, $e);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['import' => $errors]);
        }

        self::_syncDocumentsRelation($mapping, 'invoice');

        return $mapping;
    }

    private static function _invoiceImportError(array $invoiceData, Throwable $exception): string
    {
        return __('Invoice with ID :id, number :number, and document_id :document_id could not be imported: :error', [
            'id' => $invoiceData['id'] ?? 'N/A',
            'number' => $invoiceData['number'] ?? 'N/A',
            'document_id' => $invoiceData['document_id'] ?? 'N/A',
            'error' => $exception->getMessage(),
        ]);
    }

    /**
     * Import Invoice items.
     *
     * @param  array  $invoiceMapping  Mapping of old invoice ID to new invoice ID.
     * @param  array  $productMapping  Mapping of old product ID to new product ID.
     * @param  array  $serviceMapping  Mapping of old service ID to new service ID.
     * @param  array  $warehouseMapping  Mapping of old warehouse ID to new warehouse ID.
     */
    protected static function _importInvoiceItems(array $invoiceitemsData, array $invoiceMapping, array $productMapping, array $serviceMapping, array $warehouseMapping): void
    {
        foreach ($invoiceitemsData as $invoiceItemData) {
            $oldInvoiceId = $invoiceItemData['invoice_id'] ?? null;
            if ($oldInvoiceId === null || ! isset($invoiceMapping[$oldInvoiceId])) {
                Log::warning('Skipping invoice item import due to missing invoice mapping.', ['old_invoice_item_id' => $invoiceItemData['id'] ?? 'N/A', 'old_invoice_id' => $oldInvoiceId]);

                continue;
            }

            $oldItemableId = $invoiceItemData['itemable_id'] ?? null;
            $productCondition = in_array($invoiceItemData['itemable_type'], [Product::class, 'product']) && isset($productMapping[$oldItemableId]);
            $serviceCondition = in_array($invoiceItemData['itemable_type'], [Service::class, 'service']) && isset($serviceMapping[$oldItemableId]);
            if (! $productCondition && ! $serviceCondition) {
                Log::warning('Skipping invoice item import due to missing product or service mapping.',
                    [
                        'old_invoice_item_id' => $invoiceItemData['id'] ?? 'N/A',
                        'old_itemable_id' => $oldItemableId,
                        'item_type' => in_array($invoiceItemData['itemable_type'], [Product::class, 'product']) ? 'product' : 'service',
                    ]);

                continue;
            }

            // Backups created before the discount rename use unit_discount.
            if (! array_key_exists('discount', $invoiceItemData) && array_key_exists('unit_discount', $invoiceItemData)) {
                $invoiceItemData['discount'] = $invoiceItemData['unit_discount'];
            }
            unset($invoiceItemData['unit_discount']);

            $newInvoiceItem = new InvoiceItem;
            $newInvoiceItem->fill(collect($invoiceItemData)->except(['id', 'invoice_id', 'itemable_id', 'warehouse_id'])->toArray());
            $newInvoiceItem->invoice_id = $invoiceMapping[$oldInvoiceId];
            $newInvoiceItem->itemable_id = $productCondition ? $productMapping[$oldItemableId] : $serviceMapping[$oldItemableId];
            $newInvoiceItem->save();
        }
    }

    /**
     * Import Ancillary Costs.
     *
     * @param  array  $invoiceMapping  Mapping of old invoice ID to new invoice ID.
     * @param  array  $customerMapping  Mapping of old customer ID to new customer ID.
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     * @return array<int, int> Mapping of old ancillary cost ID to new ancillary cost ID.
     */
    protected static function _importAncillaryCosts(array $ancillaryCostsData, int $targetYearId, array $invoiceMapping, array $customerMapping, array $documentMapping): array
    {
        $mapping = [];
        foreach ($ancillaryCostsData as $ancillaryCostData) {
            $oldInvoiceId = $ancillaryCostData['invoice_id'] ?? null;
            if ($oldInvoiceId === null || ! isset($invoiceMapping[$oldInvoiceId])) {
                Log::warning('Skipping ancillary cost import due to missing invoice mapping.', ['old_ancillary_cost_id' => $ancillaryCostData['id'] ?? 'N/A', 'old_invoice_id' => $oldInvoiceId, 'target_year_id' => $targetYearId]);

                continue;
            }

            $oldCustomerId = $ancillaryCostData['customer_id'] ?? null;
            if ($oldCustomerId === null || ! isset($customerMapping[$oldCustomerId])) {
                Log::warning('Skipping  ancillary cost import due to missing customer mapping.', ['old_ancillary_cost_id' => $ancillaryCostData['id'] ?? 'N/A', 'old_customer_id' => $oldCustomerId, 'target_year_id' => $targetYearId]);

                continue;
            }
            $oldDocumentId = $ancillaryCostData['document_id'] ?? null;

            $ancillaryCostData = self::_normalizeEnumAttributes($ancillaryCostData, [
                'type' => AncillaryCostType::class,
                'status' => InvoiceStatus::class,
            ]);
            $newAncillaryCost = new AncillaryCost;
            $newAncillaryCost->fill(collect($ancillaryCostData)->except(['id', 'invoice_id', 'document_id', 'customer_id'])->toArray());
            $newAncillaryCost->invoice_id = $invoiceMapping[$oldInvoiceId];
            $newAncillaryCost->document_id = $oldDocumentId && isset($documentMapping[$oldDocumentId]) ? $documentMapping[$oldDocumentId] : null;
            $newAncillaryCost->customer_id = $customerMapping[$oldCustomerId];
            $newAncillaryCost->fiscal_year_id = $targetYearId;
            $newAncillaryCost->save();

            $mapping[$ancillaryCostData['id']] = $newAncillaryCost->id;
        }

        self::_syncDocumentsRelation($mapping, 'ancillaryCost');

        return $mapping;
    }

    /**
     * Import Invoice items.
     *
     * @param  array  $ancillaryCostMapping  Mapping of old ancillary cost ID to new ancillary cost ID.
     * @param  array  $productMapping  Mapping of old product ID to new product ID.
     */
    protected static function _importAncillaryCostItems(array $ancillaryCostItemsData, array $ancillaryCostMapping, array $productMapping): void
    {
        foreach ($ancillaryCostItemsData as $ancillaryCostItemData) {
            $oldAncillaryCostId = $ancillaryCostItemData['ancillary_cost_id'] ?? null;
            if ($oldAncillaryCostId === null || ! isset($ancillaryCostMapping[$oldAncillaryCostId])) {
                Log::warning('Skipping ancillary cost item import due to missing ancillary cost mapping.', ['old_ancillary_cost_item_id' => $ancillaryCostItemData['id'] ?? 'N/A', 'old_ancillary_cost_id' => $oldAncillaryCostId]);

                continue;
            }

            $oldProductId = $ancillaryCostItemData['product_id'] ?? null;
            if ($oldProductId === null || ! isset($productMapping[$oldProductId])) {
                Log::warning('Skipping ancillary cost item import due to missing product mapping.', ['old_ancillary_cost_item_id' => $ancillaryCostItemData['id'] ?? 'N/A', 'old_product_id' => $oldProductId]);

                continue;
            }

            $ancillaryCostItemData = self::_normalizeEnumAttributes($ancillaryCostItemData, ['type' => AncillaryCostType::class]);
            $newAncillaryCostItem = new AncillaryCostItem;
            $newAncillaryCostItem->fill(collect($ancillaryCostItemData)->except(['id', 'ancillary_cost_id', 'product_id'])->toArray());
            $newAncillaryCostItem->ancillary_cost_id = $ancillaryCostMapping[$oldAncillaryCostId];
            $newAncillaryCostItem->product_id = $productMapping[$oldProductId];
            $newAncillaryCostItem->save();
        }
    }

    /**
     * Import invoice payments.
     *
     * @param  array  $invoiceMapping  Mapping of old invoice ID to new invoice ID.
     * @param  array  $customerMapping  Mapping of old customer ID to new customer ID.
     * @param  array  $documentMapping  Mapping of old document ID to new document ID.
     * @param  array  $subjectMapping  Mapping of old subject ID to new subject ID.
     * @param  array  $chequeMapping  Mapping of old cheque ID to new cheque ID.
     * @return array<int, int> Mapping of old payment ID to new payment ID.
     */
    protected static function _importPayments(array $paymentsData, array $invoiceMapping, array $customerMapping, array $documentMapping, array $subjectMapping, array $chequeMapping): array
    {
        $mapping = [];

        foreach ($paymentsData as $paymentData) {
            $oldInvoiceId = $paymentData['invoice_id'] ?? null;
            $oldChequeId = $paymentData['cheque_id'] ?? null;

            if ($oldInvoiceId !== null && ! isset($invoiceMapping[$oldInvoiceId])) {
                Log::warning('Skipping payment import due to missing invoice mapping.', ['old_payment_id' => $paymentData['id'] ?? 'N/A', 'old_invoice_id' => $oldInvoiceId]);

                continue;
            }
            if ($oldChequeId !== null && ! isset($chequeMapping[$oldChequeId])) {
                Log::warning('Skipping payment import due to missing cheque mapping.', ['old_payment_id' => $paymentData['id'] ?? 'N/A', 'old_cheque_id' => $oldChequeId]);

                continue;
            }
            if ($oldInvoiceId === null && $oldChequeId === null) {
                Log::warning('Skipping payment import because it is not associated with an invoice or cheque.', ['old_payment_id' => $paymentData['id'] ?? 'N/A']);

                continue;
            }

            $oldPayerId = $paymentData['payer_id'] ?? null;
            $oldDocumentId = $paymentData['document_id'] ?? null;
            $oldSubjectId = $paymentData['settlement_subject_id'] ?? null;

            $newPayment = new Payment;
            $newPayment->fill(collect($paymentData)->except(['id', 'invoice_id', 'cheque_id', 'payer_id', 'payee_id', 'document_id', 'settlement_subject_id'])->toArray());
            $newPayment->invoice_id = $oldInvoiceId !== null ? $invoiceMapping[$oldInvoiceId] : null;
            $newPayment->cheque_id = $oldChequeId !== null ? $chequeMapping[$oldChequeId] : null;
            $newPayment->payer_id = $oldPayerId !== null ? ($customerMapping[$oldPayerId] ?? null) : null;
            $newPayment->document_id = $oldDocumentId !== null ? ($documentMapping[$oldDocumentId] ?? null) : null;
            $newPayment->settlement_subject_id = $oldSubjectId !== null ? ($subjectMapping[$oldSubjectId] ?? null) : null;
            if ($newPayment->document_id !== null) {
                $newPayment->status = PaymentStatus::APPROVED;
            } elseif ($oldDocumentId !== null || ! isset($paymentData['status'])) {
                $newPayment->status = PaymentStatus::UNAPPROVED;
            }
            $newPayment->save();

            $mapping[$paymentData['id']] = $newPayment->id;
        }

        return $mapping;
    }

    protected static function validateClosingFiscalYear(FiscalYear $fiscalYear): array
    {
        $errors = [];

        $isCloseYear = $fiscalYear->closed_at !== null;
        if ($isCloseYear) {
            $errors[] = __('Cannot close fiscal year because the year is not open.');
        }

        $draftDocsCount = Document::where('fiscal_year_id', $fiscalYear->id)->whereNull('approved_at')->count();
        if ($draftDocsCount > 0) {
            $errors[] = __('Cannot close fiscal year with draft documents. Please approve or delete all draft documents before closing the year.');
        }

        // $unbalancedDocsCount = Document::where('fiscal_year_id', $fiscalYear->id)->has('transactions')
        //     ->withSum('transactions', 'value')->having('transactions_sum_value', '!=', 0);

        // if ($unbalancedDocsCount->count() > 0) {
        //     $errors[] = __('Cannot close fiscal year with unbalanced documents. Please ensure all documents are balanced before closing the year.');
        // }

        return $errors;
    }

    protected static function balanceCurrentProfitAndLoss(FiscalYear $fiscalYear, Collection $transactions, User $user): Collection
    {
        $difference = (float) $transactions->sum('value');

        if ($difference !== 0.0) {
            $subject = Subject::where('fiscal_year_id', $fiscalYear->id)
                ->where('name', __('Current Profit and Loss Summary'))->first();

            if (! $subject) {
                $subjectService = new SubjectService;
                $subject = $subjectService->createSubject([
                    'name' => __('Current Profit and Loss Summary'),
                    'fiscal_year_id' => $fiscalYear->id,
                ]);
            }

            $transaction = [
                'subject_id' => $subject->id, // For balancing the opening account
                'value' => -1 * $difference,
                'user_id' => $user->id,
            ];

            $transactions->push($transaction);
        }

        return $transactions;
    }

    protected static function createOpeningDocument(FiscalYear $fiscalYear, Document $closeDocument, User $user): void
    {
        $documentData = [
            'number' => 1,
            'date' => now(),
            'title' => __('Fiscal year opening Document'),
            'creator_id' => $user->id,
            'fiscal_year_id' => $fiscalYear->id,
            'approved_at' => now(),
            'approver_id' => $user->id,
        ];

        $sourceSubjectIds = $closeDocument->transactions()->pluck('subject_id')->filter()->unique()->values();

        $sourceSubjectsById = Subject::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $closeDocument->fiscal_year_id)
            ->whereIn('id', $sourceSubjectIds)
            ->get(['id', 'code'])
            ->keyBy('id');

        $targetSubjectsByCode = Subject::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->whereIn('code', $sourceSubjectsById->pluck('code')->filter()->unique()->values())
            ->pluck('id', 'code')
            ->toArray();

        $subjectMapping = [];
        foreach ($sourceSubjectsById as $oldSubjectId => $sourceSubject) {
            $code = $sourceSubject->code;
            if ($code !== null && isset($targetSubjectsByCode[$code])) {
                $subjectMapping[$oldSubjectId] = $targetSubjectsByCode[$code];
            }
        }

        // Reverse the transactions of closing document to create opening document for the new fiscal year
        $transactions = $closeDocument->transactions()->get()->map(function ($transaction) use ($user, $subjectMapping, $fiscalYear) {
            return [
                'subject_id' => $subjectMapping[$transaction->subject_id] ?? null,
                'value' => -1 * $transaction->value,
                'user_id' => $user->id,
                'desc' => __('Fiscal year opening Document').' '.$fiscalYear->year,
            ];
        })->filter(fn ($transaction) => $transaction['subject_id'] !== null)->values()->toArray();

        if (empty($transactions)) {
            Log::warning('Skipping opening document creation due to missing subject mappings.', [
                'source_fiscal_year_id' => $closeDocument->fiscal_year_id,
                'target_fiscal_year_id' => $fiscalYear->id,
                'close_document_id' => $closeDocument->id,
            ]);

            return;
        }

        DocumentService::createDocument($user, $documentData, $transactions);
    }

    protected static function createClosingDocument(FiscalYear $fiscalYear, User $user): Document
    {
        $documentData = [
            'number' => Document::where('fiscal_year_id', $fiscalYear->id)->max('number') + 1,
            'date' => now(),
            'title' => __('Fiscal year closing Document'),
            'creator_id' => $user->id,
            'fiscal_year_id' => $fiscalYear->id,
            'approved_at' => now(),
            'approver_id' => $user->id,
        ];

        return DocumentService::createDocument($user, $documentData, self::closingTransactions($fiscalYear, $user));
    }

    protected static function closingTransactions(FiscalYear $fiscalYear, User $user): array
    {
        return Transaction::query()
            ->whereHas('document', fn ($doc) => $doc->where('fiscal_year_id', $fiscalYear->id))
            ->whereHas('subject', fn ($sub) => $sub->where('fiscal_year_id', $fiscalYear->id)->where('is_permanent', true))
            ->selectRaw('subject_id, SUM(value) as value')
            ->groupBy('subject_id')
            ->havingRaw('SUM(value) != 0')
            ->get()
            ->map(fn ($row) => [
                'subject_id' => $row->subject_id,
                'value' => -1 * $row->value,
                'user_id' => $user->id,
                'desc' => __('Fiscal year closing Document').' '.$fiscalYear->year,
            ])->toArray();
    }

    /**
     * Reopen the three-step closing workflow while preserving generated document numbers.
     */
    public static function recalculateClosingDocument(FiscalYear $fiscalYear, User $user): Document
    {
        return DB::transaction(function () use ($fiscalYear) {
            $lockedFiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);

            $recalculationInProgress = in_array($lockedFiscalYear->closing_recalculation_step, [1, 2], true);

            if ($lockedFiscalYear->closed_at === null && ! $recalculationInProgress) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('Only a closed fiscal year can have its closing document recalculated.'),
                ]);
            }

            if ($lockedFiscalYear->closing_document_id === null) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('No fiscal year closing document was found to recalculate.'),
                ]);
            }

            $closingDocument = Document::query()
                ->where('fiscal_year_id', $lockedFiscalYear->id)
                ->find($lockedFiscalYear->closing_document_id);

            if (! $closingDocument) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('No fiscal year closing document was found to recalculate.'),
                ]);
            }

            if ($lockedFiscalYear->pl_document_id === null || ! $lockedFiscalYear->plDocument) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('No Income Summary document was found to recalculate.'),
                ]);
            }

            $lockedFiscalYear->closed_at = null;
            $lockedFiscalYear->closed_by = null;
            $lockedFiscalYear->closing_recalculation_step = 1;
            $lockedFiscalYear->save();

            return $closingDocument;
        });
    }

    /** Rebuild the next year's opening document from this year's current closing document.*/
    public static function recreateOpeningDocument(FiscalYear $fiscalYear, User $user): Document
    {
        return DB::transaction(function () use ($fiscalYear, $user) {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);

            if ($fiscalYear->closed_at === null || $fiscalYear->closing_recalculation_step !== null) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('Complete fiscal year closing before recreating the Opening Document.'),
                ]);
            }

            $nextFiscalYear = FiscalYear::query()
                ->where('company_id', $fiscalYear->company_id)
                ->where('year', $fiscalYear->year + 1)
                ->first();
            $closingDocument = Document::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $fiscalYear->id)
                ->find($fiscalYear->closing_document_id);

            if (! $nextFiscalYear || ! $closingDocument) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('The next fiscal year or Closing Document was not found.'),
                ]);
            }

            if (! $nextFiscalYear->users()->whereKey($user->id)->exists()) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('You do not have access to the next fiscal year.'),
                ]);
            }

            $sourceTransactions = $closingDocument->transactions()->get();
            $sourceCodes = Subject::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $fiscalYear->id)
                ->whereIn('id', $sourceTransactions->pluck('subject_id'))
                ->pluck('code', 'id');
            $targetCodes = Subject::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $nextFiscalYear->id)
                ->whereIn('code', $sourceCodes->values()->filter())
                ->pluck('code')->all();

            if ($sourceTransactions->isEmpty() || (float) $sourceTransactions->sum('value') !== 0.0
                || $sourceTransactions->contains(fn ($transaction) => ! in_array($sourceCodes[$transaction->subject_id] ?? null, $targetCodes, true))) {
                throw ValidationException::withMessages([
                    'fiscal_year' => __('The Closing Document is unbalanced or its accounts are missing from the next fiscal year.'),
                ]);
            }

            $openingDocument = Document::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $nextFiscalYear->id)
                ->where('number', 1)
                ->first();

            if ($openingDocument) {
                if (! in_array($openingDocument->title, [__('Fiscal year opening Document', [], 'en'), __('Fiscal year opening Document', [], 'fa')], true)
                    || $openingDocument->documentFiles()->exists() || $openingDocument->documentable_type !== null) {
                    throw ValidationException::withMessages([
                        'fiscal_year' => __('Document #1 cannot be replaced because it is not an unlinked Opening Document.'),
                    ]);
                }

                app(ActivityLogService::class)->deleteModels(Transaction::query()->where('document_id', $openingDocument->id));
                app(ActivityLogService::class)->deleteModels(Document::withoutGlobalScope(FiscalYearScope::class)->whereKey($openingDocument->id));
            }

            self::createOpeningDocument($nextFiscalYear, $closingDocument, $user);

            return Document::withoutGlobalScope(FiscalYearScope::class)
                ->where('fiscal_year_id', $nextFiscalYear->id)
                ->where('number', 1)
                ->firstOrFail();
        });
    }

    protected static function newFiscalYear(FiscalYear $fiscalYear): FiscalYear
    {
        $newFiscalYearData = collect($fiscalYear->getAttributes())->except([
            'id',
            'year',
            'closed_at',
            'closed_by',
            'pl_document_id',
            'closing_document_id',
            'closing_recalculation_step',
        ])
            ->merge(['year' => $fiscalYear->year + 1])->toArray();

        $sectionsToCopy = ['subjects', 'configs', 'banks', 'customers', 'products', 'warehouses', 'services', 'employees']; // Sections to copy to the new fiscal year
        $newFiscalYear = self::createWithCopiedData($newFiscalYearData, $fiscalYear->id, $sectionsToCopy);

        event(new FiscalYearCopied($fiscalYear, $newFiscalYear));

        self::copyMoadianKeys($fiscalYear, $newFiscalYear);

        $userIds = $fiscalYear->users()->pluck('users.id')->toArray();
        $newFiscalYear->users()->syncWithoutDetaching($userIds);

        return $newFiscalYear;
    }

    /**
     * Duplicate the encrypted Moadian certificate/private key files so the new fiscal year
     * owns independent copies rather than sharing the source year's files on disk.
     */
    protected static function copyMoadianKeys(FiscalYear $source, FiscalYear $target): void
    {
        $updates = [];

        foreach (['certificate_path', 'private_key_path'] as $attr) {
            $old = $source->{$attr};
            if ($old && Storage::exists($old)) {
                $new = 'keys/'.uniqid().'.'.pathinfo($old, PATHINFO_EXTENSION);
                Storage::copy($old, $new);
                $updates[$attr] = $new;
            }
        }

        if ($updates) {
            $target->forceFill($updates)->save();
        }
    }

    /**
     * Step 1 – Close temporary (income/expense) accounts into the Income Summary account.
     * Saves the resulting document ID onto the fiscal Year as `pl_document_id`.
     */
    public static function closeTemporaryAccounts(FiscalYear $fiscalYear, User $user): Document
    {
        $document = DB::transaction(function () use ($fiscalYear, $user) {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);

            if ($fiscalYear->closing_recalculation_step === 1) {
                $document = Document::query()->where('fiscal_year_id', $fiscalYear->id)->findOrFail($fiscalYear->pl_document_id);

                self::replaceDocumentTransactions($document, function () use ($fiscalYear, $user) {
                    return self::currentProfitAndLossTransactions($fiscalYear, $user);
                });

                $document->forceFill([
                    'date' => now(),
                    'title' => __('Current Profit and Loss Summary'),
                    'approved_at' => now(),
                    'approver_id' => $user->id,
                ])->save();

                $fiscalYear->closing_recalculation_step = 2;
                $fiscalYear->save();

                return $document;
            }

            $doc = self::currentProfitAndLoss($fiscalYear, $user);

            // Persist the link so the wizard can track progress
            $fiscalYear->pl_document_id = $doc->id;
            $fiscalYear->save();

            return $doc;
        });

        return $document;
    }

    /**
     * Step 3 closes permanent accounts. A normal closing also creates the next fiscal year and its
     * opening document. A recalculation changes only the existing closing document for this fiscal year.
     * Requires Step 1 to have been completed and the Income Summary balance to be exactly 0.
     *
     * @throws Exception
     */
    public static function stepThreeCloseAndOpenNewYear(FiscalYear $fiscalYear, User $user): FiscalYear
    {
        $newFiscalYear = null;

        DB::transaction(function () use ($fiscalYear, $user, &$newFiscalYear) {
            $fiscalYear = FiscalYear::query()->lockForUpdate()->findOrFail($fiscalYear->id);

            if ($fiscalYear->closing_recalculation_step === 1) {
                throw ValidationException::withMessages([
                    'fiscalYear' => __('You must complete Step 1 before closing permanent accounts.'),
                ]);
            }

            if ($fiscalYear->closing_recalculation_step === 2) {
                $closeDocument = Document::query()->where('fiscal_year_id', $fiscalYear->id)->findOrFail($fiscalYear->closing_document_id);

                self::replaceDocumentTransactions($closeDocument, function () use ($fiscalYear, $user) {
                    return self::closingTransactions($fiscalYear, $user);
                });

                $newFiscalYear = $fiscalYear;
                $fiscalYear->closed_at = now();
                $fiscalYear->closed_by = $user->id;
                $fiscalYear->closing_recalculation_step = null;
                $fiscalYear->save();

                return;
            }

            $closeDocument = self::createClosingDocument($fiscalYear, $user);

            $fiscalYear->closing_document_id = $closeDocument->id;
            $fiscalYear->closed_at = now();
            $fiscalYear->closed_by = $user->id;
            $fiscalYear->save();

            $newFiscalYear = self::newFiscalYear($fiscalYear);

            self::createOpeningDocument($newFiscalYear, $closeDocument, $user);
        });

        return $newFiscalYear;
    }

    /**
     * Returns the current balance of the Income Summary (خلاصه سود و زیان جاری) subject.
     * Used to gate Step 3: balance must be 0 before closing permanent accounts.
     */
    public static function getIncomeSummaryBalance(FiscalYear $fiscalYear): float
    {
        $subject = Subject::where('fiscal_year_id', $fiscalYear->id)
            ->where('name', __('Current Profit and Loss Summary'))
            ->first();

        if (! $subject) {
            return 0.0;
        }

        return (float) Transaction::query()
            ->whereHas('document', fn ($q) => $q->where('fiscal_year_id', $fiscalYear->id))
            ->where('subject_id', $subject->id)
            ->sum('value');
    }

    /**
     * Pre-flight validations for initiating the year-end wizard.
     * Returns an array of validation checks with pass/fail status.
     *
     * @return array{draft_docs: array, negative_inventory: array, gaps_in_numbers: array}
     */
    public static function getWizardValidations(FiscalYear $fiscalYear): array
    {
        // 1. Draft (unapproved) documents
        $draftCount = Document::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->whereNull('approved_at')
            ->count();

        // 2. Negative inventory
        $negativeInventoryCount = Product::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('quantity', '<', 0)
            ->count();

        // 3. Gaps in document numbers
        $numbers = Document::withoutGlobalScope(FiscalYearScope::class)
            ->where('fiscal_year_id', $fiscalYear->id)
            ->orderBy('number')
            ->pluck('number')
            ->map(fn ($n) => (int) $n)
            ->filter()
            ->values();

        $gapCount = 0;
        for ($i = 1; $i < $numbers->count(); $i++) {
            $gap = $numbers[$i] - $numbers[$i - 1] - 1;
            if ($gap > 0) {
                $gapCount += $gap;
            }
        }

        return [
            'draft_docs' => [
                'label' => __('No unapproved (draft) documents'),
                'pass' => $draftCount === 0,
                'detail' => $draftCount > 0 ? __(':count draft document(s) found.', ['count' => $draftCount]) : null,
            ],
            'negative_inventory' => [
                'label' => __('No negative inventory balances'),
                'pass' => $negativeInventoryCount === 0,
                'detail' => $negativeInventoryCount > 0 ? __(':count product(s) with negative quantity.', ['count' => $negativeInventoryCount]) : null,
            ],
            'gaps_in_numbers' => [
                'label' => __('Document numbers are sequential without gaps'),
                'pass' => $gapCount === 0,
                'detail' => $gapCount > 0 ? __(':count gap(s) in document numbering.', ['count' => $gapCount]) : null,
            ],
        ];
    }

    /**
     * @deprecated Use stepOneCloseTemporaryAccounts / stepThreeCloseAndOpenNewYear instead.
     */
    public static function closeFiscalYear(FiscalYear $fiscalYear, User $user): array
    {
        $newFiscalYear = null;
        $validationErrors = [];

        DB::transaction(function () use ($fiscalYear, &$newFiscalYear, &$validationErrors, $user) {
            $validationErrors = self::validateClosingFiscalYear($fiscalYear);

            if (! empty($validationErrors)) {
                return;
            }

            $currentProfitAndLoss = self::currentProfitAndLoss($fiscalYear, $user);
            $fiscalYear->pl_document_id = $currentProfitAndLoss->id;

            $closeDocument = self::createClosingDocument($fiscalYear, $user);
            $fiscalYear->closing_document_id = $closeDocument->id;

            $newFiscalYear = self::newFiscalYear($fiscalYear);

            self::createOpeningDocument($newFiscalYear, $closeDocument, $user);

            $fiscalYear->closed_at = now();
            $fiscalYear->closed_by = $user->id;
            $fiscalYear->save();
        });

        return [$newFiscalYear, $validationErrors];
    }

    protected static function currentProfitAndLoss(FiscalYear $fiscalYear, User $user): Document
    {
        $documentData = [
            'number' => Document::where('fiscal_year_id', $fiscalYear->id)->max('number') + 1,
            'date' => now(),
            'title' => __('Current Profit and Loss Summary'),
            'creator_id' => $user->id,
            'fiscal_year_id' => $fiscalYear->id,
            'approved_at' => now(),
            'approver_id' => $user->id,
        ];

        return DocumentService::createDocument($user, $documentData, self::currentProfitAndLossTransactions($fiscalYear, $user)->toArray());
    }

    protected static function currentProfitAndLossTransactions(FiscalYear $fiscalYear, User $user): Collection
    {
        $incomeSummarySubject = Subject::where('fiscal_year_id', $fiscalYear->id)
            ->where('name', __('Current Profit and Loss Summary'))
            ->first();

        $temporarySubjects = Subject::where('fiscal_year_id', $fiscalYear->id)
            ->where('is_permanent', false)
            ->when($incomeSummarySubject, fn ($query) => $query->whereKeyNot($incomeSummarySubject->id))
            ->pluck('id')
            ->toArray();

        $transactions = Transaction::query()
            ->whereHas('document', fn ($document) => $document->where('fiscal_year_id', $fiscalYear->id))
            ->whereIn('subject_id', $temporarySubjects)
            ->selectRaw('subject_id, SUM(value) as value')->groupBy('subject_id')
            ->havingRaw('SUM(value) != 0') // Remove zero balances
            ->get()
            ->map(fn ($transaction) => [
                'subject_id' => $transaction->subject_id,
                'value' => -1 * $transaction->value,
                'user_id' => $user->id,
                'desc' => __('Balance for closing fiscal year'),
            ]);

        return self::balanceCurrentProfitAndLoss($fiscalYear, $transactions, $user);
    }

    protected static function replaceDocumentTransactions(Document $document, callable $transactions): void
    {
        app(ActivityLogService::class)->deleteModels(
            Transaction::query()->where('document_id', $document->id)
        );

        foreach ($transactions() as $transaction) {
            DocumentService::createTransaction($document, $transaction);
        }
    }
}

<?php

use App\Http\Controllers;
use Illuminate\Support\Facades\Route;

// Commit SHA of a packaged release (written to REVISION by CI); used by deployment health checks.
Route::get('/revision', Controllers\RevisionController::class)->withoutMiddleware('web')->name('revision');

Route::get('/login', [Controllers\Auth\LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [Controllers\Auth\LoginController::class, 'login']);
Route::get('/logout', [Controllers\Auth\LoginController::class, 'logout'])->name('logout');
Route::post('/locale', [Controllers\Auth\LoginController::class, 'locale'])->name('locale');
Route::post('/impersonation/leave', [Controllers\Management\UserController::class, 'leaveImpersonation'])->middleware('auth')->name('impersonation.leave');

Route::get('/forgot-password', [Controllers\Auth\PasswordResetController::class, 'showForgotPasswordForm'])->name('password.request');
Route::post('/forgot-password', [Controllers\Auth\PasswordResetController::class, 'sendResetLink'])->middleware('throttle:6,1')->name('password.email');
Route::get('/reset-password/{token}', [Controllers\Auth\PasswordResetController::class, 'showResetPasswordForm'])->name('password.reset');
Route::post('/reset-password', [Controllers\Auth\PasswordResetController::class, 'resetPassword'])->name('password.update');

Route::middleware('ensure-feature-enabled:registration')->group(function () {
    Route::get('/register', [Controllers\Auth\RegisterController::class, 'showRegisterForm'])->name('register');
    Route::post('/register/email', [Controllers\Auth\RegisterController::class, 'registerWithEmail'])->name('register.email');
});
Route::get('/verify', [Controllers\Auth\RegisterController::class, 'showVerificationNotice'])->middleware('auth')->name('verification.notice');
Route::post('/verify-otp', [Controllers\Auth\RegisterController::class, 'verifyOtp'])->middleware(['auth', 'throttle:6,1'])->name('verification.otp');
Route::post('/verification-notification', [Controllers\Auth\RegisterController::class, 'resendVerificationNotification'])->middleware(['auth', 'throttle:6,1'])->name('verification.send');
Route::get('/verify/{id}/{hash}', [Controllers\Auth\RegisterController::class, 'verify'])->middleware(['auth', 'signed', 'throttle:6,1'])->name('verification.verify');

Route::middleware(['auth', 'ensure-feature-enabled:email_verification'])->group(function () {
    Route::get('/about', [Controllers\AboutController::class, 'index'])->name('about');
    Route::post('/home/onboarding/dismiss', [Controllers\HomeController::class, 'dismissOnboarding'])->name('home.onboarding.dismiss');
    Route::get('/registered-user/company', [Controllers\CompanyController::class, 'createCompanyForRegisteredUser'])->name('registered-user.company.create');
    Route::post('/registered-user/company', [Controllers\CompanyController::class, 'storeCompanyForRegisteredUser'])->name('registered-user.company.store');
});

Route::middleware(['auth', 'ensure-feature-enabled:email_verification', 'fiscal-year-open'])->prefix('onboarding')->name('onboarding.')->group(function () {
    Route::get('/', [Controllers\OnboardingWizardController::class, 'show'])->name('wizard');
    Route::post('/steps', [Controllers\OnboardingWizardController::class, 'updateStep'])->name('steps.update');
    Route::post('/partners', [Controllers\OnboardingWizardController::class, 'storePartner'])->name('partners.store');
    Route::delete('/partners/{subject}', [Controllers\OnboardingWizardController::class, 'destroyPartner'])->name('partners.destroy');
});

Route::middleware(['auth', 'permission:access-super-admin-panel', 'ensure-feature-enabled:email_verification'])->prefix('management')->group(function () {
    Route::get('/', [Controllers\HomeController::class, 'managementDashboard'])->name('management.dashboard');
    Route::get('/activity-logs', [Controllers\Management\ActivityLogController::class, 'index'])
        ->middleware('permission:access-super-admin-panel|activity-logs.index')
        ->name('management.activity-logs.index');
    Route::get('/activity-logs/{activity}/details', [Controllers\Management\ActivityLogController::class, 'details'])
        ->middleware('permission:access-super-admin-panel|activity-logs.details')
        ->whereNumber('activity')->name('management.activity-logs.details');
    Route::get('/settings', [Controllers\AboutController::class, 'index'])->name('management.settings');
    Route::get('/external-mcp', [Controllers\Management\ExternalMcpController::class, 'index'])->name('management.external-mcp.index');
    Route::get('/external-mcp/create', [Controllers\Management\ExternalMcpController::class, 'create'])->name('management.external-mcp.create');
    Route::get('/external-mcp/{server}', [Controllers\Management\ExternalMcpController::class, 'show'])->name('management.external-mcp.show');
    Route::get('/external-mcp/{server}/edit', [Controllers\Management\ExternalMcpController::class, 'edit'])->name('management.external-mcp.edit');
    Route::post('/external-mcp', [Controllers\Management\ExternalMcpController::class, 'store'])->name('management.external-mcp.store');
    Route::put('/external-mcp/{server}', [Controllers\Management\ExternalMcpController::class, 'update'])->name('management.external-mcp.update');
    Route::delete('/external-mcp/{server}', [Controllers\Management\ExternalMcpController::class, 'destroy'])->name('management.external-mcp.destroy');
    Route::post('/external-mcp/{server}/sync', [Controllers\Management\ExternalMcpController::class, 'sync'])->name('management.external-mcp.sync');
    Route::put('/external-mcp/{server}/tools/{tool}', [Controllers\Management\ExternalMcpController::class, 'updateTool'])->name('management.external-mcp.tools.update');
    Route::post('/external-mcp/{server}/grants', [Controllers\Management\ExternalMcpController::class, 'grant'])->name('management.external-mcp.grants.store');
    Route::delete('/external-mcp/{server}/grants/{grant}', [Controllers\Management\ExternalMcpController::class, 'revoke'])->name('management.external-mcp.grants.destroy');
    Route::get('/ai-memory', [Controllers\Management\AiMemoryController::class, 'index'])->name('management.ai-memory.index');
    Route::get('/ai-memory/create', [Controllers\Management\AiMemoryController::class, 'create'])->name('management.ai-memory.create');
    Route::post('/ai-memory', [Controllers\Management\AiMemoryController::class, 'store'])->name('management.ai-memory.store');
    Route::get('/ai-memory/{memory}/edit', [Controllers\Management\AiMemoryController::class, 'edit'])->whereNumber('memory')->name('management.ai-memory.edit');
    Route::put('/ai-memory/{memory}', [Controllers\Management\AiMemoryController::class, 'update'])->whereNumber('memory')->name('management.ai-memory.update');
    Route::delete('/ai-memory/{memory}', [Controllers\Management\AiMemoryController::class, 'destroy'])->whereNumber('memory')->name('management.ai-memory.destroy');
    Route::get('/ai-settings', [Controllers\Management\AiSettingsController::class, 'index'])->name('management.ai-settings.index');
    Route::put('/ai-settings', [Controllers\Management\AiSettingsController::class, 'update'])->name('management.ai-settings.update');
    Route::get('/ai-usage', [Controllers\Management\AiUsageController::class, 'index'])->name('management.ai-usage.index');
    Route::get('/ai-usage/conversations/{conversation}', [Controllers\Management\AiUsageController::class, 'show'])->whereUuid('conversation')->name('management.ai-usage.show');
    Route::post('/ai-settings/test', [Controllers\Management\AiSettingsController::class, 'testConnection'])->name('management.ai-settings.test');
    Route::post('/ai-settings/rate-limits', [Controllers\Management\AiSettingsController::class, 'storeRateLimit'])->name('management.ai-settings.rate-limits.store');
    Route::delete('/ai-settings/rate-limits/{aiRateLimit}', [Controllers\Management\AiSettingsController::class, 'destroyRateLimit'])->name('management.ai-settings.rate-limits.destroy');
    Route::get('/users/{user}', [Controllers\Management\UserController::class, 'show'])->whereNumber('user')->name('users.show');
    Route::post('/users/{user}/verify', [Controllers\Management\UserController::class, 'verify'])->name('users.verify');

    Route::middleware('check-permission')->group(function () {
        Route::put('/settings', [Controllers\AboutController::class, 'updateGlobalConfigs'])->name('update-global-configs');
        Route::resource('permissions', Controllers\Management\PermissionController::class)->except(['show']);
        Route::resource('roles', Controllers\Management\RoleController::class)->except(['show']);
    });
});

Route::group(['middleware' => ['auth', 'ensure-employee', 'ensure-feature-enabled:email_verification', 'fiscal-year-open'], 'prefix' => 'employee-portal', 'as' => 'employee-portal.'], function () {
    Route::get('/employee', [Controllers\EmployeePortalController::class, 'employeeShow'])->name('employee.show');
    Route::get('/change-employee-information', [Controllers\EmployeePortalController::class, 'changeEmployeeInformation'])->name('change-employee-information');
    Route::put('/change-employee-information', [Controllers\EmployeePortalController::class, 'updateEmployeeInformation'])->name('update-employee-information');
    Route::get('/', [Controllers\EmployeePortalController::class, 'dashboard'])->name('dashboard');
    Route::get('/attendance-logs', [Controllers\EmployeePortalController::class, 'attendanceLogs'])->name('attendance-logs');
    Route::get('/monthly-attendances', [Controllers\EmployeePortalController::class, 'monthlyAttendances'])->name('monthly-attendances');
    Route::get('/monthly-attendances/{monthly_attendance}', [Controllers\EmployeePortalController::class, 'monthlyAttendanceShow'])->name('monthly-attendances.show');
    Route::get('/payrolls', [Controllers\EmployeePortalController::class, 'payrolls'])->name('payrolls');
    Route::get('/payrolls/{payroll}', [Controllers\EmployeePortalController::class, 'payrollShow'])->name('payrolls.show');
    Route::get('/personnel-requests', [Controllers\EmployeePortalController::class, 'personnelRequests'])->name('personnel-requests.index');
    Route::get('/personnel-requests/create', [Controllers\EmployeePortalController::class, 'createPersonnelRequest'])->name('personnel-requests.create');
    Route::post('/personnel-requests', [Controllers\EmployeePortalController::class, 'storePersonnelRequest'])->name('personnel-requests.store');
    Route::get('/personnel-requests/{personnel_request}/edit', [Controllers\EmployeePortalController::class, 'editPersonnelRequest'])->name('personnel-requests.edit');
    Route::put('/personnel-requests/{personnel_request}', [Controllers\EmployeePortalController::class, 'updatePersonnelRequest'])->name('personnel-requests.update');
    Route::delete('/personnel-requests/{personnel_request}', [Controllers\EmployeePortalController::class, 'destroyPersonnelRequest'])->name('personnel-requests.destroy');
});

Route::group(['middleware' => ['auth', 'check-permission', 'ensure-feature-enabled:email_verification', 'fiscal-year-open']], function () {
    Route::get('api-tokens', [Controllers\ApiTokenController::class, 'index'])->name('api-tokens.index');
    Route::get('api-tokens/create', [Controllers\ApiTokenController::class, 'create'])->name('api-tokens.create');
    Route::post('api-tokens', [Controllers\ApiTokenController::class, 'store'])->name('api-tokens.store');
    Route::delete('api-tokens/{tokenId}', [Controllers\ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');

    Route::get('change-company/{company}', [Controllers\CompanyController::class, 'setActiveCompany'])->name('change-company');
});

Route::middleware(['auth', 'permission:ai.use', 'ensure-feature-enabled:email_verification', 'fiscal-year-open'])->group(function () {
    Route::post('/ai/chat/stream', [Controllers\AiChatController::class, 'stream'])->name('ai.chat.stream');
    Route::get('/ai/chat/conversations', [Controllers\AiChatController::class, 'conversations'])->name('ai.chat.conversations');
    Route::post('/ai/chat/conversations/{conversation}/resume', [Controllers\AiChatController::class, 'resume'])->whereUuid('conversation')->name('ai.chat.resume');
    Route::post('/ai/chat/setup/review', [Controllers\AiChatController::class, 'reviewSetupWrite'])->name('ai.chat.setup.review');
    Route::post('/ai/chat/reset', [Controllers\AiChatController::class, 'reset'])->name('ai.chat.reset');
    Route::get('/ai/chat/memory', [Controllers\AiMemoryController::class, 'index'])->name('ai.chat.memory.index');
    Route::post('/ai/chat/memory', [Controllers\AiMemoryController::class, 'store'])->name('ai.chat.memory.store');
    Route::put('/ai/chat/memory/{memory}', [Controllers\AiMemoryController::class, 'update'])->whereNumber('memory')->name('ai.chat.memory.update');
    Route::delete('/ai/chat/memory/{memory}', [Controllers\AiMemoryController::class, 'destroy'])->whereNumber('memory')->name('ai.chat.memory.destroy');
});

Route::group(['middleware' => ['auth', 'check-permission', 'ensure-feature-enabled:email_verification', 'fiscal-year-open']], function () {

    Route::group(['prefix' => 'backups', 'as' => 'backups.'], function () {
        Route::get('/create', [Controllers\BackupController::class, 'create'])->name('create');
        Route::get('/upload', [Controllers\BackupController::class, 'upload'])->name('upload');
        Route::get('/document-files-size', [Controllers\BackupController::class, 'documentFilesSize'])->name('document-files-size');
        Route::post('/export', [Controllers\BackupController::class, 'export'])->name('export');
        Route::post('/import', [Controllers\BackupController::class, 'import'])->name('import');
    });
    Route::get('/', [Controllers\HomeController::class, 'index'])->name('home');
    Route::get('/home/summary/{metric}', [Controllers\HomeController::class, 'summaryMetric'])->name('home.summary');
    Route::post('/report', [Controllers\ReportEmailController::class, 'store'])->name('report');
    Route::get('subjects/search', [Controllers\SubjectController::class, 'search'])->name('subjects.search');
    Route::get('subjects/search-code', [Controllers\SubjectController::class, 'searchCode'])->name('subjects.search-code');
    Route::post('subjects/transfer', [Controllers\SubjectController::class, 'transferSubject'])->name('subjects.transfer');
    Route::resource('subjects', Controllers\SubjectController::class);
    Route::post('documents/{document}/change-status', [Controllers\DocumentController::class, 'changeStatus'])->name('documents.change-status');
    Route::post('documents/approve-all', [Controllers\DocumentController::class, 'approveAll'])->name('documents.approve-all');
    Route::get('documents/search-account-balance', [Controllers\DocumentController::class, 'searchAccountBalance'])->name('documents.search-account-balance');
    Route::get('documents/sort-numbers', [Controllers\DocumentController::class, 'sortNumbers'])->name('documents.sort-numbers');
    Route::post('documents/sort-numbers/start', [Controllers\DocumentController::class, 'startSorting'])->name('documents.sort-numbers.start');
    Route::post('documents/sort-numbers/process', [Controllers\DocumentController::class, 'processSorting'])->name('documents.sort-numbers.process');
    Route::get('documents/export', [Controllers\DocumentController::class, 'exportForm'])->name('documents.export');
    Route::post('documents/export', [Controllers\DocumentController::class, 'export'])->name('documents.export.download');
    Route::get('documents/import', [Controllers\DocumentController::class, 'importForm'])->name('documents.import');
    Route::post('documents/import', [Controllers\DocumentController::class, 'import'])->name('documents.import.store');
    Route::resource('documents', Controllers\DocumentController::class);
    Route::get('documents/{document}/print', [Controllers\DocumentController::class, 'print'])->name('documents.print');
    Route::post('documents/{document}/duplicate', [Controllers\DocumentController::class, 'duplicate'])->name('documents.duplicate');
    Route::post('documents/{document}/transfer', [Controllers\DocumentController::class, 'transfer'])->name('documents.transfer');

    Route::resource('transactions', Controllers\TransactionController::class)->only(['index', 'show']);
    Route::get('products/search-product-group', [Controllers\ProductController::class, 'searchProductGroup'])->name('products.search-product-group');
    Route::get('products/report', [Controllers\ProductController::class, 'report'])->name('products.report');
    Route::get('products/export', [Controllers\ProductController::class, 'export'])->name('products.export');
    Route::get('products/import', [Controllers\ProductController::class, 'importForm'])->name('products.import');
    Route::post('products/import', [Controllers\ProductController::class, 'import'])->name('products.import.store');
    Route::post('products/recalculate-quantity', [Controllers\ProductController::class, 'recalculateAllQuantities'])->name('products.recalculate-all-quantities')->withoutMiddleware('check-permission')->middleware('check-permission:products.recalculate-quantity');
    Route::post('products/{product}/recalculate-quantity', [Controllers\ProductController::class, 'recalculateQuantity'])->name('products.recalculate-quantity');
    Route::post('products/{product}/assign-warehouse', [Controllers\ProductController::class, 'assignWarehouse'])->name('products.assign-warehouse');
    Route::resource('products', Controllers\ProductController::class);
    Route::get('warehouses/transfer', [Controllers\WarehouseController::class, 'transferForm'])->name('warehouses.transfer');
    Route::get('warehouses/search-products', [Controllers\WarehouseController::class, 'searchProducts'])->name('warehouses.search-products');
    Route::post('warehouses/transfer', [Controllers\WarehouseController::class, 'transfer'])->name('warehouses.transfer.store');
    Route::post('warehouses/transfer-history/{transfer}/activate', [Controllers\WarehouseController::class, 'activateTransfer'])->name('warehouses.transfer-activate');
    Route::get('warehouses/transfer-history/{transfer}/conflicts', [Controllers\WarehouseController::class, 'transferConflicts'])->name('warehouses.transfer-conflicts');
    Route::get('warehouses/transfer-history/{transfer}/conflicts/{type}', [Controllers\WarehouseController::class, 'showMoreTransferConflictsByType'])
        ->whereIn('type', ['transfers', 'invoices', 'adjustments', 'costs'])->name('warehouses.transfer-conflicts.more');
    Route::post('warehouses/transfer-history/{transfer}/resolve', [Controllers\WarehouseController::class, 'resolveTransfer'])->name('warehouses.transfer-resolve');
    Route::delete('warehouses/transfer-history/{transfer}', [Controllers\WarehouseController::class, 'deleteTransfer'])->name('warehouses.transfer-destroy');
    Route::get('warehouses/transfer-history', [Controllers\WarehouseController::class, 'transferHistory'])->name('warehouses.transfer-history');
    Route::resource('warehouses', Controllers\WarehouseController::class);
    Route::resource('product-groups', Controllers\ProductGroupController::class);
    Route::get('services/search-service-group', [Controllers\ServiceController::class, 'searchServiceGroup'])->name('services.search-service-group');
    Route::get('services/export', [Controllers\ServiceController::class, 'export'])->name('services.export');
    Route::get('services/import', [Controllers\ServiceController::class, 'importForm'])->name('services.import');
    Route::post('services/import', [Controllers\ServiceController::class, 'import'])->name('services.import.store');
    Route::resource('services', Controllers\ServiceController::class);
    Route::resource('service-groups', Controllers\ServiceGroupController::class);
    Route::get('crm/dashboard', [Controllers\CrmDashboardController::class, 'index'])->name('crm.dashboard');
    Route::get('customers/export', [Controllers\CustomerController::class, 'export'])->name('customers.export');
    Route::get('customers/import', [Controllers\CustomerController::class, 'importForm'])->name('customers.import');
    Route::post('customers/import', [Controllers\CustomerController::class, 'import'])->name('customers.import.store');
    Route::resource('customers', Controllers\CustomerController::class);
    Route::resource('customer-groups', Controllers\CustomerGroupController::class);
    Route::get('bank-accounts/search-bank', [Controllers\BankAccountController::class, 'searchBank'])->name('bank-accounts.search-bank');
    Route::resource('bank-accounts', Controllers\BankAccountController::class);
    Route::resource('banks', Controllers\BankController::class);

    Route::resource('chequebooks', Controllers\ChequebookController::class)->names('chequebooks');
    Route::get('cheques/report', [Controllers\ChequeController::class, 'report'])->name('cheques.report');
    Route::post('cheques/{cheque}/transition/{action}', [Controllers\ChequeController::class, 'transition'])->name('cheques.transition');
    Route::resource('cheques', Controllers\ChequeController::class);

    Route::get('payments', [Controllers\PaymentController::class, 'index'])->name('payments.index');
    Route::post('payments/{payment}/change-status/{action}', [Controllers\PaymentController::class, 'changeStatus'])->whereIn('action', ['approve', 'reject', 'unapprove'])->name('payments.change-status');

    Route::prefix('inventory-adjustments')->name('inventory_adjustment.')->controller(Controllers\InventoryAdjustmentController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/create', 'create')->name('create');
        Route::get('/search-products', 'searchProducts')->name('search-products');
        Route::get('/edit/search-products', 'searchProducts')->name('edit-search-products');
        Route::post('/', 'store')->name('store');
        Route::get('/{adjustment}', 'show')->name('show');
        Route::get('/{adjustment}/edit', 'edit')->name('edit');
        Route::put('/{adjustment}', 'update')->name('update');
        Route::delete('/{adjustment}', 'destroy')->name('destroy');
        Route::post('/{adjustment}/approve', 'approve')->name('approve');
        Route::post('/{adjustment}/unapprove', 'unapprove')->name('unapprove');
        Route::get('/{adjustment}/attachment', 'download')->name('attachment');
    });

    Route::get('invoices/all', [Controllers\InvoiceController::class, 'all'])->name('invoices.all');
    Route::get('invoices/dashboard', [Controllers\InvoiceDashboardController::class, 'index'])->name('invoices.dashboard');
    Route::get('invoices/search/{invoice_type}', [Controllers\InvoiceController::class, 'search'])->name('invoices.search');
    Route::get('invoices/get-items/{invoice}', [Controllers\InvoiceController::class, 'getItems'])->name('invoices.get-items');
    Route::get('invoices/search-customer', [Controllers\InvoiceController::class, 'searchCustomer'])->name('invoices.search-customer');
    Route::get('invoices/search-product-service', [Controllers\InvoiceController::class, 'searchProductService'])->name('invoices.search-product-service');

    Route::get('invoices/inactive', [Controllers\InvoiceController::class, 'inactiveInvoices'])->name('invoices.inactive');
    Route::post('invoices/inactive/approve', [Controllers\InvoiceController::class, 'approveInactiveInvoices'])->name('invoices.inactive.approve');
    Route::get('invoices/export', [Controllers\InvoiceController::class, 'export'])->name('invoices.export');
    Route::get('invoices/sort-numbers/preview', [Controllers\InvoiceController::class, 'previewSortNumbers'])->name('invoices.sort-numbers.preview');
    Route::post('invoices/sort-numbers', [Controllers\InvoiceController::class, 'sortNumbers'])->name('invoices.sort-numbers');
    Route::prefix('invoices')->group(function () {
        Route::get('ancillary-costs/search-customer', [Controllers\AncillaryCostController::class, 'searchCustomer'])->name('ancillary-costs.search-customer');
        Route::get('ancillary-costs/search-invoice', [Controllers\AncillaryCostController::class, 'searchInvoice'])->name('ancillary-costs.search-invoice');
        Route::get('ancillary-costs/get-products/{invoice_id}', [Controllers\AncillaryCostController::class, 'getBuyInvoiceProducts'])->name('ancillary-costs.get-products');
        Route::post('ancillary-costs/{ancillary_cost}/change-status/{status}', [Controllers\AncillaryCostController::class, 'changeStatus'])->name('ancillary-costs.change-status');
        Route::get('ancillary-costs/', [Controllers\AncillaryCostController::class, 'index'])->name('ancillary-costs.index');
        Route::get('{invoice}/ancillary-costs/create', [Controllers\AncillaryCostController::class, 'create'])->name('invoices.ancillary-costs.create');
        Route::post('{invoice}/ancillary-costs', [Controllers\AncillaryCostController::class, 'store'])->name('invoices.ancillary-costs.store');
        Route::get('{invoice}/ancillary-costs/{ancillary_cost}', [Controllers\AncillaryCostController::class, 'show'])->name('invoices.ancillary-costs.show');
        Route::get('{invoice}/ancillary-costs/{ancillary_cost}/edit', [Controllers\AncillaryCostController::class, 'edit'])->name('invoices.ancillary-costs.edit');
        Route::put('{invoice}/ancillary-costs/{ancillary_cost}', [Controllers\AncillaryCostController::class, 'update'])->name('invoices.ancillary-costs.update');
        Route::delete('{invoice}/ancillary-costs/{ancillary_cost}', [Controllers\AncillaryCostController::class, 'destroy'])->name('invoices.ancillary-costs.destroy');
    });
    Route::get('invoices/moadian-histories', [Controllers\MoadianHistoryController::class, 'index'])->name('invoices.moadian-histories.index');
    Route::resource('invoices', Controllers\InvoiceController::class);
    Route::patch('invoices/{invoice}/bookmark', [Controllers\InvoiceController::class, 'updateBookmark'])->name('invoices.bookmark');
    Route::get('invoices/{invoice}/moadian-histories', [Controllers\MoadianHistoryController::class, 'show'])->name('invoices.moadian-histories.show');
    Route::post('invoices/{invoice}/send-moadian', [Controllers\InvoiceController::class, 'sendMoadian'])->name('invoices.send-moadian');
    Route::post('invoices/{invoice}/moadian-check-status', [Controllers\MoadianHistoryController::class, 'checkStatus'])->name('invoices.moadian-check-status');
    Route::get('invoices/{invoice}/conflicts', [Controllers\InvoiceController::class, 'conflicts'])->name('invoices.conflicts');
    Route::get('invoices/{invoice}/conflicts/{type}', [Controllers\InvoiceController::class, 'showMoreConflictsByType'])->name('invoices.conflicts.more');
    Route::post('invoices/{invoice}/group-action', [Controllers\InvoiceController::class, 'groupAction'])->name('invoices.group-action');
    Route::get('invoices/{invoice}/print', [Controllers\InvoiceController::class, 'print'])->name('invoices.print');
    Route::get('invoices/{invoice}/void', [Controllers\InvoiceController::class, 'showVoidForm'])->name('invoices.void-form');
    Route::post('invoices/{invoice}/void', [Controllers\InvoiceController::class, 'voidInvoice'])->name('invoices.void');
    Route::post('invoices/{invoice}/approve-inactive', [Controllers\InvoiceController::class, 'approveInactive'])->name('invoices.approve');
    Route::post('invoices/{invoice}/change-status/{status}', [Controllers\InvoiceController::class, 'changeStatus'])->name('invoices.change-status');
    Route::post('invoices/{invoice}/payments', [Controllers\PaymentController::class, 'store'])->name('payments.store');
    Route::get('invoices/{invoice}/payments/subjects', [Controllers\PaymentController::class, 'searchSubjects'])->name('payments.search-subjects');
    Route::post('invoices/{invoice}/payments/cheque', [Controllers\PaymentController::class, 'storeCheque'])->name('payments.store-cheque');
    Route::put('invoices/{invoice}/payments/{payment}', [Controllers\PaymentController::class, 'update'])->name('payments.update');
    Route::delete('invoices/{invoice}/payments/{payment}', [Controllers\PaymentController::class, 'destroy'])->name('payments.destroy');
    Route::post('invoices/{invoice}/transfer', [Controllers\InvoiceController::class, 'transfer'])->name('invoices.transfer');
    Route::group(['prefix' => 'management'], function () {
        Route::post('companies/{fiscalYear}/test-moadian-connection', [Controllers\CompanyController::class, 'testMoadianConnection'])->name('companies.test-moadian-connection');
        Route::resource('fiscal-years', Controllers\FiscalYearController::class);
        Route::resource('companies', Controllers\CompanyController::class);
        Route::post('companies/close-fiscal-year/{fiscalYear}', [Controllers\CompanyController::class, 'closeFiscalYear'])->name('companies.close-fiscal-year');
        Route::get('companies/{fiscalYear}/closing-wizard', [Controllers\CompanyController::class, 'closingWizard'])->name('companies.closing-wizard');
        Route::post('companies/{fiscalYear}/closing-wizard/step1', [Controllers\CompanyController::class, 'closingWizardStep1'])->name('companies.closing-wizard.step1');
        Route::post('companies/{fiscalYear}/closing-wizard/step3', [Controllers\CompanyController::class, 'closingWizardStep3'])->name('companies.closing-wizard.step3');
        Route::post('companies/{fiscalYear}/closing-wizard/recalculate', [Controllers\CompanyController::class, 'recalculateClosingDocument'])->name('companies.closing-wizard.recalculate');
        Route::post('companies/{fiscalYear}/closing-wizard/recreate-opening', [Controllers\CompanyController::class, 'recreateOpeningDocument'])->name('companies.closing-wizard.recreate-opening');
        Route::post('users/{user}/create-employee', [Controllers\Management\UserController::class, 'createEmployee'])
            ->name('users.create-employee');
        Route::post('users/{user}/impersonate', [Controllers\Management\UserController::class, 'impersonate'])
            ->name('users.impersonate');
        Route::resource('users', Controllers\Management\UserController::class)->except(['show']);
        Route::resource('configs', Controllers\ConfigController::class);
    });

    Route::group(['prefix' => 'hr', 'as' => 'hr.'], function () {
        Route::get('employees/export', [Controllers\EmployeeController::class, 'export'])->name('employees.export');
        Route::resource('employees', Controllers\EmployeeController::class);
        Route::resource('organization-units', Controllers\OrganizationUnitController::class);
        Route::resource('org-charts', Controllers\OrgChartController::class);
        Route::resource('personnel-requests', Controllers\PersonnelRequestController::class);
        Route::patch('personnel-requests/{personnel_request}/approve', [Controllers\PersonnelRequestController::class, 'approve'])->name('personnel-requests.approve');
        Route::patch('personnel-requests/{personnel_request}/reject', [Controllers\PersonnelRequestController::class, 'reject'])->name('personnel-requests.reject');
    });

    Route::group(['prefix' => 'attendance', 'as' => 'attendance.'], function () {
        Route::resource('attendance-logs', Controllers\AttendanceLogController::class)->except(['show']);
        Route::get('attendance-logs/{attendance_log}', [Controllers\AttendanceLogController::class, 'show'])->name('attendance-logs.show');
        Route::post('attendance-logs/{attendance_log}/recalculate', [Controllers\AttendanceLogController::class, 'recalculate'])->name('attendance-logs.recalculate');
        Route::get('attendance-logs-bulk/create', [Controllers\AttendanceLogController::class, 'bulkCreate'])->name('attendance-logs.bulk-create');
        Route::get('attendance-logs-bulk/search-employee', [Controllers\AttendanceLogController::class, 'searchEmployee'])->name('attendance-logs.search-employee');
        Route::post('attendance-logs-bulk', [Controllers\AttendanceLogController::class, 'bulkStore'])->name('attendance-logs.bulk-store');
        Route::get('attendance-logs-import', [Controllers\AttendanceLogController::class, 'importForm'])->name('attendance-logs.import');
        Route::post('attendance-logs-import/preview', [Controllers\AttendanceLogController::class, 'importPreview'])->name('attendance-logs.import.preview');
        Route::post('attendance-logs-import', [Controllers\AttendanceLogController::class, 'importStore'])->name('attendance-logs.import.store');
        Route::post('monthly-attendances/{monthly_attendance}/attendance-logs/recalculate', [Controllers\AttendanceLogController::class, 'recalculateAll'])->name('attendance-logs.recalculate-all');
        Route::post('monthly-attendances/{monthly_attendance}/recalculate', [Controllers\MonthlyAttendanceController::class, 'recalculate'])->name('monthly-attendances.recalculate');
        Route::post('monthly-attendances/{monthly_attendance}/payroll', [Controllers\PayrollController::class, 'store'])->name('monthly-attendances.payroll.store');
        Route::get('monthly-attendances-bulk/create', [Controllers\MonthlyAttendanceController::class, 'bulkCreate'])->name('monthly-attendances.bulk-create');
        Route::post('monthly-attendances-bulk', [Controllers\MonthlyAttendanceController::class, 'bulkStore'])->name('monthly-attendances.bulk-store');
        Route::resource('monthly-attendances', Controllers\MonthlyAttendanceController::class);
        Route::resource('work-shifts', Controllers\WorkShiftController::class)->except(['show']);
    });

    Route::group(['prefix' => 'salary', 'as' => 'salary.'], function () {
        Route::get('payrolls/dashboard', [Controllers\PayrollController::class, 'dashboard'])->name('payrolls.dashboard');
        Route::resource('tax-slabs', Controllers\TaxSlabController::class);
        Route::resource('work-sites', Controllers\WorkSiteController::class)->except(['show']);
        Route::resource('work-site-contracts', Controllers\WorkSiteContractController::class)->except(['show']);
        Route::resource('public-holidays', Controllers\PublicHolidayController::class)->except(['show']);
        Route::resource('payroll-elements', Controllers\PayrollElementController::class)->except(['show']);
        Route::resource('salary-decrees', Controllers\SalaryDecreeController::class)->except(['show']);
        Route::patch('payrolls/{payroll}/submit-for-approval', [Controllers\PayrollController::class, 'submitForApproval'])->name('payrolls.transition.draft-to-pending-manager-approval');
        Route::patch('payrolls/{payroll}/approve', [Controllers\PayrollController::class, 'approve'])->name('payrolls.transition.pending-manager-approval-to-approved');
        Route::patch('payrolls/{payroll}/mark-paid', [Controllers\PayrollController::class, 'markPaid'])->name('payrolls.transition.approved-to-paid');
        Route::get('payrolls/{payroll}', [Controllers\PayrollController::class, 'show'])->name('payrolls.show');
        Route::get('payrolls', [Controllers\PayrollController::class, 'index'])->name('payrolls.index');
        Route::delete('payrolls/{payroll}', [Controllers\PayrollController::class, 'destroy'])->name('payrolls.destroy');
        Route::get('payroll-items/{payroll_item}/edit', [Controllers\PayrollController::class, 'editItem'])->name('payroll-items.edit');
        Route::put('payroll-items/{payroll_item}', [Controllers\PayrollController::class, 'updateItem'])->name('payroll-items.update');
    });
    Route::get('warehouse/dashboard', [Controllers\WarehouseDashboardController::class, 'index'])->name('warehouse.dashboard');

    Route::get('commercial-ledgers', [Controllers\CommercialLedgerController::class, 'index'])->name('commercial-ledgers.index');
    Route::post('commercial-ledgers', [Controllers\CommercialLedgerController::class, 'store'])->name('commercial-ledgers.store');
    Route::get('commercial-ledgers/{commercialLedger}', [Controllers\CommercialLedgerController::class, 'show'])->name('commercial-ledgers.show');
    Route::get('commercial-ledgers/{commercialLedger}/download', [Controllers\CommercialLedgerController::class, 'download'])->name('commercial-ledgers.download');
    Route::delete('commercial-ledgers/{commercialLedger}', [Controllers\CommercialLedgerController::class, 'destroy'])->name('commercial-ledgers.destroy');

    Route::get('monthly-budgets', [Controllers\MonthlyBudgetController::class, 'index'])->name('budgets.index');
    Route::get('monthly-budgets/subjects/search/{month}/{scope?}', [Controllers\MonthlyBudgetController::class, 'searchSubjects'])->name('budgets.search-subjects');
    Route::put('monthly-budgets', [Controllers\MonthlyBudgetController::class, 'store'])->name('budgets.store');
    Route::post('monthly-budgets/rollover', [Controllers\MonthlyBudgetController::class, 'rollover'])->name('budgets.rollover');
    Route::delete('monthly-budgets/{monthlyBudget}', [Controllers\MonthlyBudgetController::class, 'destroy'])->name('budgets.destroy');

    Route::group(['prefix' => 'reports', 'as' => 'reports.'], function () {
        Route::get('ledger', [Controllers\ReportsController::class, 'ledger'])->name('ledger');
        Route::get('journal', [Controllers\ReportsController::class, 'journal'])->name('journal');
        Route::get('sub-ledger', [Controllers\ReportsController::class, 'subLedger'])->name('sub-ledger');
        Route::get('trial-balance', [Controllers\ReportsController::class, 'trialBalance'])->name('trial-balance');
        Route::get('trial-balance.print', [Controllers\ReportsController::class, 'printTrialBalance'])->name('trial-balance.print');
        Route::get('trial-balance/export-csv', [Controllers\ReportsController::class, 'exportTrialBalanceCsv'])->name('trial-balance.export-csv');
        Route::get('inventory-turnover', [Controllers\ReportsController::class, 'inventoryTurnover'])->name('inventory-turnover');
        Route::get('inventory-turnover/pdf', [Controllers\ReportsController::class, 'inventoryTurnoverPdf'])->name('inventory-turnover.pdf');
        Route::get('documents', [Controllers\ReportsController::class, 'documents'])->name('documents');
        Route::get('result', [Controllers\ReportsController::class, 'result'])->name('result');
        Route::post('documents/export', [Controllers\DocumentController::class, 'export'])->name('documents.export');
        Route::get('cost-income', [Controllers\CostIncomeController::class, 'index'])->name('cost-income');
        Route::get('/company-overview', [Controllers\ReportsController::class, 'companyOverview'])->name('company-overview');
        Route::group(['prefix' => 'company-overview', 'as' => 'company-overview.'], function () {
            Route::get('/cash-banks', [Controllers\ReportsController::class, 'cashAndBanksBalances'])->name('cash-banks');
            Route::get('/bank-account', [Controllers\ReportsController::class, 'bankAccount'])->name('bank-account');
            Route::post('/seed-demo-data', [Controllers\ReportsController::class, 'seedDemoData'])->name('seed-demo-data');
            Route::post('/refresh-database', [Controllers\ReportsController::class, 'refreshDatabase'])->name('refresh-database');
        });
    });

    Route::group(['prefix' => 'invoices', 'as' => 'invoices.index'], function () {
        Route::get('', [Controllers\InvoiceController::class, 'index']);
    });

    Route::prefix('customers/{customer}/comments')->as('comments.')->controller(Controllers\CommentController::class)->group(function () {
        Route::get('', 'index')->name('index');
        Route::get('create', 'create')->name('create');
        Route::post('', 'store')->name('store');
        Route::get('{comment}/edit', 'edit')->name('edit');
        Route::put('{comment}', 'update')->name('update');
        Route::delete('{comment}', 'destroy')->name('destroy');
    });

    Route::prefix('documents/{document}/files')->as('documents.files.')->controller(Controllers\DocumentFileController::class)->group(function () {
        Route::get('create', 'create')->name('create');
        Route::post('store', 'store')->name('store');
        Route::get('{documentFile}/edit', 'edit')->name('edit');
        Route::put('{documentFile}', 'update')->name('update');
        Route::delete('{documentFile}', 'destroy')->name('destroy');
        Route::get('{documentFile}/view', 'view')->name('view');
        Route::get('{documentFile}/download', 'download')->name('download');
    });
});

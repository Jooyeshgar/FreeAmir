---
title: "ساختار پروژه امیر"
description: "پوشه‌ها، لایه‌های لاراول و محل منطق دامنه و تست‌های امیر را بشناسید."
---

# ساختار پروژه امیر

این راهنما ساختار کلی پروژه امیر و نحوه سازماندهی کدها را توضیح می‌دهد.

## 🏗️ ساختار کلی پروژه

امیر بر اساس **Laravel Framework** پیاده‌سازی شده و از معماری **MVC** پیروی می‌کند.

```
FreeAmir/
├── app/                   # منطق اصلی اپلیکیشن
│   ├── Console/           # دستورات Artisan سفارشی
│   ├── Enums/             # انواع داده‌های ثابت
│   ├── Helpers/           # توابع کمکی
│   ├── Http/              # کنترلرها، میدلویرها و درخواست‌ها
│   ├── Models/            # مدل‌های Eloquent
│   ├── Providers/         # ارائه‌دهندگان سرویس
│   ├── Services/          # منطق کسب‌وکار پیچیده
│   └── View/              # کامپوننت‌های View
├── config/                # فایل‌های پیکربندی
├── database/              # مایگریشن‌ها و سیدرها
├── docs/                  # مستندات پروژه
├── public/                # فایل‌های عمومی
├── resources/             # ویوها، CSS، JS
├── routes/                # تعریف مسیرها
├── storage/               # فایل‌های موقت و لاگ‌ها
├── tests/                 # تست‌های خودکار
└── vendor/                # پکیج‌های Composer
```


## 📂 توضیح مسیرهای اصلی

### مسیر `app/` - هسته اپلیکیشن

#### `Console/Commands/`
دستورات سفارشی Artisan برای عملیات خاص:

```bash
# نمونه: دستورهای مدیریت سال مالی
php artisan fiscal-year:export 1
php artisan fiscal-year:import data.json 1404 --name="شرکت نمونه"
```

در نمونهٔ خروجی‌گیری، `1` شناسهٔ سال مالی است؛ نمونهٔ واردسازی شرکت و سال مالی جدید می‌سازد. پس از واردسازی، دسترسی کاربران به سال مالی جدید را از بخش مدیریت کاربران تخصیص دهید.

#### `Enums/`
انواع داده‌های ثابت پروژه:

```php
// app/Enums/FiscalYearSection.php
enum FiscalYearSection: string
{
    case SUBJECTS = 'subjects';
    case CUSTOMERS = 'customers';
    case PRODUCTS = 'products';
    // ...
}
```

#### `Helpers/`
توابع کمکی عمومی:

- فایل `helpers.php` - توابع عمومی
- فایل `jdf.php` - توابع تبدیل تاریخ فارسی
- فایل `NumberToWordHelper.php` - تبدیل عدد به حروف

#### `Http/`
لایه HTTP اپلیکیشن:

```
Http/
├── Controllers/          # کنترلرها
│   ├── Auth/             # احراز هویت
│   ├── Management/       # مدیریت کاربران و نقش‌ها
│   ├── DocumentController.php
│   ├── InvoiceController.php
│   └── ...
├── Middleware/           # میدلویرها
├── Requests/             # اعتبارسنجی درخواست‌ها
└── Kernel.php            # تنظیمات HTTP
```

#### `Models/`
مدل‌های Eloquent موجود در همین پوشه منطق داده را مدیریت می‌کنند. مهم‌ترین فایل‌ها عبارت‌اند از:

- مدل `Document.php` – مدیریت اسناد حسابداری و ارتباط آن‌ها با تراکنش‌ها.
- مدل `Transaction.php` – ثبت تراکنش‌های مرتبط با اسناد و سناریوهای فروش.
- مدل `Subject.php` – ساختار درختی سرفصل‌ها و روابط والد/فرزند آن‌ها.
- مدل `Company.php` – اطلاعات هویت کسب‌وکار و رابطه با سال‌های مالی.
- مدل `FiscalYear.php` – سال مالی یک شرکت، وضعیت بستن دوره و سندهای اختتامیه/افتتاحیه.
- مدل `User.php` – کاربران سیستم و رابطه دسترسی به سال‌های مالی.
- مدل‌های `Customer.php` و `CustomerGroup.php` – مدیریت مشتریان و گروه‌بندی آن‌ها.
- مدل‌های `Product.php` و `ProductGroup.php` – کالاها و گروه‌های کالایی.
- مدل‌های `Invoice.php` و `InvoiceItem.php` – فاکتورهای فروش و اقلامشان.
- مدل‌های `Bank.php`، `BankAccount.php`، `Cheque.php` و `ChequeHistory.php` – مدیریت اطلاعات بانکی و چک‌ها.
- مدل‌های `Config.php` و `Payment.php` – پیکربندی سیستم و پرداخت‌ها.

زیرپوشه `Scopes/` شامل `FiscalYearScope.php` است که مدل‌های وابسته را به شناسه سال مالی فعال محدود می‌کند. شناسه فعال از `getActiveFiscalYear()` خوانده می‌شود؛ این helper از پیکربندی درخواست یا کوکی `active-fiscal-year-id` استفاده می‌کند. تخصیص دسترسی کاربران به سال‌های مالی از رابطه چندبه‌چند `fiscal_year_user` انجام می‌شود. شرکت و سال مالی موجودیت‌های جدا هستند: هر `FiscalYear` به یک `Company` تعلق دارد و شرکت می‌تواند چند سال مالی داشته باشد.

#### `Services/`
منطق کسب‌وکار پیچیده:

```php
// app/Services/DocumentService.php
class DocumentService
{
    public static function createDocument(User $user, array $data, array $transactions)
    {
        // منطق ایجاد سند با کنترل موازنه
    }
}

// app/Services/FiscalYearService.php
class FiscalYearService
{
    public static function exportData($fiscalYearId, array $sections)
    {
        // خروجی گرفتن داده‌های سال مالی
    }
}
```

## 🎛️ پیکربندی (`config/`)

فایل‌های پیکربندی مهم:

```php
// config/app.php - تنظیمات کلی
'locale' => 'fa',  // زبان پیش‌فرض فارسی

// config/database.php - تنظیمات پایگاه داده
'default' => env('DB_CONNECTION', 'mysql'),

// config/permission.php - تنظیمات نقش‌ها و مجوزها
```

## 📊 پایگاه داده (`database/`)

### `migrations/`
تعریف ساختار جداول:

```php
// Example: مایگریشن جدول documents
Schema::create('documents', function (Blueprint $table) {
    $table->id();
    $table->decimal('number', 16, 2)->nullable();
    $table->string('title')->nullable();
    $table->date('date')->nullable();
    $table->date('approved_at')->nullable();
    $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
    $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
    $table->foreignId('fiscal_year_id')->nullable()->constrained('fiscal_years')->nullOnDelete();
    $table->timestamps();
});
```

### `seeders/`
داده‌های اولیه:

- فایل `DatabaseSeeder.php` - داده‌های ضروری سیستم
- فایل `DemoSeeder.php` - داده‌های نمایشی

## 🎨 منابع (`resources/`)

### `views/`
قالب‌های Blade:

```
views/
├── layouts/              # قالب‌های اصلی
├── documents/            # صفحات مربوط به اسناد
├── reports/              # صفحات گزارش‌ها
├── auth/                 # صفحات احراز هویت
└── components/           # کامپوننت‌های قابل استفاده مجدد
```

### فایل‌های `js/` و `css/`
فایل‌های JavaScript و CSS با Vite مدیریت می‌شوند.

## 🛣️ مسیریابی (`routes/`)

### `web.php`
مسیرهای وب اپلیکیشن:

```php
<?php

use App\Http\Controllers;
use Illuminate\Support\Facades\Route;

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
    Route::get('/registered-user/company', [Controllers\CompanyController::class, 'createCompanyForRegisteredUser'])->name('registered-user.company.create');
    Route::post('/registered-user/company', [Controllers\CompanyController::class, 'storeCompanyForRegisteredUser'])->name('registered-user.company.store');
});

Route::middleware(['auth', 'permission:access-super-admin-panel', 'ensure-feature-enabled:email_verification'])->prefix('management')->group(function () {
    Route::get('/', [Controllers\HomeController::class, 'managementDashboard'])->name('management.dashboard');
    Route::get('/activity-logs', [Controllers\Management\ActivityLogController::class, 'index'])->name('management.activity-logs.index');
    Route::get('/settings', [Controllers\AboutController::class, 'index'])->name('management.settings');
    Route::get('/users/{user}', [Controllers\Management\UserController::class, 'show'])->whereNumber('user')->name('users.show');
    Route::post('/users/{user}/verify', [Controllers\Management\UserController::class, 'verify'])->name('users.verify');

    Route::middleware('check-permission')->group(function () {
        Route::put('/settings', [Controllers\AboutController::class, 'updateGlobalConfigs'])->name('update-global-configs');
        Route::resource('permissions', Controllers\Management\PermissionController::class)->except(['show']);
        Route::resource('roles', Controllers\Management\RoleController::class)->except(['show']);
    });
});

Route::group(['middleware' => ['auth', 'ensure-employee', 'ensure-feature-enabled:email_verification'], 'prefix' => 'employee-portal', 'as' => 'employee-portal.'], function () {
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

Route::group(['middleware' => ['auth', 'check-permission', 'ensure-feature-enabled:email_verification']], function () {
    Route::get('api-tokens', [Controllers\ApiTokenController::class, 'index'])->name('api-tokens.index');
    Route::get('api-tokens/create', [Controllers\ApiTokenController::class, 'create'])->name('api-tokens.create');
    Route::post('api-tokens', [Controllers\ApiTokenController::class, 'store'])->name('api-tokens.store');
    Route::delete('api-tokens/{tokenId}', [Controllers\ApiTokenController::class, 'destroy'])->name('api-tokens.destroy');

    Route::get('change-company/{company}', [Controllers\CompanyController::class, 'setActiveCompany'])->name('change-company');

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
    Route::get('documents/{document}/duplicate', [Controllers\DocumentController::class, 'duplicate'])->name('documents.duplicate');
    Route::post('documents/{document}/transfer', [Controllers\DocumentController::class, 'transfer'])->name('documents.transfer');

    Route::resource('transactions', Controllers\TransactionController::class)->only(['index', 'show']);
    Route::get('products/search-product-group', [Controllers\ProductController::class, 'searchProductGroup'])->name('products.search-product-group');
    Route::get('products/report', [Controllers\ProductController::class, 'report'])->name('products.report');
    Route::get('products/export', [Controllers\ProductController::class, 'export'])->name('products.export');
    Route::get('products/import', [Controllers\ProductController::class, 'importForm'])->name('products.import');
    Route::post('products/import', [Controllers\ProductController::class, 'import'])->name('products.import.store');
    Route::resource('products', Controllers\ProductController::class);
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

    Route::get('invoices/search/{invoice_type}', [Controllers\InvoiceController::class, 'search'])->name('invoices.search');
    Route::get('invoices/get-items/{invoice}', [Controllers\InvoiceController::class, 'getItems'])->name('invoices.get-items');
    Route::get('invoices/search-customer', [Controllers\InvoiceController::class, 'searchCustomer'])->name('invoices.search-customer');
    Route::get('invoices/search-product-service', [Controllers\InvoiceController::class, 'searchProductService'])->name('invoices.search-product-service');

    Route::get('invoices/inactive', [Controllers\InvoiceController::class, 'inactiveInvoices'])->name('invoices.inactive');
    Route::post('invoices/inactive/approve', [Controllers\InvoiceController::class, 'approveInactiveInvoices'])->name('invoices.inactive.approve');
    Route::get('invoices/export', [Controllers\InvoiceController::class, 'export'])->name('invoices.export');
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
    Route::get('invoices/create', [Controllers\InvoiceController::class, 'create'])->name('invoices.create.select');
    Route::get('invoices/{invoice_type}/create', [Controllers\InvoiceController::class, 'create'])
        ->whereIn('invoice_type', array_diff(\App\Enums\InvoiceType::valueNames(), [\App\Enums\InvoiceType::VOID->valueName()]))
        ->name('invoices.create');
    Route::post('invoices/{invoice_type}', [Controllers\InvoiceController::class, 'store'])
        ->whereIn('invoice_type', array_diff(\App\Enums\InvoiceType::valueNames(), [\App\Enums\InvoiceType::VOID->valueName(), \App\Enums\InvoiceType::INVENTORY_ADJUSTMENT->valueName()]))
        ->name('invoices.store');
    Route::get('invoices/{invoice_type}/{invoice}/edit', [Controllers\InvoiceController::class, 'edit'])
        ->whereIn('invoice_type', \App\Enums\InvoiceType::valueNames())
        ->name('invoices.edit');
    Route::get('invoices/{invoice_type}/{invoice}', [Controllers\InvoiceController::class, 'show'])
        ->whereIn('invoice_type', \App\Enums\InvoiceType::valueNames())
        ->whereNumber('invoice')
        ->name('invoices.show');
    Route::match(['put', 'patch'], 'invoices/{invoice_type}/{invoice}', [Controllers\InvoiceController::class, 'update'])
        ->whereIn('invoice_type', \App\Enums\InvoiceType::valueNames())
        ->whereNumber('invoice')
        ->name('invoices.update');
    Route::delete('invoices/{invoice_type}/{invoice}', [Controllers\InvoiceController::class, 'destroy'])
        ->whereIn('invoice_type', \App\Enums\InvoiceType::valueNames())
        ->whereNumber('invoice')
        ->name('invoices.destroy');
    Route::get('invoices/{invoice_type?}/{service_buy?}', [Controllers\InvoiceController::class, 'index'])
        ->whereIn('invoice_type', \App\Enums\InvoiceType::valueNames())->where('service_buy', 'service_buy')->name('invoices.index');
    Route::get('invoices/{invoice}/moadian-histories', [Controllers\MoadianHistoryController::class, 'show'])->name('invoices.moadian-histories.show');
    Route::post('invoices/{invoice}/send-moadian', [Controllers\InvoiceController::class, 'sendMoadian'])->name('invoices.send-moadian');
    Route::post('invoices/{invoice}/moadian-check-status', [Controllers\MoadianHistoryController::class, 'checkStatus'])->name('invoices.moadian-check-status');
    Route::get('invoices/{invoice}/conflicts', [Controllers\InvoiceController::class, 'conflicts'])->name('invoices.conflicts');
    Route::get('invoices/{invoice}/conflicts/{type}', [Controllers\InvoiceController::class, 'showMoreConflictsByType'])->name('invoices.conflicts.more');
    Route::post('invoices/{invoice}/group-action', [Controllers\InvoiceController::class, 'groupAction'])->name('invoices.group-action');
    Route::get('invoices/{invoice}/print', [Controllers\InvoiceController::class, 'print'])->name('invoices.print');
    Route::get('invoices/{invoice}/void', [Controllers\InvoiceController::class, 'showVoidForm'])->name('invoices.void-form');
    Route::post('invoices/{invoice}/void', [Controllers\InvoiceController::class, 'voidInvoice'])->name('invoices.void');
    Route::post('invoices/{invoice}/change-status/{status}', [Controllers\InvoiceController::class, 'changeStatus'])->name('invoices.change-status');
    Route::post('invoices/{invoice}/payments', [Controllers\PaymentController::class, 'store'])->name('payments.store');
    Route::post('invoices/{invoice}/payments/cheque', [Controllers\PaymentController::class, 'storeCheque'])->name('payments.store-cheque');
    Route::delete('invoices/{invoice}/payments/{payment}', [Controllers\PaymentController::class, 'destroy'])->name('payments.destroy');
    Route::get('payments', [Controllers\PaymentController::class, 'index'])->name('payments.index');
    Route::post('payments/{payment}/change-status/{action}', [Controllers\PaymentController::class, 'changeStatus'])
        ->whereIn('action', ['approve', 'reject', 'unapprove'])->name('payments.change-status');
    Route::post('invoices/{invoice}/transfer', [Controllers\InvoiceController::class, 'transfer'])->name('invoices.transfer');
    Route::group(['prefix' => 'management'], function () {
        Route::resource('companies', Controllers\CompanyController::class);
        Route::post('companies/close-fiscal-year/{company}', [Controllers\CompanyController::class, 'closeFiscalYear'])->name('companies.close-fiscal-year');
        Route::get('companies/{company}/closing-wizard', [Controllers\CompanyController::class, 'closingWizard'])->name('companies.closing-wizard');
        Route::post('companies/{company}/closing-wizard/step1', [Controllers\CompanyController::class, 'closingWizardStep1'])->name('companies.closing-wizard.step1');
        Route::post('companies/{company}/closing-wizard/step3', [Controllers\CompanyController::class, 'closingWizardStep3'])->name('companies.closing-wizard.step3');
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

    Route::group(['prefix' => 'reports', 'as' => 'reports.'], function () {
        Route::get('ledger', [Controllers\ReportsController::class, 'ledger'])->name('ledger');
        Route::get('journal', [Controllers\ReportsController::class, 'journal'])->name('journal');
        Route::get('sub-ledger', [Controllers\ReportsController::class, 'subLedger'])->name('sub-ledger');
        Route::get('trial-balance', [Controllers\ReportsController::class, 'trialBalance'])->name('trial-balance');
        Route::get('trial-balance.print', [Controllers\ReportsController::class, 'printTrialBalance'])->name('trial-balance.print');
        Route::get('trial-balance/export-csv', [Controllers\ReportsController::class, 'exportTrialBalanceCsv'])->name('trial-balance.export-csv');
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
```

### `api.php`
مسیرهای API:

```php
Route::middleware('auth:sanctum')->group(function () {
    Route::get('companies', [CompanyController::class, 'index'])
        ->middleware('check-permission:companies.index')
        ->name('api.companies.index');
});

Route::prefix('companies/{fiscal_year}')->middleware(['auth:sanctum', 'api-fiscal-year'])->group(function () {
    Route::post('attendance/logs', [AttendanceLogController::class, 'store'])
        ->middleware('check-permission:attendance.attendance-logs.store')
        ->name('api.attendance-logs.store');
    Route::get('attendance/logs', [AttendanceLogController::class, 'index'])
        ->middleware('check-permission:attendance.attendance-logs.index')
        ->name('api.attendance-logs.index');

    Route::get('employees', [EmployeeController::class, 'index'])
        ->middleware('check-permission:hr.employees.index')
        ->name('api.employees.index');
    Route::post('employees', [EmployeeController::class, 'store'])
        ->middleware('check-permission:hr.employees.store')
        ->name('api.employees.store');

    Route::post('documents', [DocumentController::class, 'store'])
        ->middleware('check-permission:documents.store')
        ->name('api.documents.store');
    Route::get('documents/{documentId}', [DocumentController::class, 'show'])
        ->middleware('check-permission:documents.show')
        ->name('api.documents.show');
    Route::post('documents/{documentId}/files', [DocumentController::class, 'attachFile'])
        ->middleware('check-permission:documents.files.store')
        ->name('api.documents.files.store');
});
```

مسیرهای API وابسته به سال مالی زیر پیشوند `companies/{fiscal_year}` و میان‌افزارهای `auth:sanctum` و `api-fiscal-year` تعریف می‌شوند. میان‌افزار `SetApiFiscalYear` شناسه سال مالی را اعتبارسنجی می‌کند، دسترسی کاربر را از رابطه `fiscalYears()` بررسی می‌کند و شناسه همان سال را برای درخواست فعال می‌سازد.

## 🧪 تست‌ها (`tests/`)

ساختار تست‌ها مطابق استاندارد لاراول است و دو تست نمونه به صورت پیش‌فرض در مخزن حضور دارند:

```
tests/
├── Feature/ExampleTest.php   # بررسی پاسخ موفق صفحه‌ی اصلی
└── Unit/ExampleTest.php      # تست ساده صحت true
```

برای گسترش پوشش تست‌ها می‌توانید فایل‌های جدید با دستور `php artisan make:test` بسازید یا همین نمونه‌ها را ویرایش کنید. [راهنمای تست](testing-guide.md) توضیحات بیشتری ارائه می‌دهد.

## 🔧 ابزارهای توسعه

### Composer
مدیریت dependency های PHP:

```bash
composer install        # نصب پکیج‌ها
composer dump-autoload  # بازسازی autoloader
composer update         # به‌روزرسانی پکیج‌ها
```

### NPM
مدیریت dependency های JavaScript:

```bash
npm install            # نصب پکیج‌ها
npm run dev            # اجرای توسعه
npm run build          # ساخت نهایی
```

### Artisan
دستورات Laravel:

```bash
php artisan migrate     # اجرای مایگریشن‌ها
php artisan db:seed     # اجرای سیدرها
php artisan make:model  # ایجاد مدل جدید
php artisan serve       # اجرای سرور توسعه
```

## 📝 کنوانسیون‌های نام‌گذاری

### کلاس‌ها
- کلاس‌های کنترلر (**Controllers**): `PascalCase` + `Controller` (مثل `DocumentController`)
- کلاس‌های مدل (**Models**): `PascalCase` منفرد (مثل `Document`)
- کلاس‌های سرویس (**Services**): `PascalCase` + `Service` (مثل `DocumentService`)

### فایل‌ها
- فایل‌های نما (**Views**): `kebab-case` (مثل `document-create.blade.php`)
- فایل‌های مایگریشن (**Migrations**): تاریخ + `snake_case` (مثل `2024_01_01_create_documents_table`)

### متغیرها
- متغیرهای **PHP**: `camelCase` (مثل `$fiscalYear`)
- ستون‌های دیتابیس (**Database**): `snake_case` (مثل `fiscal_year_id`)

### مسیرها
- نشانی‌های وب (**URLs**): `kebab-case` (مثل `/customer-groups`)
- نام‌های مسیر (**Route names**): `dot.notation` (مثل `documents.create`)

## 🔒 امنیت

### Middleware
- میدلویر `auth` - احراز هویت کاربر
- میدلویر `check-permission` - کنترل مجوزها
- سایر میدلویر های Laravel

### مجوزها
استفاده از پکیج Spatie Permission:

```php
// permission in Controller (Not Used):
$this->authorize('documents.create');

// کنترل در Blade
@can('documents.edit')
    <button>ویرایش</button>
@endcan
```

## 🚀 بهینه‌سازی

### Caching
- کش پیکربندی (**Config**): `php artisan config:cache`
- کش مسیرها (**Routes**): `php artisan route:cache`
- کش نماها (**Views**): `php artisan view:cache`

### Database
- نمایه‌ها (**Indexes**): روی ستون‌های پرجستجو
- روابط (**Relations**): استفاده از Eager Loading
- صفحه‌بندی (**Pagination**): برای لیست‌های بزرگ

---

**نکته مهم**: همیشه قبل از اعمال تغییرات، ساختار پروژه موجود را مطالعه کنید و از الگوهای استفاده شده پیروی کنید.

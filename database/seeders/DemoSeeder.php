<?php

namespace Database\Seeders;

use App\Models\Config;
use App\Models\FiscalYear;
use Illuminate\Database\Seeder;
use RuntimeException;

class DemoSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(?int $fiscalYearId = null): void
    {
        $fiscalYearId ??= (int) getActiveFiscalYear();

        if (! FiscalYear::whereKey($fiscalYearId)->exists()) {
            throw new RuntimeException("Fiscal year with ID {$fiscalYearId} does not exist.");
        }

        $previousActiveFiscalYearId = config('active-fiscal-year-id');
        $previousAmirConfig = config('amir');
        config(['active-fiscal-year-id' => $fiscalYearId]);

        try {
            // Artisan seeding does not run the HTTP configuration middleware.
            $globalConfig = Config::withoutGlobalScopes()->whereNull('fiscal_year_id')->where('category', 1)->get();
            $yearConfig = Config::query()->where('category', 1)->get();
            config(['amir' => $globalConfig->concat($yearConfig)->whereNotNull('value')->pluck('value', 'key')->all()]);

            $this->call([
                WarehouseSeeder::class,
                BankAccountSeeder::class,
                CustomerSeeder::class,
                ProductSeeder::class,
                ServiceSeeder::class,
                InvoiceSeeder::class,
                CommentSeeder::class,
                DocumentFileSeeder::class,
                AttendanceLogSeeder::class,
                PersonnelRequestSeeder::class,
                PayrollElementSeeder::class,
                SalaryDecreeSeeder::class,
                MonthlyAttendanceSeeder::class,
                PayrollSeeder::class,
                HomeSeeder::class,
            ]);
        } finally {
            config(['active-fiscal-year-id' => $previousActiveFiscalYearId, 'amir' => $previousAmirConfig]);
        }
    }
}

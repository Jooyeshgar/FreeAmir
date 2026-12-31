<?php

namespace Database\Seeders;

use App\Models\FiscalYear;
use App\Models\User;
use Carbon\Carbon;
use Database\Factories\ServiceFactory;
use Faker\Generator;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Deterministic demo data: two runs on the same base data give the same records.
 * The expected answers to the assistant test questions are in demo-answers.md.
 */
class DemoSeeder extends Seeder
{
    private const RANDOM_SEED = 562;

    /** The demo "today": 19 Azar of the seeded fiscal year. Tests can pin the clock to it. */
    public static function today(int $jalaliYear): Carbon
    {
        [$year, $month, $day] = jalali_to_gregorian($jalaliYear, 9, 19);

        return Carbon::create($year, $month, $day, 9);
    }

    /**
     * Run the database seeds.
     */
    public function run(?int $fiscalYearId = null): void
    {
        $fiscalYearId ??= (int) getActiveFiscalYear();

        $fiscalYear = FiscalYear::find($fiscalYearId);
        if (! $fiscalYear) {
            throw new RuntimeException("Fiscal year with ID {$fiscalYearId} does not exist.");
        }

        $previousActiveFiscalYearId = config('active-fiscal-year-id');
        $previousTestNow = Carbon::getTestNow();
        config(['active-fiscal-year-id' => $fiscalYearId]);
        Carbon::setTestNow(self::today((int) $fiscalYear->year));
        // Records are attributed to the authenticated user; it must not depend on who started the seeding.
        $guard = auth()->guard();
        $previousUser = $guard->hasUser() ? $guard->user() : null;
        if ($seedUser = User::query()->orderBy('id')->first()) {
            $guard->setUser($seedUser);
        }
        $this->resetRandomness();

        try {
            $this->call([
                WarehouseSeeder::class,
                BankAccountSeeder::class,
                CustomerSeeder::class,
                // Must precede every other document: the opening document is document number 1.
                DemoOpeningDocumentSeeder::class,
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
                DemoScenarioSeeder::class,
            ]);
        } finally {
            config(['active-fiscal-year-id' => $previousActiveFiscalYearId]);
            Carbon::setTestNow($previousTestNow);
            mt_srand();
            $previousUser ? $guard->setUser($previousUser) : $guard->forgetUser();
        }
    }

    private function resetRandomness(): void
    {
        mt_srand(self::RANDOM_SEED);
        fake()->unique(true);
        app(Generator::class)->unique(true);
        ServiceFactory::resetGeneratedCodes();
    }
}

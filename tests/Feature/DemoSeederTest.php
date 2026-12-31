<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Cheque;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Models\WorkSite;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_runs_give_identical_data_with_the_records_the_test_questions_need(): void
    {
        // The base data is created at a different moment than the demo "today".
        config(['active-fiscal-year-id' => 1]);
        Carbon::setTestNow('2026-12-31 12:00:00');
        $this->seed(DatabaseSeeder::class);
        config(['active-fiscal-year-id' => 1]);
        Carbon::setTestNow();

        // A real employee, not one of the demo accounts.
        $real = Employee::withoutGlobalScopes()->orderBy('id')->firstOrFail()->replicate();
        $real->fill(['user_id' => User::factory()->create(['email' => 'real@company.test'])->id, 'code' => 'REAL-1', 'leave_remain' => 9999])->save();

        $tables = array_values(array_filter(
            Schema::getTableListing(schemaQualified: false),
            // Sessions, logs and framework bookkeeping are not demo data.
            fn (string $table): bool => ! in_array($table, ['migrations', 'activity_log', 'sessions', 'cache', 'cache_locks', 'jobs'], true),
        ));
        $baseIds = $this->existingIds($tables);
        $foreignKeys = $this->singleColumnForeignKeys($tables);

        DB::beginTransaction();
        $this->seed(DemoSeeder::class);
        $first = $this->snapshot($tables, $baseIds, $foreignKeys);
        DB::rollBack();

        // Unrelated random draws and another wall clock must not change the second run.
        mt_srand(99);
        fake()->unique()->numerify('#####');
        Carbon::setTestNow('2027-02-10 08:00:00');
        $this->seed(DemoSeeder::class);
        $this->assertSame('2027-02-10 08:00:00', now()->toDateTimeString());
        $second = $this->snapshot($tables, $baseIds, $foreignKeys);

        foreach ($first as $table => $rows) {
            $this->assertSame($rows, $second[$table], "Table {$table} differs between two runs.");
        }

        $this->assertDemoRecords();
        $this->assertSame(9999, Employee::withoutGlobalScopes()->findOrFail($real->id)->leave_remain);
    }

    private function assertDemoRecords(): void
    {
        $year = (int) FiscalYear::findOrFail(1)->year;
        Carbon::setTestNow(DemoSeeder::today($year));

        $due = Cheque::query()->whereDate('due_date', '>=', now())->whereDate('due_date', '<=', now()->addDays(7))->orderBy('due_date')->get();
        $this->assertSame(['100001', '200001'], $due->pluck('cheque_number')->all());
        $this->assertSame(3, Cheque::query()->count());

        $pending = Payment::query()->where('status', PaymentStatus::PENDING)->with('invoice')->get();
        $this->assertCount(1, $pending);
        $this->assertSame('buy', $pending->first()->invoice->invoice_type->valueName());
        $this->assertEquals(15_000_000, (float) $pending->first()->amount);

        $opening = Document::query()->where('number', 1)->with('transactions')->sole();
        $this->assertNotNull($opening->approved_at);
        $this->assertEquals(0, (float) $opening->transactions->sum('value'));
        $this->assertEquals(1_050_000_000, -(float) $opening->transactions->where('value', '<', 0)->sum('value'));

        $admin = User::where('email', 'admin@example.com')->firstOrFail();
        $employee = Employee::withoutGlobalScopes()->where('user_id', $admin->id)->sole();
        $this->assertSame(1230, $employee->leave_remain);
        $this->assertSame('DEMO-WS-1', WorkSite::query()->findOrFail($employee->work_site_id)->code);

        $this->assertEquals(0, (float) Product::query()->where('code', '90001')->sole()->quantity);
        $this->assertDatabaseHas('customers', ['name' => 'میلاد رضایی']);
    }

    /**
     * @param  array<int, string>  $tables
     * @return array<string, array<int|string, int>>
     */
    private function existingIds(array $tables): array
    {
        $existing = [];
        foreach ($tables as $table) {
            if (Schema::hasColumn($table, 'id')) {
                $existing[$table] = array_flip(DB::table($table)->pluck('id')->all());
            }
        }

        return $existing;
    }

    /**
     * @param  array<int, string>  $tables
     * @return array<string, array<string, string>>
     */
    private function singleColumnForeignKeys(array $tables): array
    {
        $map = [];
        foreach ($tables as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if (count($foreignKey['columns']) === 1 && $foreignKey['foreign_columns'] === ['id']) {
                    $map[$table][$foreignKey['columns'][0]] = $foreignKey['foreign_table'];
                }
            }
        }

        return $map;
    }

    /**
     * MariaDB does not reset AUTO_INCREMENT on transaction rollback, so newly inserted
     * primary keys (and foreign keys pointing to them) are mapped to deterministic offsets.
     *
     * @param  array<int, string>  $tables
     * @param  array<string, array<int|string, int>>  $baseIds
     * @param  array<string, array<string, string>>  $foreignKeys
     * @return array<string, array<int, string>>
     */
    private function snapshot(array $tables, array $baseIds, array $foreignKeys): array
    {
        $rowsByTable = [];
        $idMaps = [];

        foreach ($tables as $table) {
            $hasId = array_key_exists($table, $baseIds);
            $rows = $hasId
                ? DB::table($table)->orderBy('id')->get()
                : DB::table($table)->get();

            $rowsByTable[$table] = $rows;
            if (! $hasId) {
                continue;
            }

            $offset = 0;
            foreach ($rows as $row) {
                if (! isset($baseIds[$table][$row->id])) {
                    $idMaps[$table][$row->id] = "@{$offset}";
                    $offset++;
                }
            }
        }

        $snapshot = [];
        foreach ($tables as $table) {
            $tableFks = $foreignKeys[$table] ?? [];
            $snapshot[$table] = $rowsByTable[$table]
                ->map(function (object $row) use ($table, $idMaps, $tableFks): string {
                    $data = array_diff_key((array) $row, array_flip(['password', 'remember_token']));

                    if (array_key_exists('id', $data) && isset($idMaps[$table][$data['id']])) {
                        $data['id'] = $idMaps[$table][$data['id']];
                    }

                    foreach ($tableFks as $column => $foreignTable) {
                        if (isset($data[$column]) && isset($idMaps[$foreignTable][$data[$column]])) {
                            $data[$column] = $idMaps[$foreignTable][$data[$column]];
                        }
                    }

                    foreach ($data as $column => $value) {
                        if ($value !== null && str_ends_with($column, '_type')) {
                            $idColumn = substr($column, 0, -5).'_id';
                            $morphTable = array_key_exists($idColumn, $data) ? $this->morphTable((string) $value) : null;
                            if ($morphTable !== null && isset($data[$idColumn]) && isset($idMaps[$morphTable][$data[$idColumn]])) {
                                $data[$idColumn] = $idMaps[$morphTable][$data[$idColumn]];
                            }
                        }
                    }

                    return json_encode($data, JSON_UNESCAPED_UNICODE);
                })
                ->sort()->values()->all();
        }

        return $snapshot;
    }

    private function morphTable(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;
        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return (new $class)->getTable();
    }
}

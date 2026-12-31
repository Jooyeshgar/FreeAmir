<?php

namespace Tests\Feature;

use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Services\ProductService;
use App\Services\ServiceService;
use PDOException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Migrates its own database: a deadlock is only retried when no transaction wraps the service call.
 */
class ReusableStoreDeadlockTest extends TestCase
{
    #[TestWith([Product::class, ProductService::class, 'product'])]
    #[TestWith([Service::class, ServiceService::class, 'service'])]
    public function test_reusable_store_retries_after_a_deadlock(string $model, string $service, string $key): void
    {
        $this->artisan('migrate');
        $year = FiscalYear::factory()->create();
        config(['active-fiscal-year-id' => $year->id]);
        $group = $model === Product::class
            ? ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $year->id])
            : ServiceGroup::factory()->withSubject()->create(['fiscal_year_id' => $year->id]);
        $attempts = 0;
        $model::creating(function () use (&$attempts): void {
            if (++$attempts === 1) {
                throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            }
        });

        $result = app($service)->storeReusable(['name' => 'Widget', 'code' => '1', 'group' => $group->id]);

        $this->assertFalse($result['reused']);
        $this->assertSame(2, $attempts);
        $this->assertSame(1, $result[$key]->newQuery()->count());
    }
}

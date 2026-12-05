<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\FiscalYearService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class McpDraftEditFiscalYearLockTest extends TestCase
{
    use DatabaseMigrations;

    private FiscalYear $year;

    private User $user;

    private Document $draft;

    private string $token;

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL or MariaDB row locks on two connections.');
        }

        $this->refreshTestDatabase();
        RefreshDatabaseState::$migrated = false;

        // The two sessions need committed fixtures. Wipe the test schema because migration rollback fails on MySQL.
        $this->beforeApplicationDestroyed(fn () => $this->artisan('db:wipe')->assertSuccessful());
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['permission.cache.store' => 'array']);
        app(PermissionRegistrar::class)->initializeCache();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        config(['database.connections.closing' => config('database.connections.'.DB::getDefaultConnection())]);
        $this->year = FiscalYear::factory()->create(['year' => 1405]);
        $this->user = $this->year->users()->firstOrFail();
        $permissions = ['api.access', 'documents.update', 'documents.edit'];
        foreach ($permissions as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->token = $this->user->createToken('Editor', $permissions)->plainTextToken;

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->draft = Document::factory()->create(['title' => 'Original draft']);
        $closingDocument = Document::factory()->create();
        $this->year->update([
            'closing_document_id' => $closingDocument->id,
            'closing_recalculation_step' => 2,
        ]);
    }

    public function test_close_first_rejects_an_edit_with_a_stale_open_year(): void
    {
        $closing = DB::connection('closing');
        $readOpenYear = false;
        $lockedDocument = false;
        $editConnection = DB::connection();
        DB::listen(function (QueryExecuted $query) use ($closing, $editConnection, &$readOpenYear, &$lockedDocument): void {
            if ($query->connection !== $editConnection) {
                return;
            }

            if (! $readOpenYear && str_contains($query->sql, 'join `fiscal_year_user`')) {
                // The MCP context has read the open year while closure is uncommitted.
                $closing->commit();
                $readOpenYear = true;
            }
            if (str_contains($query->sql, 'from `documents`') && str_contains($query->sql, 'for update')) {
                $lockedDocument = true;
            }
        });

        $closing->beginTransaction();
        try {
            $this->closeFiscalYear();
            $result = $this->editDraft();
        } finally {
            $closing->rollBack();
        }

        $this->assertTrue($readOpenYear);
        $this->assertFalse($lockedDocument);
        $this->assertTrue($result['isError'] ?? false);
        $this->assertStringContainsString('"fiscal_year"', $result['content'][0]['text']);
        $this->assertNotNull($this->year->refresh()->closed_at);
        $this->assertSame('Original draft', $this->draft->refresh()->title);
    }

    public function test_edit_first_blocks_closing_until_the_edit_commits(): void
    {
        DB::connection('closing')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $attemptedClose = false;
        $lockError = null;
        DB::connection()->beforeExecuting(function (string $sql) use (&$attemptedClose, &$lockError): void {
            if ($attemptedClose || ! str_contains($sql, 'from `documents`') || ! str_contains($sql, 'for update')) {
                return;
            }

            $attemptedClose = true;
            try {
                // Try closing before the edit locks the document to check the lock order.
                $this->closeFiscalYear();
            } catch (QueryException $exception) {
                $lockError = $exception->errorInfo[1] ?? null;
            }
        });

        $result = $this->editDraft();

        $this->assertTrue($attemptedClose);
        $this->assertSame(1205, $lockError);
        $this->assertFalse($result['isError'] ?? false);
        $this->assertNull($this->year->refresh()->closed_at);
        $this->assertSame('Edited draft', DB::connection('closing')->table('documents')->where('id', $this->draft->id)->value('title'));

        $this->closeFiscalYear();
        $this->assertNotNull($this->year->refresh()->closed_at);
        $this->assertSame('Edited draft', $this->draft->refresh()->title);
    }

    private function closeFiscalYear(): void
    {
        DB::usingConnection('closing', fn () => FiscalYearService::stepThreeCloseAndOpenNewYear($this->year, $this->user));
    }

    private function editDraft(): array
    {
        return $this->withToken($this->token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'update_document',
                'arguments' => [
                    'fiscal_year_id' => $this->year->id,
                    'document_id' => $this->draft->id,
                    'title' => 'Edited draft',
                ],
            ],
        ])->assertOk()->json('result');
    }
}

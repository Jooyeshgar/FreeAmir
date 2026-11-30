<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ApiTokenAbilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpCreateDocumentAndSubjectToolsTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private const ALL = ['api.access', 'documents.store', 'documents.create', 'subjects.store', 'subjects.create', 'subjects.index'];

    private User $user;

    private FiscalYear $year;

    private FiscalYear $otherYear;

    private Subject $bank;

    private Subject $expense;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $company = Company::factory()->create(['currency' => 'Toman']);
        $this->year = FiscalYear::factory()->for($company)->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Rial']))->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->year->id]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);
        $this->bank = Subject::where('code', '050001')->firstOrFail();
        $this->expense = Subject::where('code', '040013')->firstOrFail();

        // The seeded subjects use fixed IDs, so foreign data is created by hand.
        $this->foreignParent($this->otherYear);
        config(['active-fiscal-year-id' => null]);
    }

    /** @return array{0: Subject, 1: Subject} Parent 040 and child 040013 of a fiscal year, created without the scope. */
    private function foreignParent(FiscalYear $year): array
    {
        $parent = Subject::withoutGlobalScopes()->create(['name' => 'Expenses', 'code' => '040', 'parent_id' => null, 'type' => 1, 'fiscal_year_id' => $year->id]);
        $child = Subject::withoutGlobalScopes()->create(['name' => 'Misc', 'code' => '040013', 'parent_id' => $parent->id, 'type' => 1, 'fiscal_year_id' => $year->id]);

        return [$parent, $child];
    }

    private function root(FiscalYear $year, string $code): Subject
    {
        return Subject::withoutGlobalScopes()->where('fiscal_year_id', $year->id)->where('code', $code)->firstOrFail();
    }

    private function tokenFor(array $permissions, ?array $abilities = null): string
    {
        $user = User::factory()->create();
        $user->fiscalYears()->sync([$this->year->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->createToken('Writer', $abilities ?? array_values(array_diff($permissions, ['api.access'])))->plainTextToken;
    }

    private function rpc(string $tool, array $arguments, ?string $token = null): array
    {
        $token ??= $this->tokenFor(self::ALL);

        return $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertOk()->json('result');
    }

    private function callTool(string $tool, array $arguments, ?string $token = null): array
    {
        $result = $this->rpc($tool, $arguments, $token);
        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return json_decode($result['content'][0]['text'], true);
    }

    private function callError(string $tool, array $arguments, ?string $token = null): string
    {
        $result = $this->rpc($tool, $arguments, $token);
        self::assertTrue($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result['content'][0]['text'];
    }

    private function toolNames(string $token): array
    {
        return collect($this->withToken($token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name')->all();
    }

    private function documentArguments(array $overrides = []): array
    {
        return $overrides + [
            'date' => '2026-04-25',
            'title' => 'Marketplace commission',
            'rows' => [
                ['subject_id' => $this->expense->id, 'description' => 'Commission', 'debit' => 1500],
                ['subject_code' => $this->bank->code, 'description' => 'Settlement', 'credit' => 1500],
            ],
        ];
    }

    public function test_create_document_makes_a_balanced_unapproved_draft(): void
    {
        $data = $this->callTool('create_document', $this->documentArguments());

        $this->assertFalse($data['approved']);
        $this->assertSame(1, (int) $data['number']);
        $this->assertSame($this->year->id, $data['fiscal_year_id']);
        $this->assertSame('Toman', $data['currency']);
        $this->assertEquals(1500, $data['total_debit']);
        $this->assertEquals(1500, $data['total_credit']);

        $document = Document::withoutGlobalScopes()->findOrFail($data['id']);
        $this->assertNull($document->approved_at);
        $this->assertNull($document->approver_id);
        $this->assertSame($this->year->id, (int) $document->fiscal_year_id);
        $this->assertSame('2026-04-25', $document->date->toDateString());
        $this->assertSame('Marketplace commission', $document->title);

        $values = Transaction::where('document_id', $document->id)->orderBy('id')->pluck('value', 'subject_id');
        $this->assertEquals(-1500, $values[$this->expense->id]);
        $this->assertEquals(1500, $values[$this->bank->id]);
        $this->assertEquals(0, Transaction::where('document_id', $document->id)->sum('value'));
    }

    public function test_create_document_supports_many_rows_and_subject_code_with_separators(): void
    {
        $code = substr($this->expense->code, 0, 3).'/'.substr($this->expense->code, 3);
        $data = $this->callTool('create_document', $this->documentArguments(['rows' => [
            ['subject_code' => $code, 'description' => 'A', 'debit' => 100.5],
            ['subject_id' => $this->expense->id, 'description' => 'B', 'debit' => 99.5],
            ['subject_id' => $this->bank->id, 'description' => 'C', 'credit' => 200],
        ]]));

        $this->assertCount(3, $data['rows']);
        $this->assertEquals(200, $data['total_debit']);
    }

    public function test_create_document_rejects_unbalanced_input_without_saving(): void
    {
        $before = Document::withoutGlobalScopes()->count();
        $rows = [
            ['subject_id' => $this->expense->id, 'description' => 'Commission', 'debit' => 1500],
            ['subject_id' => $this->bank->id, 'description' => 'Settlement', 'credit' => 1400],
        ];

        $message = $this->callError('create_document', $this->documentArguments(['rows' => $rows]));

        $this->assertStringContainsString('1400', $message);
        $this->assertSame($before, Document::withoutGlobalScopes()->count());
    }

    public function test_create_document_rejects_bad_rows(): void
    {
        $base = ['subject_id' => $this->expense->id, 'description' => 'x'];
        $cases = [
            'both debit and credit' => [$base + ['debit' => 5, 'credit' => 5], ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 0]],
            'zero amount' => [$base + ['debit' => 0], ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 5]],
            'unknown subject' => [array_merge($base, ['subject_id' => 999999, 'debit' => 5]), ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 5]],
            'no subject' => [['description' => 'x', 'debit' => 5], ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 5]],
            'both id and code' => [$base + ['subject_code' => $this->expense->code, 'debit' => 5], ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 5]],
            'single row' => [$base + ['debit' => 5]],
            'negative' => [$base + ['debit' => -5], ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => -5]],
        ];

        foreach ($cases as $name => $rows) {
            $this->callError('create_document', $this->documentArguments(['rows' => $rows]));
            $this->assertSame(0, Document::withoutGlobalScopes()->count(), $name);
        }
    }

    public function test_create_document_rejects_foreign_subjects_and_dates_outside_the_year(): void
    {
        $foreign = $this->root($this->otherYear, '040013');

        $this->callError('create_document', $this->documentArguments(['rows' => [
            ['subject_id' => $foreign->id, 'description' => 'x', 'debit' => 5],
            ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 5],
        ]]));
        $this->callError('create_document', $this->documentArguments(['date' => '2030-01-01']));
        $this->callError('create_document', $this->documentArguments(['date' => 'not-a-date']));
        $this->callError('create_document', $this->documentArguments(['fiscal_year_id' => $this->otherYear->id]));
        $this->assertSame(0, Document::withoutGlobalScopes()->count());
    }

    public function test_create_document_is_rejected_in_a_closed_fiscal_year(): void
    {
        DB::table('fiscal_years')->where('id', $this->year->id)->update(['closed_at' => now()]);

        $message = $this->callError('create_document', $this->documentArguments());

        $this->assertStringContainsString('"fiscal_year"', $message);
        $this->assertSame(0, Document::withoutGlobalScopes()->count());
    }

    public function test_create_document_numbering_is_scoped_to_the_selected_fiscal_year(): void
    {
        // A higher number in another year (and another company) must not leak into this year's sequence.
        Document::withoutGlobalScopes()->create(['number' => 50, 'date' => '2026-04-01', 'title' => 'Foreign', 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->otherYear->id]);

        $first = $this->callTool('create_document', $this->documentArguments());
        $second = $this->callTool('create_document', $this->documentArguments());

        $this->assertEquals(1, $first['number']);
        $this->assertEquals(2, $second['number']);

        // Another year of the same company, with its own numbering, selected explicitly while this year is the active one.
        $next = FiscalYear::factory()->for($this->year->company)->create(['year' => 1406]);
        $this->user->fiscalYears()->syncWithoutDetaching([$next->id]);
        [, $nextExpense] = $this->foreignParent($next);
        $nextBank = Subject::withoutGlobalScopes()->create(['name' => 'Income', 'code' => '050001', 'parent_id' => null, 'type' => 2, 'fiscal_year_id' => $next->id]);

        $token = $this->tokenFor(self::ALL);
        User::query()->latest('id')->first()->fiscalYears()->syncWithoutDetaching([$next->id]);
        $data = $this->callTool('create_document', [
            'fiscal_year_id' => $next->id,
            'date' => '2027-04-25',
            'rows' => [
                ['subject_id' => $nextExpense->id, 'description' => 'x', 'debit' => 10],
                ['subject_id' => $nextBank->id, 'description' => 'y', 'credit' => 10],
            ],
        ], $token);

        $this->assertEquals(1, $data['number']);
        $this->assertSame($next->id, (int) Document::withoutGlobalScopes()->findOrFail($data['id'])->fiscal_year_id);
    }

    public function test_create_subject_creates_a_child_with_generated_code(): void
    {
        $parent = $this->root($this->year, '040');

        $data = $this->callTool('create_subject', ['name' => 'Marketplace commission', 'parent_id' => $parent->id]);

        $this->assertTrue($data['created']);
        $this->assertSame($parent->id, $data['parent_id']);
        $this->assertStringStartsWith('040', $data['code']);
        $subject = Subject::withoutGlobalScopes()->findOrFail($data['id']);
        $this->assertSame($this->year->id, (int) $subject->fiscal_year_id);
        $this->assertSame('Marketplace commission', $subject->name);
    }

    public function test_create_subject_with_explicit_code_and_duplicate_code_rejected(): void
    {
        $parent = $this->root($this->year, '040');

        $data = $this->callTool('create_subject', ['name' => 'Custom coded', 'parent_id' => $parent->id, 'code' => '777']);
        $this->assertSame('040777', $data['code']);

        $this->callError('create_subject', ['name' => 'Another', 'parent_id' => $parent->id, 'code' => '777']);
        $this->callError('create_subject', ['name' => 'Bad code', 'parent_id' => $parent->id, 'code' => '12345']);
    }

    public function test_create_subject_returns_existing_subject_with_same_name_and_parent(): void
    {
        $parent = $this->root($this->year, '040');
        $first = $this->callTool('create_subject', ['name' => 'Digikala commission', 'parent_id' => $parent->id]);
        $count = Subject::withoutGlobalScopes()->count();

        $again = $this->callTool('create_subject', ['name' => ' Digikala commission ', 'parent_id' => $parent->id]);

        $this->assertTrue($first['created']);
        $this->assertFalse($again['created']);
        $this->assertSame($first['id'], $again['id']);
        $this->assertSame($first['code'], $again['code']);
        $this->assertSame($count, Subject::withoutGlobalScopes()->count());

        // Same name under another parent is a different subject.
        $other = $this->root($this->year, '010');
        $elsewhere = $this->callTool('create_subject', ['name' => 'Digikala commission', 'parent_id' => $other->id]);
        $this->assertTrue($elsewhere['created']);
        $this->assertNotSame($first['id'], $elsewhere['id']);
    }

    public function test_create_subject_root_and_invalid_parent(): void
    {
        $root = $this->callTool('create_subject', ['name' => 'Brand new root', 'code' => '987']);
        $this->assertTrue($root['created']);
        $this->assertSame('987', $root['code']);
        $this->assertNull($root['parent_id']);
        $this->assertFalse($this->callTool('create_subject', ['name' => 'Brand new root'])['created']);

        $foreign = $this->root($this->otherYear, '040');
        $this->callError('create_subject', ['name' => 'X', 'parent_id' => $foreign->id]);
        $this->callError('create_subject', ['name' => 'X', 'parent_id' => 999999]);
        $this->callError('create_subject', ['name' => 'X', 'fiscal_year_id' => $this->otherYear->id]);
        $this->callError('create_subject', ['name' => str_repeat('a', 61)]);
    }

    public function test_create_subject_is_rejected_in_a_closed_fiscal_year(): void
    {
        DB::table('fiscal_years')->where('id', $this->year->id)->update(['closed_at' => now()]);

        $this->callError('create_subject', ['name' => 'Late subject', 'parent_id' => $this->root($this->year, '040')->id]);
        $this->assertSame(0, Subject::withoutGlobalScopes()->where('name', 'Late subject')->count());
    }

    public function test_created_subject_can_be_used_in_a_document(): void
    {
        $subject = $this->callTool('create_subject', ['name' => 'Fresh expense', 'parent_id' => $this->root($this->year, '040')->id]);

        $document = $this->callTool('create_document', $this->documentArguments(['rows' => [
            ['subject_code' => $subject['code'], 'description' => 'x', 'debit' => 10],
            ['subject_id' => $this->bank->id, 'description' => 'y', 'credit' => 10],
        ]]));

        $this->assertSame($subject['id'], $document['rows'][0]['subject_id']);
    }

    public static function permissionCases(): array
    {
        return [
            'document: store+create' => ['create_document', ['documents.store', 'documents.create'], true],
            'document: store only' => ['create_document', ['documents.store'], false],
            'document: create only' => ['create_document', ['documents.create'], false],
            'document: subjects permissions' => ['create_document', ['subjects.store', 'subjects.create'], false],
            'subject: store+create' => ['create_subject', ['subjects.store', 'subjects.create'], true],
            'subject: store only' => ['create_subject', ['subjects.store'], false],
            'subject: create only' => ['create_subject', ['subjects.create'], false],
            'subject: documents permissions' => ['create_subject', ['documents.store', 'documents.create'], false],
        ];
    }

    private function validArguments(string $tool): array
    {
        return $tool === 'create_document'
            ? $this->documentArguments()
            : ['name' => 'Permission subject '.uniqid(), 'parent_id' => $this->root($this->year, '040')->id];
    }

    #[DataProvider('permissionCases')]
    public function test_tool_requires_the_same_user_permissions_as_the_app_pages(string $tool, array $held, bool $allowed): void
    {
        $token = $this->tokenFor(array_merge(['api.access'], $held));

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $this->validArguments($tool), $token);
        } else {
            $this->assertDenied($tool, $token);
        }
    }

    #[DataProvider('permissionCases')]
    public function test_tool_requires_the_matching_token_abilities_even_when_the_user_may(string $tool, array $held, bool $allowed): void
    {
        $token = $this->tokenFor(self::ALL, $held);

        $this->assertSame($allowed, in_array($tool, $this->toolNames($token), true));
        if ($allowed) {
            $this->callTool($tool, $this->validArguments($tool), $token);
        } else {
            $this->assertDenied($tool, $token);
        }
        $this->assertDenied($tool, $this->tokenFor(self::ALL, ['invoices.index']));
    }

    private function assertDenied(string $tool, string $token): void
    {
        $this->withToken($token)->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $this->validArguments($tool) + ['fiscal_year_id' => $this->year->id]],
        ])->assertStatus(400);
    }

    public function test_full_access_token_never_exceeds_the_owners_permissions(): void
    {
        $token = $this->tokenFor(['api.access', 'documents.store'], ['*']);

        $this->assertSame([], array_values(array_intersect(['create_document', 'create_subject'], $this->toolNames($token))));
    }

    public function test_new_abilities_are_grantable(): void
    {
        $abilities = app(ApiTokenAbilityService::class)->abilities();
        foreach (['documents.store', 'documents.create', 'subjects.store', 'subjects.create'] as $permission) {
            $this->assertTrue($abilities->contains($permission), $permission);
        }
    }

    public function test_unknown_arguments_are_rejected(): void
    {
        $this->callError('create_subject', ['name' => 'X', 'approved' => true]);
        $this->callError('create_document', $this->documentArguments(['approved' => true]));
    }
}

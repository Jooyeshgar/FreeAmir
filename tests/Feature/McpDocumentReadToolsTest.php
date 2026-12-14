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
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class McpDocumentReadToolsTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private const ALL = ['api.access', 'documents.index', 'documents.show'];

    private FiscalYear $year;

    private FiscalYear $otherYear;

    private User $user;

    private Subject $bank;

    private Subject $expense;

    private int $number = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->year = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Toman']))->create(['year' => 1405]);
        $this->otherYear = FiscalYear::factory()->for(Company::factory()->create(['currency' => 'Rial']))->create(['year' => 1405]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->sync([$this->year->id]);

        config(['active-fiscal-year-id' => $this->year->id]);
        $this->importSubjects($this->year->id);
        $this->importConfigs($this->year->id);
        $this->bank = Subject::where('code', '050001')->firstOrFail();
        $this->expense = Subject::where('code', '040013')->firstOrFail();

        $foreign = Document::withoutGlobalScopes()->create(['number' => 900, 'date' => '2026-04-01', 'title' => 'Foreign doc', 'creator_id' => $this->user->id, 'fiscal_year_id' => $this->otherYear->id]);
        $this->foreignId = $foreign->id;
        config(['active-fiscal-year-id' => null]);
    }

    private int $foreignId;

    private function makeDocument(?string $date, string $title, int|float $amount, string $debitDesc = 'debit row', string $creditDesc = 'credit row'): Document
    {
        $document = Document::withoutGlobalScopes()->create([
            'number' => $this->number++, 'date' => $date, 'title' => $title,
            'creator_id' => $this->user->id, 'fiscal_year_id' => $this->year->id,
        ]);
        Transaction::create(['subject_id' => $this->expense->id, 'document_id' => $document->id, 'user_id' => $this->user->id, 'desc' => $debitDesc, 'value' => -$amount]);
        Transaction::create(['subject_id' => $this->bank->id, 'document_id' => $document->id, 'user_id' => $this->user->id, 'desc' => $creditDesc, 'value' => $amount]);

        return $document;
    }

    private function tokenFor(array $permissions): string
    {
        $user = User::factory()->create();
        $user->fiscalYears()->sync([$this->year->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user->createToken('Reader', array_values(array_diff($permissions, ['api.access'])))->plainTextToken;
    }

    private function rpc(string $tool, array $arguments, ?string $token = null): array
    {
        return $this->withToken($token ?? $this->tokenFor(self::ALL))->postJson('/api/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments + ['fiscal_year_id' => $this->year->id]],
        ])->assertOk()->json('result');
    }

    private function callTool(string $tool, array $arguments = []): array
    {
        $result = $this->rpc($tool, $arguments);
        self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return json_decode($result['content'][0]['text'], true);
    }

    private function callError(string $tool, array $arguments): string
    {
        $result = $this->rpc($tool, $arguments);
        self::assertTrue($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));

        return $result['content'][0]['text'];
    }

    private function toolNames(string $token): array
    {
        return collect($this->withToken($token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))->pluck('name')->all();
    }

    public function test_get_document_returns_every_row_with_subjects_and_totals(): void
    {
        $document = $this->makeDocument('2026-04-25', 'Commission', 1500, 'Marketplace commission', 'Settlement');

        foreach ([['document_id' => $document->id], ['number' => $document->number]] as $arguments) {
            $data = $this->callTool('get_document', $arguments);

            $this->assertSame('Toman', $data['currency']);
            $doc = $data['document'];
            $this->assertSame($document->id, $doc['id']);
            $this->assertSame('Commission', $doc['title']);
            $this->assertSame('2026-04-25', $doc['date']);
            $this->assertFalse($doc['approved']);
            $this->assertFalse($doc['is_closing_document']);
            $this->assertNull($doc['linked_record']);
            $this->assertEquals(1500, $doc['total_debit']);
            $this->assertEquals(1500, $doc['total_credit']);
            $this->assertCount(2, $doc['rows']);
            $this->assertSame($this->expense->id, $doc['rows'][0]['subject_id']);
            $this->assertSame($this->expense->code, $doc['rows'][0]['subject_code']);
            $this->assertSame('Marketplace commission', $doc['rows'][0]['description']);
            $this->assertEquals(1500, $doc['rows'][0]['debit']);
            $this->assertEquals(1500, $doc['rows'][1]['credit']);
        }
    }

    public function test_get_document_shows_linked_record_and_approval(): void
    {
        $document = $this->makeDocument('2026-04-25', 'Linked', 100);
        $document->update(['documentable_type' => 'App\\Models\\Invoice', 'documentable_id' => 77, 'approved_at' => '2026-04-26', 'approver_id' => $this->user->id]);

        $doc = $this->callTool('get_document', ['document_id' => $document->id])['document'];

        $this->assertTrue($doc['approved']);
        $this->assertSame(['type' => 'Invoice', 'id' => 77], $doc['linked_record']);
    }

    public function test_get_document_flags_the_closing_document(): void
    {
        $document = $this->makeDocument('2026-04-25', 'Closing', 100);
        $this->year->update(['closing_document_id' => $document->id]);

        $this->assertTrue($this->callTool('get_document', ['document_id' => $document->id])['document']['is_closing_document']);
    }

    public function test_get_document_never_leaks_another_company_or_unknown_ids(): void
    {
        $this->callError('get_document', ['document_id' => $this->foreignId]);
        $this->callError('get_document', ['number' => 900]);
        $this->callError('get_document', ['document_id' => 999999]);
        $this->callError('get_document', []);
        $this->callError('get_document', ['document_id' => 1, 'number' => 1]);
        $this->callError('get_document', ['document_id' => 1, 'fiscal_year_id' => $this->otherYear->id]);
    }

    public function test_list_documents_returns_summaries_newest_first_with_pagination(): void
    {
        $this->makeDocument('2026-04-01', 'First', 100);
        $this->makeDocument('2026-05-01', 'Second', 200);
        $this->makeDocument('2026-06-01', 'Third', 300);

        $data = $this->callTool('list_documents', ['limit' => 2]);

        $this->assertSame('Toman', $data['currency']);
        $this->assertSame(3, $data['pagination']['total']);
        $this->assertSame(2, $data['pagination']['last_page']);
        $this->assertSame(['Third', 'Second'], array_column($data['documents'], 'title'));
        $this->assertEquals(300, $data['documents'][0]['total_debit']);
        $this->assertEquals(300, $data['documents'][0]['total_credit']);
        $this->assertArrayHasKey('approved', $data['documents'][0]);
        $this->assertArrayNotHasKey('rows', $data['documents'][0]);
        $this->assertNotContains('Foreign doc', array_column($data['documents'], 'title'));

        $second = $this->callTool('list_documents', ['limit' => 2, 'page' => 2]);
        $this->assertSame(['First'], array_column($second['documents'], 'title'));
    }

    public function test_list_documents_filters(): void
    {
        $a = $this->makeDocument('2026-04-01', 'Office charge', 100, 'Aban charge', 'pay');
        $b = $this->makeDocument('2026-05-01', 'Rent', 200, 'rent row', 'pay');
        $c = $this->makeDocument('2026-06-01', 'Other', 300, 'misc', 'pay');
        $b->update(['approved_at' => '2026-05-02', 'approver_id' => $this->user->id]);
        $titles = fn (array $arguments): array => array_column($this->callTool('list_documents', $arguments)['documents'], 'title');

        $this->assertSame(['Rent', 'Office charge'], $titles(['start_date' => '2026-04-01', 'end_date' => '2026-05-31']));
        $this->assertSame(['Rent'], $titles(['number' => $b->number]));
        $this->assertSame(['Other', 'Rent'], $titles(['number_from' => $b->number]));
        $this->assertSame(['Office charge'], $titles(['number_to' => $a->number]));
        $this->assertSame(['Office charge'], $titles(['text' => 'Office']));
        $this->assertSame(['Office charge'], $titles(['text' => 'Aban']));
        $this->assertSame([], $titles(['text' => '%']));
        $this->assertSame(['Other', 'Rent', 'Office charge'], $titles(['subject_id' => $this->bank->id]));
        $this->assertSame(['Rent', 'Office charge'], $titles(['max_amount' => 200]));
        $this->assertSame(['Other', 'Rent'], $titles(['min_amount' => 200]));
        $this->assertSame(['Rent'], $titles(['status' => 'approved']));
        $this->assertSame(['Other', 'Office charge'], $titles(['status' => 'unapproved']));

        $this->year->update(['closing_document_id' => $c->id]);
        $this->assertSame(['Rent', 'Office charge'], $titles(['exclude_closing_document' => true]));
        $this->assertTrue($this->callTool('list_documents')['documents'][0]['is_closing_document']);
    }

    public function test_list_and_get_document_preserve_missing_dates(): void
    {
        $document = $this->makeDocument(null, 'Undated', 100);

        $listed = $this->callTool('list_documents')['documents'][0];
        $detail = $this->callTool('get_document', ['document_id' => $document->id])['document'];

        foreach ([$listed, $detail] as $summary) {
            $this->assertNull($summary['date']);
            $this->assertNull($summary['jalali_date']);
        }
    }

    public function test_list_documents_matches_literal_search_characters(): void
    {
        $this->makeDocument('2026-04-01', 'Discount 10%', 100);
        $this->makeDocument('2026-04-02', 'Office charge', 100, 'Reference A_B!');
        $this->makeDocument('2026-04-03', 'Discount 100', 100, 'Reference AXB');

        $titles = fn (string $text): array => array_column($this->callTool('list_documents', ['text' => $text])['documents'], 'title');

        $this->assertSame(['Discount 10%'], $titles('%'));
        $this->assertSame(['Office charge'], $titles('_'));
        $this->assertSame(['Office charge'], $titles('!'));
    }

    public function test_list_documents_compares_fractional_totals_at_inclusive_limits(): void
    {
        $this->makeDocument('2026-04-01', 'Below', 0.29);
        $boundary = $this->makeDocument('2026-04-02', 'Boundary', 0.10);
        $boundary->transactions()->createMany([
            ['subject_id' => $this->expense->id, 'user_id' => $this->user->id, 'value' => -0.20],
            ['subject_id' => $this->bank->id, 'user_id' => $this->user->id, 'value' => 0.20],
        ]);
        $this->makeDocument('2026-04-03', 'Above', 0.31);

        $titles = fn (array $arguments): array => array_column($this->callTool('list_documents', $arguments)['documents'], 'title');

        $this->assertSame(['Boundary', 'Below'], $titles(['max_amount' => 0.30]));
        $this->assertSame(['Above', 'Boundary'], $titles(['min_amount' => 0.30]));
        $this->assertSame(['Boundary'], $titles(['min_amount' => 0.30, 'max_amount' => 0.30]));
    }

    public function test_list_documents_rejects_bad_arguments(): void
    {
        $this->callError('list_documents', ['start_date' => '2026-06-01', 'end_date' => '2026-05-01']);
        $this->callError('list_documents', ['subject_id' => 999999]);
        $this->callError('list_documents', ['limit' => 101]);
        $this->callError('list_documents', ['unknown' => 1]);
        $this->callError('list_documents', ['fiscal_year_id' => $this->otherYear->id]);
    }

    public static function permissionCases(): array
    {
        return [
            'list: index' => ['list_documents', ['documents.index'], true],
            'list: show only' => ['list_documents', ['documents.show'], false],
            'get: show' => ['get_document', ['documents.show'], true],
            'get: index only' => ['get_document', ['documents.index'], false],
        ];
    }

    #[DataProvider('permissionCases')]
    public function test_tool_visibility_needs_user_permission_and_token_ability(string $tool, array $permissions, bool $visible): void
    {
        $this->assertSame($visible, in_array($tool, $this->toolNames($this->tokenFor(['api.access', ...$permissions])), true));
    }

    public function test_token_ability_alone_is_not_enough(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('api.access', 'web'));
        $token = $user->createToken('Ability only', ['documents.index', 'documents.show'])->plainTextToken;

        $names = $this->toolNames($token);
        $this->assertNotContains('list_documents', $names);
        $this->assertNotContains('get_document', $names);
    }

    public function test_abilities_are_grantable(): void
    {
        $abilities = app(ApiTokenAbilityService::class)->abilities();
        $this->assertTrue($abilities->contains('documents.index'));
        $this->assertTrue($abilities->contains('documents.show'));
    }
}

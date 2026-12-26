<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Helpers\SeederHelper;
use Tests\TestCase;

class ActionBarTest extends TestCase
{
    use RefreshDatabase, SeederHelper;

    private User $user;

    private FiscalYear $fiscalYear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app->setLocale('en');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->fiscalYear = FiscalYear::factory()->create(['year' => 1405]);
        config(['active-fiscal-year-id' => $this->fiscalYear->id]);
        Cache::forever('active_fiscal_year_id', $this->fiscalYear->id);
        $this->withCookies(['active-fiscal-year-id' => (string) $this->fiscalYear->id]);
        $this->user = User::factory()->create();
        $this->user->fiscalYears()->attach($this->fiscalYear->id);
        foreach (['documents.show', 'products.show', 'products.update'] as $permission) {
            $this->user->givePermissionTo(Permission::findOrCreate($permission));
        }
        $this->actingAs($this->user);
    }

    public function test_approving_is_the_primary_action_of_an_unapproved_document_only(): void
    {
        $document = $this->document();
        [$primary, $menu, $html] = $this->bar(route('documents.show', $document));
        $this->assertSame(['Approve'], $primary);
        $this->assertSame(['Delete'], $menu);
        $this->assertStringContainsString(route('documents.edit', $document), $html);
        $this->assertStringContainsString(route('documents.print', $document), $html);
        $this->assertStringContainsString('name="_method" value="DELETE"', $html);
        $this->assertStringContainsString('return confirm(', $html);

        $document->forceFill(['approved_at' => now(), 'approver_id' => $this->user->id])->save();
        [$primary, $menu] = $this->bar(route('documents.show', $document));
        $this->assertSame([], $primary);
        $this->assertSame(['Unapprove', 'Delete'], $menu);
    }

    public function test_closed_year_disables_document_actions_and_says_why(): void
    {
        $document = $this->document();
        $this->fiscalYear->update(['closed_at' => now()]);

        [$primary, $menu, $html] = $this->bar(route('documents.show', $document));
        $this->assertSame([], $primary);
        $this->assertSame(['Approve', 'Delete'], $menu);
        $this->assertStringContainsString('This fiscal year is already closed.', $html);
        foreach (['documents.edit', 'documents.change-status'] as $route) {
            $this->assertStringNotContainsString(route($route, $document), $html);
        }
        $this->assertStringNotContainsString('value="DELETE"', $html);
    }

    public function test_product_bar_keeps_recalculation_in_the_menu_for_permitted_users(): void
    {
        $this->importSubjects($this->fiscalYear->id);
        $this->importConfigs($this->fiscalYear->id);
        $group = ProductGroup::factory()->withSubjects()->create(['fiscal_year_id' => $this->fiscalYear->id]);
        $product = Product::factory()->withGroup($group)->withSubjects()->create(['fiscal_year_id' => $this->fiscalYear->id]);

        [$primary, $menu] = $this->bar(route('products.show', $product));
        $this->assertSame(['Edit'], $primary);
        $this->assertSame([], $menu);

        $this->user->givePermissionTo(Permission::findOrCreate('products.recalculate-quantity'));
        [, $menu, $html] = $this->bar(route('products.show', $product));
        $this->assertSame(['Recalculate stock'], $menu);
        $this->assertStringContainsString(route('products.recalculate-quantity', $product), $html);
    }

    private function document(): Document
    {
        return Document::factory()->create(['fiscal_year_id' => $this->fiscalYear->id, 'approved_at' => null, 'approver_id' => null,
            'documentable_type' => null, 'documentable_id' => null]);
    }

    /** @return array{list<string>, list<string>, string} primary button labels, menu labels and the bar's HTML */
    private function bar(string $url): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8">'.$this->get($url)->assertOk()->getContent());
        $xpath = new \DOMXPath($dom);
        $bars = $xpath->query('//*[@data-action-bar]');
        $this->assertCount(1, $bars);
        $labels = fn (string $query): array => array_map(
            fn (\DOMNode $node): string => trim($node->textContent), iterator_to_array($xpath->query($query, $bars->item(0))));

        return [$labels('.//*[contains(@class, "btn-primary")]'), $labels('.//li//button | .//li//a'), $dom->saveHTML($bars->item(0))];
    }
}

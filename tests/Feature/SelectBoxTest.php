<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Http\Controllers\InventoryAdjustmentController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\WarehouseController;
use App\Models\Bank;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Service;
use App\Models\ServiceGroup;
use App\Services\SelectOptionService;
use App\View\Components\SelectBox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SelectBoxTest extends TestCase
{
    use RefreshDatabase;

    private function runSelector(string $scenario): array
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js is required to exercise the Alpine selector.');
        }

        $blade = file_get_contents(resource_path('views/components/select-box.blade.php'));
        $script = str($blade)->after('<script>')->before('</script>');
        $process = new Process([$node]);
        $process->setInput($script.$scenario);
        $process->mustRun();

        return json_decode($process->getOutput(), true);
    }

    public function test_group_search_merges_remote_members_even_when_a_local_member_matches(): void
    {
        $results = $this->runSelector(<<<'JS'

            const block = (type, ids) => ({
                type,
                id: 'group_' + type,
                headerGroup: type,
                options: { 7: ids.map(id => ({ type, id, groupId: 7, groupName: 'لبنیات', text: type + id })) },
            });

            global.fetch = async () => ({
                json: async () => [block('product', [1, 31]), block('service', [1])],
            });

            async function search(options) {
                const select = searchSelect({ url: '/search', options });
                select.search = 'لبنیات';
                await select.handleSearch();
                return select.filteredOptions.flatMap(block => block.options[7].map(item => item.type + item.id)).sort();
            }

            Promise.all([
                search([block('product', [1, 2])]),
                search([block('service', [])]),
                search([block('product', [1, 2]), block('service', [])]),
            ]).then(results => console.log(JSON.stringify(results)));
            JS);

        $this->assertSame([
            ['product1', 'product2', 'product31'],
            ['service1'],
            ['product1', 'product2', 'product31', 'service1'],
        ], $results);
    }

    public function test_group_search_highlights_an_open_parenthesis_literally(): void
    {
        $results = $this->runSelector(<<<'JS'
            const options = [{ type: 'product', options: {
                1: [{ type: 'product', id: 1, groupName: 'لبنیات (تازه)', text: 'شیر' }],
                2: [{ type: 'product', id: 2, groupName: 'کالاها', text: 'نان' }],
            }}];
            const select = searchSelect({ options });
            select.search = 'لبنیات (';
            select.handleSearch().then(() => console.log(JSON.stringify(
                Object.values(select.filteredOptions[0].options).flat()
            )));
            JS);

        $this->assertSame(['شیر'], array_column($results, 'text'));
        $this->assertStringContainsString('>لبنیات (</span>', $results[0]['groupNameHighlighted']);
    }

    public function test_keyboard_selects_service_when_product_shares_its_id(): void
    {
        $selection = $this->runSelector(<<<'JS'
            const options = ['product', 'service'].map(type => ({
                type, options: { 7: [{ type, id: 1, groupName: 'لبنیات', text: type }] },
            }));
            const select = searchSelect({ options });
            select.open = true;
            select.$dispatch = (event, item) => console.log(JSON.stringify([event, item.type, item.id]));
            for (const key of ['ArrowDown', 'ArrowDown', 'Enter']) {
                select.onKeydown({ key, preventDefault() {} });
            }
            JS);

        $this->assertSame(['selected', 'service', 1], $selection);
    }

    public function test_product_group_matches_survive_a_full_page_of_name_matches(): void
    {
        config(['active-fiscal-year-id' => FiscalYear::factory()->create()->id]);
        $group = ProductGroup::factory()->create(['name' => 'Dairy']);
        for ($i = 0; $i < 30; $i++) {
            Product::factory()->create(['name' => "A Dairy $i", 'group' => null]);
        }
        $milk = Product::factory()->create(['name' => 'Z Milk', 'group' => $group->id]);

        $request = Request::create('/', 'GET', ['q' => 'Dairy']);
        foreach ([WarehouseController::class, InventoryAdjustmentController::class] as $controller) {
            $groups = app($controller)->searchProducts($request)->getData(true)[0]['options'];
            $this->assertCount(30, $groups[0]);
            $this->assertArrayHasKey($group->id, $groups, $controller);
            $this->assertSame([$milk->id], array_column($groups[$group->id], 'id'));
            if ($controller === InventoryAdjustmentController::class) {
                $this->assertArrayHasKey('prices', $groups[$group->id][0]);
            }
        }
    }

    public function test_initial_and_remote_groups_match_in_both_languages(): void
    {
        config(['active-fiscal-year-id' => FiscalYear::factory()->create()->id]);
        foreach (['product' => [Product::class, ProductGroup::class], 'service' => [Service::class, ServiceGroup::class]] as $type => [$model, $groupModel]) {
            $group = $groupModel::factory()->create(['name' => 'لبنیات']);
            $member = $model::factory()->create(['name' => 'Milk', 'group' => $group->id]);
            $other = $model::factory()->create(['name' => 'لبنیات محلی', 'group' => null]);

            foreach (['fa' => ['product' => 'کالاها', 'service' => 'خدمات'], 'en' => ['product' => 'Products', 'service' => 'Services']] as $locale => $labels) {
                app()->setLocale($locale);
                $select = new SelectBox(options: [['headerGroup' => $type, 'options' => [$member, $other]]]);
                $this->assertSame($type, $select->finalLocalOptions[0]['type']);
                $initial = (array) $select->finalLocalOptions[0]['options'];
                $this->assertSame('لبنیات', $initial[$group->id][0]['groupName']);
                $this->assertSame($labels[$type], $initial[0][0]['groupName']);

                $request = Request::create('/', 'GET', ['q' => 'لبنیات']);
                $results = app(InvoiceController::class)->searchProductService($request)->getData(true);
                $header = $select->finalLocalOptions[0]['headerGroup'];
                $this->assertSame($type === 'product' ? __('Product (select)') : __('Service'), $header);
                $blocks = [collect($results)->firstWhere('headerGroup', $header)];
                if ($type === 'product') {
                    foreach ([WarehouseController::class, InventoryAdjustmentController::class] as $controller) {
                        $blocks[] = app($controller)->searchProducts($request)->getData(true)[0];
                    }
                    $this->assertArrayHasKey('prices', $blocks[2]['options'][$group->id][0]);
                }
                foreach ($blocks as $block) {
                    $this->assertSame($header, $block['headerGroup']);
                    foreach ($initial as $id => $items) {
                        $this->assertSame($items[0], array_intersect_key($block['options'][$id][0], $items[0]));
                    }
                }
            }
        }
    }

    public function test_flat_selects_have_only_a_localized_header(): void
    {
        app()->setLocale('fa');
        foreach (['bank' => 'بانک', 'warehouse' => 'انبار', 'employee' => 'کارمند', 'invoice' => 'فاکتور مرجع', 'group' => 'گروه کالا'] as $type => $label) {
            $select = new SelectBox(options: [['headerGroup' => $type, 'options' => [['id' => 1, 'name' => 'Test']]]]);
            $block = $select->finalLocalOptions[0];
            $this->assertSame($label, $block['headerGroup']);
            $this->assertSame('', ((array) $block['options'])[0][0]['groupName']);
        }
    }

    public function test_flat_searches_preserve_selection_types_and_exclude_inactive_employees(): void
    {
        $year = FiscalYear::factory()->create();
        config(['active-fiscal-year-id' => $year->id]);
        app()->setLocale('fa');
        Bank::create(['name' => 'North Bank', 'fiscal_year_id' => $year->id]);
        ProductGroup::factory()->create(['name' => 'North Products']);
        ServiceGroup::factory()->create(['name' => 'North Services']);
        foreach ([true, false] as $active) {
            Employee::factory()->create(['fiscal_year_id' => $year->id, 'first_name' => 'Jane', 'last_name' => 'North', 'is_active' => $active]);
        }

        foreach ([
            [SelectOptionService::searchBanks('North'), 'بانک', 'bank', 'North Bank'],
            [SelectOptionService::searchProductGroups('North'), 'گروه کالا', 'group', 'North Products'],
            [SelectOptionService::searchServiceGroups('North'), 'گروه خدمات', 'group', 'North Services'],
            [SelectOptionService::searchEmployees('North'), 'کارمند', 'employee', 'Jane North'],
        ] as [$blocks, $header, $type, $text]) {
            $this->assertSame($header, $blocks[0]['headerGroup']);
            $items = ((array) $blocks[0]['options'])[0];
            $this->assertCount(1, $items);
            $this->assertSame('', $items[0]['groupName']);
            $this->assertSame($type, $items[0]['type']);
            $this->assertSame($text, $items[0]['text']);
        }
    }

    public function test_reference_invoice_search_only_returns_approved_originals(): void
    {
        config(['active-fiscal-year-id' => FiscalYear::factory()->create()->id]);
        foreach ([[InvoiceType::BUY, InvoiceStatus::APPROVED], [InvoiceType::BUY, InvoiceStatus::UNAPPROVED], [InvoiceType::SELL, InvoiceStatus::APPROVED]] as [$type, $status]) {
            $invoice = Invoice::factory()->make(['invoice_type' => $type, 'status' => $status, 'title' => 'Original']);
            $invoice->save();
        }

        $blocks = SelectOptionService::searchInvoices('Original', InvoiceType::RETURN_BUY);
        $items = ((array) $blocks[0]['options'])[0];
        $this->assertCount(1, $items);
        $this->assertSame('', $items[0]['groupName']);
        $this->assertSame('Original', $items[0]['title']);
        $this->assertSame([], SelectOptionService::searchInvoices('Original'));
    }
}

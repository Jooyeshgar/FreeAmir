<?php

namespace Tests\Feature;

use App\Http\Controllers\AncillaryCostController;
use App\Http\Controllers\InvoiceController;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\View\Components\SelectBox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Js;
use Tests\TestCase;

class CustomerSelectSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_select_box_translates_labels_and_preserves_group_names(): void
    {
        app()->setLocale('fa');
        $select = new SelectBox(options: [['headerGroup' => 'product', 'options' => [
            ['id' => 1, 'name' => 'A'],
            ['id' => 2, 'name' => 'B', 'group' => (object) ['id' => 3, 'name' => 'General']],
        ]]]);
        $groups = (array) $select->finalLocalOptions[0]['options'];
        $this->assertSame('عمومی', $groups[0][0]['groupName']);
        $this->assertSame('General', $groups[3][0]['groupName']);
        $this->assertSame('یک گزینه انتخاب کنید', $select->placeholder);

        $view = $this->blade('<x-select-box /> @stack("scripts")');
        foreach (['customer' => 'مشتری', 'invoice' => 'فاکتور', 'product' => 'محصول', 'service' => 'خدمت'] as $key => $label) {
            $view->assertSee($key.': '.Js::from($label), false);
        }
    }

    public function test_customer_groups_match_initial_options_in_both_languages(): void
    {
        config(['active-fiscal-year-id' => FiscalYear::factory()->create()->id]);
        $group = CustomerGroup::factory()->create(['name' => 'North']);
        $member = Customer::factory()->create(['name' => 'Alice', 'group_id' => $group->id]);
        Customer::factory()->create(['name' => 'North Wind', 'group_id' => $group->id]);
        $other = Customer::factory()->create(['name' => 'North Star', 'group_id' => null]);

        foreach (['fa' => 'مشتریان', 'en' => 'Customers'] as $locale => $label) {
            app()->setLocale($locale);
            $select = new SelectBox(options: [['headerGroup' => 'customer', 'options' => [$member, $other]]]);
            $initial = (array) $select->finalLocalOptions[0]['options'];
            $this->assertSame($label, $initial[0][0]['groupName']);

            foreach ([InvoiceController::class, AncillaryCostController::class] as $controller) {
                $request = Request::create('/', 'GET', ['q' => 'North']);
                $result = app($controller)->searchCustomer($request)->getData(true);
                $options = $result[0]['options'];
                $this->assertSame('North', $options[$group->id][0]['groupName']);
                $this->assertCount(2, $options[$group->id]);
                $this->assertContains($member->id, array_column($options[$group->id], 'id'));
                $this->assertSame($group->id, $options[$group->id][0]['groupId']);
                $this->assertSame($label, $options[0][0]['groupName']);
                $this->assertSame($other->id, $options[0][0]['id']);
                $missing = Request::create('/', 'GET', ['q' => 'No matches']);
                $this->assertSame([], app($controller)->searchCustomer($missing)->getData(true));
            }
        }
    }
}

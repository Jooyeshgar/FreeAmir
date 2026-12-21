<?php

namespace Tests\Feature;

use App\Http\Controllers\AncillaryCostController;
use App\Http\Controllers\InvoiceController;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\FiscalYear;
use App\Services\CustomerService;
use App\View\Components\SelectBox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class CustomerSelectSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_groups_match_initial_options_in_both_languages(): void
    {
        config(['active-fiscal-year-id' => FiscalYear::factory()->create()->id]);
        $group = CustomerGroup::factory()->create(['name' => 'North']);
        $member = Customer::factory()->create(['name' => 'Alice', 'group_id' => $group->id]);
        Customer::factory()->create(['name' => 'North Wind', 'group_id' => $group->id]);
        $other = Customer::factory()->create(['name' => 'North Star', 'group_id' => null]);

        foreach (['fa' => 'مشتریان', 'en' => 'Customers'] as $locale => $label) {
            app()->setLocale($locale);
            $select = new SelectBox(options: CustomerService::selectOptions([$member, $other]));
            $initial = (array) $select->finalLocalOptions[0]['options'];
            $this->assertSame('North', $initial[$group->id][0]['groupName']);
            $this->assertSame($label, $initial[0][0]['groupName']);
            $this->assertSame('customer', $initial[0][0]['type']);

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

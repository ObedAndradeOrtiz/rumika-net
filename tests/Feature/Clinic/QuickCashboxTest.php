<?php

namespace Tests\Feature\Clinic;

use App\Livewire\Clinic\QuickCashbox;
use App\Livewire\Clinic\CashboxSummary;
use App\Livewire\Dashboard\HomeSummary;
use App\Livewire\Finance\ExpenseManager;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\BusinessType;
use App\Models\Client;
use App\Models\Company;
use App\Models\ExpenseType;
use App\Models\TreatmentPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class QuickCashboxTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_cashbox_opens_closes_once_and_assigns_mixed_payments_to_services_then_products(): void
    {
        [$admin, $company, $branch] = $this->companyContext('rumika-demo');
        $client = Client::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'full_name' => 'Obed Andrade',
        ]);
        $appointment = Appointment::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'client_id' => $client->id,
            'scheduled_at' => '2026-08-02 17:00:00',
            'duration_minutes' => 60,
            'status' => 'scheduled',
        ]);
        $payment = TreatmentPayment::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'client_id' => $client->id,
            'appointment_id' => $appointment->id,
            'received_by_user_id' => $admin->id,
            'amount' => 100,
            'method' => 'mixed',
            'paid_at' => '2026-08-02 17:10:00',
        ]);
        $payment->splits()->create(['method' => 'cash', 'amount' => 90]);
        $payment->splits()->create(['method' => 'qr', 'amount' => 10]);
        $payment->items()->create([
            'type' => 'service',
            'name' => 'Limpieza facial',
            'quantity' => 1,
            'unit_price' => 50,
            'total' => 50,
        ]);
        $payment->items()->create([
            'type' => 'product',
            'name' => 'Mascarilla facial',
            'quantity' => 1,
            'unit_price' => 50,
            'total' => 50,
        ]);
        $expenseType = ExpenseType::create([
            'company_id' => $company->id,
            'name' => 'Insumos caja',
            'slug' => 'insumos-caja',
            'default_source' => 'cashbox',
            'requires_staff' => false,
            'status' => 'active',
        ]);
        $company->expenses()->create([
            'branch_id' => $branch->id,
            'expense_type_id' => $expenseType->id,
            'created_by_user_id' => $admin->id,
            'source' => 'cashbox',
            'amount' => 20,
            'spent_at' => '2026-08-02',
            'reference' => 'Recibo 001',
        ]);

        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        Carbon::setTestNow('2026-08-02 08:00:00');

        $component = Livewire::test(QuickCashbox::class)
            ->call('open')
            ->set('selectedDate', '2026-08-02')
            ->set('openingAmount', '25')
            ->call('openCashbox')
            ->assertSee('Caja abierta')
            ->assertSee('Servicios')
            ->assertSee('Productos')
            ->assertSee('Gastos')
            ->assertSee('Limpieza facial')
            ->assertSee('Efectivo')
            ->set('paymentMethodFilter', 'qr')
            ->assertSee('Sin ingresos de servicios')
            ->set('paymentMethodFilter', '')
            ->call('setHistoryTab', 'products')
            ->assertSee('Mascarilla facial')
            ->assertSee('Mixto')
            ->call('setHistoryTab', 'expenses')
            ->assertSee('Insumos caja')
            ->assertSee('Gasto de caja')
            ->call('openCashbox')
            ->assertSee('Ya tienes una caja abierta');

        Carbon::setTestNow('2026-08-02 18:00:00');

        $component
            ->call('closeCashbox')
            ->assertSee('Caja cerrada')
            ->call('closeCashbox')
            ->assertSee('Primero debes abrir la caja')
            ->call('setHistoryTab', 'services')
            ->assertSee('Limpieza facial')
            ->call('setHistoryTab', 'products')
            ->assertSee('Mascarilla facial')
            ->call('previewPrint')
            ->assertSee('Cierre de caja')
            ->assertViewHas('printSummary');

        $summary = $component->viewData('printSummary');

        $this->assertSame(50.0, $summary['services']['cash']);
        $this->assertSame(0.0, $summary['services']['qr']);
        $this->assertSame(40.0, $summary['products']['cash']);
        $this->assertSame(10.0, $summary['products']['qr']);
        $this->assertDatabaseHas('cashbox_sessions', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'business_date' => '2026-08-02 00:00:00',
            'status' => 'closed',
            'shift_number' => 1,
            'opening_amount' => 25,
            'opened_by_user_id' => $admin->id,
            'closed_by_user_id' => $admin->id,
        ]);
        $this->assertDatabaseCount('cashbox_tickets', 2);
        $this->assertDatabaseHas('cashbox_tickets', [
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'type' => 'session_close',
            'reprint_count' => 1,
        ]);
        Carbon::setTestNow();
    }

    public function test_payment_recorded_today_for_yesterday_is_only_in_yesterdays_cashbox_and_ticket(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        [$admin, $company, $branch] = $this->companyContext('late-payment');
        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        $yesterday = $company->cashboxSessions()->create([
            'branch_id' => $branch->id, 'business_date' => '2026-11-30',
            'shift_number' => 1, 'status' => 'closed', 'opened_by_user_id' => $admin->id,
            'opened_at' => '2026-11-30 08:00:00', 'closed_at' => '2026-11-30 23:59:00',
        ]);
        $today = $company->cashboxSessions()->create([
            'branch_id' => $branch->id, 'business_date' => '2026-12-01',
            'shift_number' => 1, 'status' => 'open', 'opened_by_user_id' => $admin->id,
            'opened_at' => '2026-12-01 08:00:00',
        ]);
        $late = $this->paymentForDate($company, $branch, $admin, '2026-11-30 17:00:00', 100, 'Cobro de ayer');
        $this->paymentForDate($company, $branch, $admin, '2026-12-01 09:00:00', 25, 'Cobro de hoy');

        $this->assertTrue($late->created_at->isToday());
        $box = Livewire::test(QuickCashbox::class)->call('open')
            ->assertViewHas('cashTotal', 25.0)
            ->assertViewHas('payments', fn ($payments) => ! $payments->contains('id', $late->id))
            ->assertDontSee('Cobro de ayer')
            ->set('selectedDate', '2026-11-30')
            ->assertViewHas('cashTotal', 100.0)
            ->assertViewHas('payments', fn ($payments) => $payments->contains('id', $late->id))
            ->call('previewPrint')->assertHasNoErrors();
        $this->assertSame('30/11/2026', $box->get('ticketPreview')['business_date']);
        $this->assertSame(100.0, (float) $box->get('ticketPreview')['totals']['cash']);
        $this->assertSame(100.0, (float) $box->get('ticketPreview')['totals']['expected_cash_amount']);
        // Reprinting uses corrected receipts while preserving the recorded count.
        $box->call('previewPrint')->assertHasNoErrors();
        $this->assertSame(100.0, (float) $box->get('ticketPreview')['totals']['expected_cash_amount']);

        Livewire::test(CashboxSummary::class)
            ->set('selectedDate', '2026-11-30')->assertViewHas('cashTotal', 100.0)
            ->set('selectedDate', '2026-12-01')->assertViewHas('cashTotal', 25.0);
        Livewire::test(HomeSummary::class)
            ->assertViewHas('cashbox', fn ($totals) => $totals['cash'] === 25.0);

        $box->set('selectedDate', '2026-12-01')->call('closeCashbox')->assertHasNoErrors();
        $this->assertSame('25.00', $today->fresh()->cash_total);
        $this->assertSame(25.0, (float) $box->get('ticketPreview')['totals']['cash']);
    }

    public function test_late_closure_does_not_include_payments_from_the_next_business_day(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        [$admin, $company, $branch] = $this->companyContext('midnight-close');
        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        $session = $company->cashboxSessions()->create([
            'branch_id' => $branch->id, 'business_date' => '2026-11-30',
            'shift_number' => 1, 'status' => 'open', 'opened_by_user_id' => $admin->id,
            'opened_at' => '2026-11-30 08:00:00',
        ]);
        $this->paymentForDate($company, $branch, $admin, '2026-11-30 23:59:00', 40, 'Ultimo cobro ayer');
        $this->paymentForDate($company, $branch, $admin, '2026-12-01 00:00:00', 60, 'Primer cobro hoy');

        $box = Livewire::test(QuickCashbox::class)->call('open')
            ->set('selectedDate', '2026-11-30')
            ->assertViewHas('cashTotal', 40.0)
            ->call('closeCashbox')->assertHasNoErrors();
        $this->assertSame('40.00', $session->fresh()->cash_total);
        $this->assertSame(40.0, (float) $box->get('ticketPreview')['totals']['cash']);
        $box->set('selectedDate', '2026-12-01')->assertViewHas('cashTotal', 60.0)
            ->call('previewPrint')->assertHasNoErrors();
        $this->assertSame('01/12/2026', $box->get('ticketPreview')['business_date']);
        $this->assertSame(60.0, (float) $box->get('ticketPreview')['totals']['cash']);
    }

    public function test_printing_today_does_not_use_yesterdays_open_box(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        [$admin, $company, $branch] = $this->companyContext('print-selected-day');
        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        $company->cashboxSessions()->create([
            'branch_id' => $branch->id, 'business_date' => '2026-11-30',
            'shift_number' => 1, 'status' => 'open', 'opened_by_user_id' => $admin->id,
            'opened_at' => '2026-11-30 08:00:00',
        ]);
        $this->paymentForDate($company, $branch, $admin, '2026-11-30 17:00:00', 100, 'Cobro de ayer');
        $box = Livewire::test(QuickCashbox::class)->call('open')
            ->assertViewHas('cashTotal', 0.0)->call('previewPrint')->assertHasNoErrors();
        $this->assertSame('01/12/2026', $box->get('ticketPreview')['business_date']);
        $this->assertSame(0.0, (float) $box->get('ticketPreview')['totals']['cash']);
    }

    public function test_payment_is_not_counted_in_both_shifts_when_entered_later(): void
    {
        Carbon::setTestNow('2026-12-01 18:00:00');
        [$admin, $company, $branch] = $this->companyContext('late-shift-payment');
        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        $first = $company->cashboxSessions()->create([
            'branch_id' => $branch->id, 'business_date' => '2026-12-01',
            'shift_number' => 1, 'status' => 'closed', 'opened_by_user_id' => $admin->id,
            'opened_at' => '2026-12-01 08:00:00', 'closed_at' => '2026-12-01 12:00:00',
        ]);
        $second = $company->cashboxSessions()->create([
            'branch_id' => $branch->id, 'business_date' => '2026-12-01',
            'shift_number' => 2, 'status' => 'open', 'opened_by_user_id' => $admin->id,
            'opened_at' => '2026-12-01 12:01:00',
        ]);
        $this->paymentForDate($company, $branch, $admin, '2026-12-01 09:00:00', 35, 'Turno uno');
        $this->paymentForDate($company, $branch, $admin, '2026-12-01 14:00:00', 15, 'Turno dos');
        $box = Livewire::test(QuickCashbox::class)
            ->set('selectedShiftId', (string) $first->id)->assertViewHas('cashTotal', 35.0)
            ->call('previewPrint')->assertHasNoErrors();
        $this->assertSame(35.0, (float) $box->get('ticketPreview')['totals']['cash']);
        $this->assertSame(1, $box->get('ticketPreview')['shift_number']);
        $box->set('selectedShiftId', (string) $second->id)->assertViewHas('cashTotal', 15.0)
            ->call('previewPrint')->assertHasNoErrors();
        $this->assertSame(15.0, (float) $box->get('ticketPreview')['totals']['cash']);
    }

    public function test_product_sales_also_use_sale_date_instead_of_creation_date(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        [$admin, $company, $branch] = $this->companyContext('late-product-sale');
        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        foreach (['2026-11-30', '2026-12-01'] as $date) {
            $company->cashboxSessions()->create([
                'branch_id' => $branch->id, 'business_date' => $date,
                'shift_number' => 1, 'status' => 'closed', 'opened_by_user_id' => $admin->id,
                'opened_at' => $date.' 08:00:00', 'closed_at' => $date.' 23:00:00',
            ]);
            $company->productSales()->create([
                'branch_id' => $branch->id, 'sold_by_user_id' => $admin->id,
                'received_by_user_id' => $admin->id, 'buyer_name' => 'Venta '.$date,
                'subtotal' => 30, 'paid_amount' => 30, 'cash_amount' => 20, 'qr_amount' => 10,
                'method' => 'mixed', 'sold_at' => $date.' 09:00:00',
            ]);
        }
        $box = Livewire::test(QuickCashbox::class)
            ->assertViewHas('cashTotal', 20.0)->assertViewHas('qrTotal', 10.0)
            ->set('selectedDate', '2026-11-30')
            ->assertViewHas('cashTotal', 20.0)->assertViewHas('qrTotal', 10.0)
            ->call('previewPrint')->assertHasNoErrors();
        $this->assertSame(20.0, (float) $box->get('ticketPreview')['totals']['cash']);
        $this->assertSame(10.0, (float) $box->get('ticketPreview')['totals']['qr']);
    }

    public function test_cash_expenses_follow_the_shift_open_when_they_are_registered(): void
    {
        Carbon::setTestNow('2026-12-10 08:00:00');
        [$admin, $company, $branch] = $this->companyContext('expenses-by-shift');
        $this->actingAs($admin);
        session(['active_branch_id' => $branch->id]);
        $box = Livewire::test(QuickCashbox::class)->call('open')->call('openCashbox');
        $expense = Livewire::test(ExpenseManager::class);
        $type = $company->expenseTypes()->where('slug', 'gasto-de-caja')->firstOrFail();

        Carbon::setTestNow('2026-12-10 10:00:00');
        $expense->call('createExpense')
            ->set('expenseTypeId', $type->id)
            ->set('expenseAmount', '15')
            ->set('expenseReference', 'Gasto de la manana')
            ->call('saveExpense')->assertHasNoErrors();

        Carbon::setTestNow('2026-12-10 12:00:00');
        $box->call('closeCashbox')->assertHasNoErrors()->call('closePrintPreview');
        $first = $company->cashboxSessions()->where('shift_number', 1)->firstOrFail();
        $this->assertSame('15.00', $first->expense_total);

        Carbon::setTestNow('2026-12-10 13:00:00');
        $box->set('openingAmount', '50')->call('openCashbox')->assertHasNoErrors();
        $second = $company->cashboxSessions()->where('shift_number', 2)->firstOrFail();
        $expense->call('createExpense')
            ->set('expenseTypeId', $type->id)
            ->set('expenseAmount', '25')
            ->set('expenseReference', 'Gasto de la tarde')
            ->call('saveExpense')->assertHasNoErrors();
        $expense->call('createExpense')
            ->set('expenseTypeId', $type->id)
            ->set('expenseAmount', '40')
            ->set('expenseSpentAt', '2026-12-09')
            ->call('saveExpense')->assertHasNoErrors();

        $box->call('setHistoryTab', 'expenses')
            ->assertViewHas('cashboxExpenseTotal', 25.0)
            ->assertSee('Gasto de la tarde')
            ->assertDontSee('Gasto de la manana')
            ->set('selectedShiftId', (string) $first->id)
            ->assertViewHas('cashboxExpenseTotal', 15.0)
            ->assertDontSee('Gasto de la tarde')
            ->set('selectedShiftId', (string) $second->id)
            ->call('previewPrint')->assertHasNoErrors();
        $this->assertSame(25.0, (float) $box->get('ticketPreview')['totals']['expenses']);
        $this->assertCount(1, $box->get('ticketPreview')['expenses']);

        Carbon::setTestNow('2026-12-10 18:00:00');
        $box->call('closeCashbox')->assertHasNoErrors();
        $second->refresh();
        $this->assertSame('25.00', $second->expense_total);
        $this->assertSame('25.00', $second->expected_cash_amount);
        $this->assertSame(25.0, (float) $box->get('ticketPreview')['totals']['expenses']);
    }

    private function paymentForDate(Company $company, Branch $branch, User $user, string $date, float $amount, string $name): TreatmentPayment
    {
        $client = $company->clients()->create(['branch_id' => $branch->id, 'full_name' => $name]);
        $payment = $company->treatmentPayments()->create([
            'branch_id' => $branch->id, 'client_id' => $client->id,
            'received_by_user_id' => $user->id, 'amount' => $amount,
            'method' => 'cash', 'paid_at' => $date,
        ]);
        $payment->splits()->create(['method' => 'cash', 'amount' => $amount]);
        $payment->items()->create(['type' => 'service', 'name' => $name, 'quantity' => 1, 'unit_price' => $amount, 'total' => $amount]);

        return $payment;
    }

    private function companyContext(string $slug): array
    {
        $user = User::factory()->create(['email' => "{$slug}@rumika.test"]);
        $company = Company::create([
            'name' => str($slug)->headline()->toString(),
            'slug' => $slug,
        ]);
        $businessType = BusinessType::create([
            'name' => "Clinica {$slug}",
            'slug' => "clinica-{$slug}",
            'enabled_modules' => ['agenda', 'clientes', 'historial'],
        ]);
        $branch = Branch::create([
            'company_id' => $company->id,
            'business_type_id' => $businessType->id,
            'name' => 'Sucursal Centro',
            'slug' => 'sucursal-centro',
            'status' => 'active',
        ]);

        $company->users()->attach($user->id, [
            'role' => 'owner',
            'joined_at' => now(),
        ]);
        $branch->users()->attach($user->id, [
            'assigned_at' => now(),
        ]);

        return [$user, $company, $branch];
    }
}

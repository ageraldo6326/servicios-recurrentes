<?php

namespace Tests\Feature;

use App\Enums\ChargeStatus;
use App\Enums\ContractedServiceStatus;
use App\Enums\PaymentStatus;
use App\Livewire\ContractedServices\Index as ContractedServicesIndex;
use App\Livewire\Dashboard\FollowUp;
use App\Models\CatalogService;
use App\Models\Charge;
use App\Models\Client;
use App\Models\CompanySetting;
use App\Models\ContractedService;
use App\Models\Gestion;
use App\Models\Payment;
use App\Models\Provider;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ContractedServiceModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_it_cannot_contract_an_inactive_catalog_service(): void
    {
        $catalogService = CatalogService::create(['name' => 'PBX', 'is_active' => false]);
        $client = Client::create(['name' => 'Cliente', 'phone' => '8090000000']);
        $provider = Provider::create(['name' => 'Proveedor', 'payment_method' => 'Mensual']);

        $response = $this->post(route('contracted-services.store'), $this->payload($client, $catalogService, $provider));

        $response->assertStatus(422);
        $this->assertDatabaseCount('contracted_services', 0);
    }

    public function test_changing_any_field_updates_the_same_service(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);

        $response = $this->put(route('contracted-services.update', $service), [...$this->payload($client, $catalogService, $provider), 'price' => 75]);

        $response->assertRedirect(route('contracted-services.index'));
        $this->assertDatabaseCount('contracted_services', 1);
        $this->assertDatabaseHas('contracted_services', ['id' => $service->id, 'price' => 75, 'status' => 'active']);
    }

    public function test_saving_without_commercial_changes_updates_the_same_service(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);

        $this->put(route('contracted-services.update', $service), [...$this->payload($client, $catalogService, $provider), 'ip' => '192.0.2.10']);

        $this->assertDatabaseCount('contracted_services', 1);
        $this->assertDatabaseHas('contracted_services', ['id' => $service->id, 'ip' => '192.0.2.10', 'status' => 'active']);
    }

    public function test_correcting_the_client_updates_the_same_active_service(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $newClient = Client::create(['name' => 'Cliente corregido', 'phone' => '8091111111']);
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);

        $this->put(route('contracted-services.update', $service), [...$this->payload($newClient, $catalogService, $provider), 'ip' => '192.0.2.11']);

        $this->assertDatabaseCount('contracted_services', 1);
        $this->assertDatabaseHas('contracted_services', [
            'id' => $service->id,
            'client_id' => $newClient->id,
            'status' => 'active',
            'ip' => '192.0.2.11',
        ]);
    }

    public function test_cancelling_a_service_persists_the_reason(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);

        $this->post(route('contracted-services.cancel', $service), ['cancellation_reason' => 'Cliente no continuará']);

        $this->assertDatabaseHas('contracted_services', [
            'id' => $service->id,
            'status' => 'cancelled',
            'cancellation_reason' => 'Cliente no continuará',
        ]);
    }

    public function test_a_service_without_history_can_be_deleted(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);

        $this->delete(route('contracted-services.destroy', $service))
            ->assertRedirect(route('contracted-services.index'));

        $this->assertDatabaseMissing('contracted_services', ['id' => $service->id]);
    }

    public function test_a_service_with_history_cannot_be_deleted(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);
        Charge::create(['contracted_service_id' => $service->id, 'status' => ChargeStatus::Pending, 'amount' => 50, 'currency' => 'USD', 'due_date' => now()->toDateString()]);

        $this->delete(route('contracted-services.destroy', $service))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('contracted_services', ['id' => $service->id]);
    }

    public function test_executive_dashboard_projects_active_services_without_manual_charges(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'price' => 50,
            'cost' => 20,
            'starts_at' => '2026-06-15',
            'status' => ContractedServiceStatus::Active,
        ]);

        $response = $this->get(route('dashboard.executive', ['from' => '2026-07-01', 'to' => '2026-07-31']));

        $response->assertOk()->assertViewHas('projectedIncome', 50.0)->assertViewHas('projectedCosts', 20.0);
    }

    public function test_follow_up_dashboard_lists_services_with_overdue_charges(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([...$this->payload($client, $catalogService, $provider), 'status' => ContractedServiceStatus::Active]);
        Charge::create([
            'contracted_service_id' => $service->id,
            'status' => ChargeStatus::Overdue,
            'amount' => 50,
            'currency' => 'USD',
            'due_date' => now()->subDay()->toDateString(),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('¿Qué debo gestionar hoy?')
            ->assertSee('Cobro vencido')
            ->assertSee($client->name);
    }

    public function test_follow_up_dashboard_searches_text_contained_in_service_description(): void
    {
        [$matchingClient, $matchingCatalogService, $matchingProvider] = $this->entities();
        $matchingClient->update(['name' => 'Cliente descripción encontrada']);
        $matchingService = ContractedService::create([
            ...$this->payload($matchingClient, $matchingCatalogService, $matchingProvider),
            'observations' => 'Servidor dedicado con referencia ALFA-900 para la sede central.',
            'status' => ContractedServiceStatus::Active,
        ]);
        Charge::create([
            'contracted_service_id' => $matchingService->id,
            'status' => ChargeStatus::Overdue,
            'amount' => 50,
            'currency' => 'USD',
            'due_date' => now()->subDay()->toDateString(),
        ]);

        $otherClient = Client::create(['name' => 'Cliente sin coincidencia', 'phone' => '8091111111']);
        $otherCatalogService = CatalogService::create(['name' => 'VPS', 'is_active' => true]);
        $otherProvider = Provider::create(['name' => 'Proveedor alterno', 'payment_method' => 'Mensual']);
        $otherService = ContractedService::create([
            ...$this->payload($otherClient, $otherCatalogService, $otherProvider),
            'observations' => 'Instancia de respaldo sin la referencia buscada.',
            'status' => ContractedServiceStatus::Active,
        ]);
        Charge::create([
            'contracted_service_id' => $otherService->id,
            'status' => ChargeStatus::Overdue,
            'amount' => 50,
            'currency' => 'USD',
            'due_date' => now()->subDay()->toDateString(),
        ]);

        Livewire::actingAs(auth()->user())
            ->test(FollowUp::class)
            ->set('search', 'alfa-900')
            ->assertSee('Cliente descripción encontrada')
            ->assertDontSee('Cliente sin coincidencia');
    }

    public function test_contracted_services_searches_text_contained_in_service_description(): void
    {
        [$matchingClient, $matchingCatalogService, $matchingProvider] = $this->entities();
        $matchingClient->update(['name' => 'Cliente servicio encontrado']);
        ContractedService::create([
            ...$this->payload($matchingClient, $matchingCatalogService, $matchingProvider),
            'observations' => 'Servidor dedicado con referencia ALFA-900 para la sede central.',
            'status' => ContractedServiceStatus::Active,
        ]);

        $otherClient = Client::create(['name' => 'Cliente servicio no encontrado', 'phone' => '8092222222']);
        $otherCatalogService = CatalogService::create(['name' => 'VPS', 'is_active' => true]);
        $otherProvider = Provider::create(['name' => 'Proveedor alterno', 'payment_method' => 'Mensual']);
        ContractedService::create([
            ...$this->payload($otherClient, $otherCatalogService, $otherProvider),
            'observations' => 'Instancia de respaldo sin la referencia buscada.',
            'status' => ContractedServiceStatus::Active,
        ]);

        Livewire::actingAs(auth()->user())
            ->test(ContractedServicesIndex::class)
            ->set('search', 'alfa-900')
            ->assertSee('Descripción')
            ->assertSee('Cliente servicio encontrado')
            ->assertSee('Servidor dedicado con referencia ALFA-900 para la sede central.')
            ->assertDontSee('Cliente servicio no encontrado');
    }

    public function test_payment_history_lists_the_latest_ten_payments_allocated_to_the_selected_service(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'status' => ContractedServiceStatus::Active,
        ]);
        $otherCatalogService = CatalogService::create(['name' => 'VPS', 'is_active' => true]);
        $otherService = ContractedService::create([
            ...$this->payload($client, $otherCatalogService, $provider),
            'status' => ContractedServiceStatus::Active,
        ]);
        $charge = Charge::create([
            'contracted_service_id' => $service->id,
            'status' => ChargeStatus::Paid,
            'amount' => 500,
            'currency' => 'USD',
            'due_date' => '2026-10-15',
        ]);
        $otherCharge = Charge::create([
            'contracted_service_id' => $otherService->id,
            'status' => ChargeStatus::Paid,
            'amount' => 50,
            'currency' => 'USD',
            'due_date' => '2026-10-15',
        ]);

        foreach (range(1, 12) as $day) {
            $allocatedAmount = $day === 12 ? 75 : $day;
            $payment = Payment::create([
                'amount' => $day === 12 ? 125 : $allocatedAmount,
                'currency' => 'USD',
                'received_at' => sprintf('2026-10-%02d', $day),
                'status' => PaymentStatus::Validated,
            ]);
            $payment->charges()->attach($charge, [
                'amount' => $allocatedAmount,
                'currency' => 'USD',
            ]);

            if ($day === 12) {
                $payment->charges()->attach($otherCharge, [
                    'amount' => 50,
                    'currency' => 'USD',
                ]);
            }
        }

        $component = Livewire::actingAs(auth()->user())
            ->test(ContractedServicesIndex::class)
            ->call('togglePaymentHistory', $service->id)
            ->assertSet('selectedServiceId', $service->id)
            ->assertViewHas('paymentHistory', function ($history): bool {
                return $history->count() === 10
                    && $history->first()['received_at'] === '12/10/2026'
                    && $history->first()['allocations'] === [['currency' => 'USD', 'amount' => 75.0]]
                    && $history->first()['total_amount'] === 125.0
                    && $history->first()['show_total'] === true
                    && $history->last()['received_at'] === '03/10/2026';
            })
            ->assertSee('Últimos 10 pagos')
            ->assertSee('Monto aplicado al servicio')
            ->assertSee('USD 75.00')
            ->assertSee('Total del pago recibido')
            ->assertDontSee('02/10/2026')
            ->assertDontSee('01/10/2026');

        $component
            ->call('togglePaymentHistory', $service->id)
            ->assertSet('selectedServiceId', null)
            ->assertDontSee('Últimos 10 pagos');
    }

    public function test_payment_history_expander_explains_when_a_service_has_no_linked_payments(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'status' => ContractedServiceStatus::Active,
        ]);

        Livewire::actingAs(auth()->user())
            ->test(ContractedServicesIndex::class)
            ->call('togglePaymentHistory', $service->id)
            ->assertSet('selectedServiceId', $service->id)
            ->assertSee('Este servicio aún no tiene pagos vinculados')
            ->assertSee('El historial se mostrará cuando un pago sea asignado a uno de los cobros de este servicio.');
    }

    public function test_follow_up_dashboard_always_lists_an_unpaid_charge_from_a_previous_period(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $client->update(['name' => 'Cliente con cobro histórico pendiente']);
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 15,
            'status' => ContractedServiceStatus::Active,
        ]);
        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 1,
        ]);
        Charge::create([
            'contracted_service_id' => $service->id,
            'status' => ChargeStatus::Pending,
            'amount' => 50,
            'currency' => 'USD',
            'due_date' => '2026-08-15',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-09-02 12:00:00', 'America/Santo_Domingo'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Cobro vencido')
            ->assertSee($client->name);

        Carbon::setTestNow();
    }

    public function test_follow_up_lists_each_service_when_the_period_after_its_latest_payment_was_not_charged(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $client->update(['name' => 'Cliente con cuatro períodos pendientes']);
        $services = collect();

        foreach (range(1, 4) as $number) {
            $service = ContractedService::create([
                ...$this->payload($client, $catalogService, $provider),
                'billing_day' => 30,
                'starts_at' => '2026-07-30',
                'status' => ContractedServiceStatus::Active,
                'observations' => "Servicio contratado {$number}",
            ]);
            Charge::create([
                'contracted_service_id' => $service->id,
                'status' => ChargeStatus::Paid,
                'amount' => 50,
                'currency' => 'USD',
                'due_date' => '2026-08-30',
            ]);
            $services->push($service);
        }

        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 15,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-04 12:00:00', 'America/Santo_Domingo'));

        Livewire::test(FollowUp::class)
            ->assertViewHas('services', function ($visibleServices) use ($services): bool {
                return $visibleServices->count() === 4
                    && $visibleServices->pluck('id')->sort()->values()->all() === $services->pluck('id')->sort()->values()->all()
                    && $visibleServices->every(fn (ContractedService $service): bool => $service->follow_up_type === 'charge_overdue'
                        && $service->billing_date->toDateString() === '2026-09-30');
            })
            ->assertSee('30/09/2026')
            ->assertSee('4 días');

        Carbon::setTestNow();
    }

    public function test_follow_up_keeps_a_never_paid_active_service_visible_from_its_first_uncovered_period(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 15,
            'starts_at' => '2025-01-15',
            'status' => ContractedServiceStatus::Active,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-04 12:00:00', 'America/Santo_Domingo'));

        Livewire::test(FollowUp::class)
            ->assertViewHas('services', fn ($services): bool => $services->contains(fn (ContractedService $visibleService): bool => $visibleService->is($service)
                && $visibleService->follow_up_type === 'charge_overdue'
                && $visibleService->billing_date->toDateString() === '2025-02-15'));

        Carbon::setTestNow();
    }

    public function test_follow_up_keeps_an_older_missing_period_visible_even_when_a_later_period_was_paid(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 15,
            'starts_at' => '2026-07-15',
            'status' => ContractedServiceStatus::Active,
        ]);
        foreach (['2026-08-15', '2026-10-15'] as $dueDate) {
            Charge::create([
                'contracted_service_id' => $service->id,
                'status' => ChargeStatus::Paid,
                'amount' => 50,
                'currency' => 'USD',
                'due_date' => $dueDate,
            ]);
        }
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00', 'America/Santo_Domingo'));

        Livewire::test(FollowUp::class)
            ->assertViewHas('services', fn ($services): bool => $services->contains(fn (ContractedService $visibleService): bool => $visibleService->is($service)
                && $visibleService->follow_up_type === 'charge_overdue'
                && $visibleService->billing_date->toDateString() === '2026-09-15'));

        Carbon::setTestNow();
    }

    public function test_follow_up_keeps_a_day_thirty_service_visible_when_a_later_period_was_paid_first(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $client->update(['name' => 'Cliente con período anterior pendiente']);
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 30,
            'starts_at' => '2026-07-30',
            'status' => ContractedServiceStatus::Active,
        ]);

        foreach (['2026-08-30', '2026-10-30'] as $dueDate) {
            Charge::create([
                'contracted_service_id' => $service->id,
                'status' => ChargeStatus::Paid,
                'amount' => 50,
                'currency' => 'USD',
                'due_date' => $dueDate,
            ]);
        }

        Carbon::setTestNow(Carbon::parse('2026-10-30 12:00:00', 'America/Santo_Domingo'));

        Livewire::test(FollowUp::class)
            ->assertViewHas('services', fn ($services): bool => $services->contains(fn (ContractedService $visibleService): bool => $visibleService->is($service)
                && $visibleService->follow_up_type === 'charge_overdue'
                && $visibleService->billing_date->toDateString() === '2026-09-30'))
            ->assertSee('¿Confirmas el pago del período con vencimiento 30/09/2026?', false);

        $this->post(route('contracted-services.mark-paid', $service))
            ->assertRedirect()
            ->assertSessionHas('success', 'Pago registrado para el período con vencimiento 30/09/2026. El servicio quedó preparado para el próximo período.');

        $this->assertDatabaseHas('charges', [
            'contracted_service_id' => $service->id,
            'status' => ChargeStatus::Paid->value,
            'due_date' => '2026-09-30 00:00:00',
        ]);
        $this->assertDatabaseMissing('charges', [
            'contracted_service_id' => $service->id,
            'due_date' => '2026-11-30 00:00:00',
        ]);

        Carbon::setTestNow();
    }

    public function test_follow_up_does_not_collect_a_cancelled_service_even_when_all_statuses_are_selected(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 15,
            'starts_at' => '2025-01-15',
            'status' => ContractedServiceStatus::Cancelled,
            'cancelled_at' => '2026-09-01 10:00:00',
            'cancellation_reason' => 'Servicio terminado',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-10-04 12:00:00', 'America/Santo_Domingo'));

        Livewire::test(FollowUp::class)
            ->set('status', 'all')
            ->assertViewHas('services', fn ($services): bool => $services->doesntContain(fn (ContractedService $visibleService): bool => $visibleService->is($service)));

        Carbon::setTestNow();
    }

    public function test_follow_up_dashboard_uses_the_contracted_service_billing_day_without_manual_charge(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'America/Santo_Domingo'));
        [$client, $catalogService, $provider] = $this->entities();
        ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 15,
            'starts_at' => '2026-09-15',
            'status' => ContractedServiceStatus::Active,
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Cobro de hoy')
            ->assertSee('Día 15');

        Carbon::setTestNow();
    }

    public function test_follow_up_uses_the_configured_company_timezone_for_day_boundaries(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 12,
            'starts_at' => '2026-07-12',
            'status' => ContractedServiceStatus::Active,
        ]);
        CompanySetting::create(['timezone' => 'America/Santo_Domingo']);
        Carbon::setTestNow(Carbon::parse('2026-08-12 00:30:00', 'UTC'));

        $this->get(route('dashboard'))->assertSee('Próximo vencimiento');

        CompanySetting::query()->update(['timezone' => 'UTC']);

        $this->get(route('dashboard'))->assertSee('Cobro de hoy');
        Carbon::setTestNow();
    }

    public function test_follow_up_uses_the_configured_upcoming_due_days(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 8,
            'starts_at' => '2026-07-08',
            'status' => ContractedServiceStatus::Active,
        ]);
        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 7,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-01 12:00:00', 'America/Santo_Domingo'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Próximo vencimiento')
            ->assertSee('Faltan 7 días para el cobro')
            ->assertSee($client->name);

        CompanySetting::query()->update(['upcoming_due_days' => 6]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Faltan 7 días para el cobro');
        Carbon::setTestNow();
    }

    public function test_follow_up_projects_the_next_recurring_billing_date_across_months(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 5,
            'starts_at' => '2026-07-05',
            'status' => ContractedServiceStatus::Active,
        ]);
        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 7,
        ]);
        Charge::create([
            'contracted_service_id' => $service->id,
            'status' => ChargeStatus::Paid,
            'amount' => 50,
            'currency' => 'USD',
            'due_date' => '2026-08-05',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-29 12:00:00', 'America/Santo_Domingo'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Próximo vencimiento')
            ->assertSee('Faltan 7 días para el cobro')
            ->assertSee('05/09/2026')
            ->assertSee($client->name);

        Carbon::setTestNow();
    }

    public function test_follow_up_orders_upcoming_billings_by_days_remaining(): void
    {
        $this->createUpcomingService('Cliente siete días', 5, '2026-08-05');
        $this->createUpcomingService('Cliente un día', 30, '2026-07-30');
        $this->createUpcomingService('Cliente cuatro días', 2, '2026-08-02');
        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 7,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-29 12:00:00', 'America/Santo_Domingo'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                'Cliente un día',
                'Cliente cuatro días',
                'Cliente siete días',
            ]);

        Carbon::setTestNow();
    }

    public function test_follow_up_groups_a_clients_services_with_the_same_upcoming_billing_date(): void
    {
        $client = Client::create(['name' => 'Cliente agrupado', 'phone' => '8090000000']);
        $this->createUpcomingService('Cliente externo', 30, '2026-07-30', 'Servicio central');
        $this->createUpcomingService('Cliente agrupado', 30, '2026-07-30', 'Servicio Z', $client);
        $this->createUpcomingService('Cliente agrupado', 30, '2026-07-30', 'Servicio A', $client);
        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 7,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-29 12:00:00', 'America/Santo_Domingo'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                'Cliente agrupado',
                'Servicio A',
                'Cliente agrupado',
                'Servicio Z',
                'Cliente externo',
            ]);

        Carbon::setTestNow();
    }

    public function test_marking_a_promised_service_as_paid_removes_its_resolved_promise_from_follow_up(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $client->update(['name' => 'Cliente promesa pagada']);
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 18,
            'starts_at' => '2026-07-18',
            'status' => ContractedServiceStatus::Active,
        ]);
        Gestion::create([
            'client_id' => $client->id,
            'contracted_service_id' => $service->id,
            'type' => 'WhatsApp',
            'occurred_at' => '2026-08-15 10:00:00',
            'result' => 'Prometió pagar',
            'promised_payment_date' => '2026-08-18',
        ]);
        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 7,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-29 12:00:00', 'America/Santo_Domingo'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Promesa vencida')
            ->assertSee($client->name);

        $this->post(route('contracted-services.mark-paid', $service))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee($client->name);

        Carbon::setTestNow();
    }

    public function test_paying_one_service_keeps_the_same_clients_other_unpaid_services_in_follow_up(): void
    {
        $client = Client::create(['name' => 'Cliente con múltiples servicios', 'phone' => '8090000000']);
        $provider = Provider::create(['name' => 'Proveedor', 'payment_method' => 'Mensual']);
        $services = collect();

        foreach (range(1, 5) as $number) {
            $catalogService = CatalogService::create([
                'name' => "Servicio {$number}",
                'is_active' => true,
            ]);
            $services->push(ContractedService::create([
                ...$this->payload($client, $catalogService, $provider),
                'billing_day' => 15,
                'starts_at' => '2026-08-15',
                'status' => ContractedServiceStatus::Active,
            ]));
        }

        CompanySetting::create([
            'timezone' => 'America/Santo_Domingo',
            'upcoming_due_days' => 7,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-09-20 12:00:00', 'America/Santo_Domingo'));

        $this->post(route('contracted-services.mark-paid', $services->first()))
            ->assertRedirect()
            ->assertSessionHas('success');

        Livewire::test(FollowUp::class)
            ->assertViewHas('services', function ($visibleServices) use ($services): bool {
                return $visibleServices->count() === 4
                    && $visibleServices->pluck('id')->sort()->values()->all() === $services->skip(1)->pluck('id')->sort()->values()->all();
            })
            ->assertSee('Servicio 2')
            ->assertSee('Servicio 3')
            ->assertSee('Servicio 4')
            ->assertSee('Servicio 5')
            ->assertSee('wire:key="follow-up-service-'.$services->get(1)->id.'"', false)
            ->assertSee('wire:key="follow-up-service-'.$services->get(4)->id.'"', false);

        $this->assertDatabaseHas('charges', [
            'contracted_service_id' => $services->first()->id,
            'status' => ChargeStatus::Paid->value,
        ]);
        $this->assertDatabaseMissing('charges', [
            'contracted_service_id' => $services->get(1)->id,
            'status' => ChargeStatus::Paid->value,
        ]);

        Carbon::setTestNow();
    }

    public function test_marking_as_paid_covers_the_oldest_unpaid_period_and_keeps_the_next_debt_visible(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => 15,
            'starts_at' => '2026-07-15',
            'status' => ContractedServiceStatus::Active,
        ]);
        CompanySetting::create(['timezone' => 'America/Santo_Domingo', 'upcoming_due_days' => 15]);
        Carbon::setTestNow(Carbon::parse('2026-10-04 12:00:00', 'America/Santo_Domingo'));

        $this->post(route('contracted-services.mark-paid', $service))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('charges', [
            'contracted_service_id' => $service->id,
            'status' => ChargeStatus::Paid->value,
            'due_date' => '2026-08-15 00:00:00',
        ]);
        $this->assertDatabaseMissing('charges', [
            'contracted_service_id' => $service->id,
            'due_date' => '2026-10-15 00:00:00',
        ]);
        Livewire::test(FollowUp::class)
            ->assertViewHas('services', fn ($services): bool => $services->contains(fn (ContractedService $visibleService): bool => $visibleService->is($service)
                && $visibleService->billing_date->toDateString() === '2026-09-15'));

        Carbon::setTestNow();
    }

    public function test_marking_a_service_as_paid_registers_payment_and_automatic_gestion(): void
    {
        [$client, $catalogService, $provider] = $this->entities();
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => now()->day,
            'status' => ContractedServiceStatus::Active,
        ]);

        $this->post(route('contracted-services.mark-paid', $service))
            ->assertRedirect()
            ->assertSessionHas('success');

        $charge = Charge::where('contracted_service_id', $service->id)->where('status', 'paid')->firstOrFail();
        $this->assertDatabaseHas('charges', ['id' => $charge->id, 'contracted_service_id' => $service->id, 'status' => 'paid']);
        $this->assertDatabaseHas('payments', ['amount' => 50, 'status' => 'validated']);
        $this->assertDatabaseHas('gestions', [
            'contracted_service_id' => $service->id,
            'charge_id' => $charge->id,
            'type' => 'Pago recibido',
            'result' => 'El cliente envió el pago sin contacto previo.',
        ]);
        $this->assertInstanceOf(Payment::class, Payment::first());
        $this->assertInstanceOf(Gestion::class, Gestion::first());
    }

    private function entities(): array
    {
        return [
            Client::create(['name' => 'Cliente', 'phone' => '8090000000']),
            CatalogService::create(['name' => 'PBX', 'is_active' => true]),
            Provider::create(['name' => 'Proveedor', 'payment_method' => 'Mensual']),
        ];
    }

    private function createUpcomingService(string $clientName, int $billingDay, ?string $paidDueDate = null, string $catalogServiceName = 'PBX', ?Client $client = null): void
    {
        $client ??= Client::create(['name' => $clientName, 'phone' => '8090000000']);
        $catalogService = CatalogService::create(['name' => $catalogServiceName, 'is_active' => true]);
        $provider = Provider::create(['name' => 'Proveedor', 'payment_method' => 'Mensual']);
        $service = ContractedService::create([
            ...$this->payload($client, $catalogService, $provider),
            'billing_day' => $billingDay,
            'starts_at' => $paidDueDate === null
                ? '2026-07-01'
                : Carbon::parse($paidDueDate)->subMonthNoOverflow()->toDateString(),
            'status' => ContractedServiceStatus::Active,
        ]);
        if ($paidDueDate !== null) {
            Charge::create([
                'contracted_service_id' => $service->id,
                'status' => ChargeStatus::Paid,
                'amount' => 50,
                'currency' => 'USD',
                'due_date' => $paidDueDate,
            ]);
        }
    }

    private function payload(Client $client, CatalogService $catalogService, Provider $provider): array
    {
        return [
            'client_id' => $client->id,
            'catalog_service_id' => $catalogService->id,
            'provider_id' => $provider->id,
            'price' => 50,
            'price_currency' => 'USD',
            'cost' => 20,
            'cost_currency' => 'USD',
            'billing_day' => 15,
            'starts_at' => '2026-07-01',
        ];
    }
}

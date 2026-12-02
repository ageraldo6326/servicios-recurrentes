<?php

namespace App\Livewire\ContractedServices;

use App\Models\Charge;
use App\Models\Client;
use App\Models\ContractedService;
use App\Models\Payment;
use App\Models\Provider;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = 'all';

    public string $provider = 'all';

    public string $billingDayFrom = 'all';

    public string $billingDayTo = 'all';

    #[Locked]
    public ?int $selectedServiceId = null;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedProvider(): void
    {
        $this->resetPage();
    }

    public function updatedBillingDayFrom(): void
    {
        $this->resetPage();
    }

    public function updatedBillingDayTo(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'provider', 'billingDayFrom', 'billingDayTo']);
        $this->resetPage();
    }

    public function showPaymentHistory(int $serviceId): void
    {
        abort_unless(ContractedService::query()->whereKey($serviceId)->exists(), 404);

        $this->selectedServiceId = $serviceId;
    }

    public function togglePaymentHistory(int $serviceId): void
    {
        if ($this->selectedServiceId === $serviceId) {
            $this->selectedServiceId = null;

            return;
        }

        $this->showPaymentHistory($serviceId);
    }

    public function closePaymentHistory(): void
    {
        $this->selectedServiceId = null;
    }

    public function render(): View
    {
        $filteredQuery = ContractedService::query()
            ->when($this->search !== '', function ($query): void {
                $query->where(function ($query): void {
                    $query->whereHas('client', fn ($client) => $client->where('name', 'like', "%{$this->search}%"))
                        ->orWhereHas('catalogService', fn ($service) => $service->where('name', 'like', "%{$this->search}%"))
                        ->orWhere('ip', 'like', "%{$this->search}%")
                        ->orWhere('observations', 'like', "%{$this->search}%");
                });
            })
            ->when($this->status !== 'all', fn ($query) => $query->where('status', $this->status))
            ->when($this->provider !== 'all', fn ($query) => $query->where('provider_id', $this->provider))
            ->when($this->billingDayFrom !== 'all', fn ($query) => $query->where('billing_day', '>=', $this->billingDayFrom))
            ->when($this->billingDayTo !== 'all', fn ($query) => $query->where('billing_day', '<=', $this->billingDayTo));

        $services = (clone $filteredQuery)
            ->with(['client', 'catalogService', 'provider'])
            ->orderByDesc('contracted_services.created_at')
            ->orderBy(Client::select('name')->whereColumn('clients.id', 'contracted_services.client_id'))
            ->paginate(12);

        $activeFilteredQuery = (clone $filteredQuery)->where('status', 'active');
        $projectedIncome = (clone $activeFilteredQuery)->sum('price');
        $projectedCosts = (clone $activeFilteredQuery)->sum('cost');
        $projectedProfit = $projectedIncome - $projectedCosts;

        $selectedService = $this->selectedServiceId === null
            ? null
            : ContractedService::query()
                ->with(['client:id,name', 'catalogService:id,name'])
                ->find($this->selectedServiceId);

        if ($this->selectedServiceId !== null && $selectedService === null) {
            $this->selectedServiceId = null;
        }

        return view('livewire.contracted-services.index', [
            'services' => $services,
            'providers' => Provider::query()->orderBy('name')->get(['id', 'name']),
            'activeCount' => $activeFilteredQuery->count(),
            'monthlyRevenue' => $projectedIncome,
            'monthlyCosts' => $projectedCosts,
            'monthlyProfit' => $projectedProfit,
            'projectedIncome' => $projectedIncome,
            'projectedCosts' => $projectedCosts,
            'projectedProfit' => $projectedProfit,
            'selectedService' => $selectedService,
            'paymentHistory' => $selectedService === null
                ? collect()
                : $this->paymentHistoryFor($selectedService->id),
        ]);
    }

    /**
     * @return Collection<int, array{
     *     id: int,
     *     received_at: string,
     *     status: string,
     *     status_label: string,
     *     allocations: array<int, array{currency: string, amount: float}>,
     *     total_currency: string,
     *     total_amount: float,
     *     show_total: bool
     * }>
     */
    private function paymentHistoryFor(int $serviceId): Collection
    {
        return Payment::query()
            ->select(['id', 'amount', 'currency', 'received_at', 'status'])
            ->whereHas('charges', fn ($query) => $query->where('contracted_service_id', $serviceId))
            ->with(['charges' => fn ($query) => $query
                ->where('contracted_service_id', $serviceId)
                ->select(['charges.id', 'charges.contracted_service_id'])])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(function (Payment $payment): array {
                $allocations = $payment->charges
                    ->groupBy(fn (Charge $charge): string => (string) $charge->pivot->currency)
                    ->map(fn (Collection $charges, string $currency): array => [
                        'currency' => $currency,
                        'amount' => $charges->sum(fn (Charge $charge): float => (float) $charge->pivot->amount),
                    ])
                    ->values();

                $allocatedInPaymentCurrency = (float) ($allocations
                    ->firstWhere('currency', $payment->currency)['amount'] ?? 0);
                $hasDifferentCurrency = $allocations->contains(
                    fn (array $allocation): bool => $allocation['currency'] !== $payment->currency,
                );

                return [
                    'id' => $payment->id,
                    'received_at' => $payment->received_at->format('d/m/Y'),
                    'status' => $payment->status->value,
                    'status_label' => match ($payment->status->value) {
                        'pending' => 'Pendiente',
                        'validated' => 'Validado',
                        'rejected' => 'Anulado',
                    },
                    'allocations' => $allocations->all(),
                    'total_currency' => $payment->currency,
                    'total_amount' => (float) $payment->amount,
                    'show_total' => $hasDifferentCurrency
                        || abs($allocatedInPaymentCurrency - (float) $payment->amount) > 0.005,
                ];
            });
    }
}

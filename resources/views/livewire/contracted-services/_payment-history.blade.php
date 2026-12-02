<section id="{{ $historyId }}" class="border-t border-brand/20 bg-brand/[0.03] p-4 sm:p-5" aria-label="Historial de pagos de {{ $selectedService->client->name }}">
    <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
            <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-brand">Últimos 10 pagos</p>
            <h3 class="mt-1 text-lg font-black text-ink">{{ $selectedService->client->name }} · {{ $selectedService->catalogService->name }}</h3>
            <p class="mt-1 text-sm text-muted">Fecha de recepción y monto aplicado específicamente a este servicio.</p>
        </div>
        <button type="button" wire:click="closePaymentHistory" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-line bg-surface text-xl text-muted transition hover:border-brand hover:text-brand" aria-label="Cerrar historial de pagos">×</button>
    </div>

    <div class="relative mt-4">
        <div wire:loading.flex wire:target="togglePaymentHistory" class="absolute inset-0 z-10 items-center justify-center rounded-2xl bg-surface/80 backdrop-blur-sm">
            <div class="rounded-xl border border-line bg-surface px-4 py-3 text-sm font-bold text-brand shadow-card">Cargando pagos…</div>
        </div>

        @if($paymentHistory->isNotEmpty())
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                @foreach($paymentHistory as $payment)
                    <article class="rounded-2xl border border-line bg-surface p-4 shadow-card" wire:key="{{ $historyId }}-payment-{{ $payment['id'] }}">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-muted">Fecha recibida</p>
                                <p class="mt-1 text-base font-black text-ink">{{ $payment['received_at'] }}</p>
                            </div>
                            <span @class([
                                'rounded-full px-2.5 py-1 text-[10px] font-black uppercase',
                                'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' => $payment['status'] === 'validated',
                                'bg-amber-100 text-amber-700 dark:bg-amber-950/50 dark:text-amber-300' => $payment['status'] === 'pending',
                                'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300' => $payment['status'] === 'rejected',
                            ])>{{ $payment['status_label'] }}</span>
                        </div>

                        <div class="mt-4 border-t border-line pt-3">
                            <p class="text-[10px] font-bold uppercase tracking-[0.16em] text-muted">Monto aplicado al servicio</p>
                            @foreach($payment['allocations'] as $allocation)
                                <p class="mt-1 text-2xl font-black text-brand">{{ $allocation['currency'] }} {{ number_format($allocation['amount'], 2) }}</p>
                            @endforeach
                            @if($payment['show_total'])
                                <p class="mt-2 text-xs text-muted">Total del pago recibido: <span class="font-bold text-ink">{{ $payment['total_currency'] }} {{ number_format($payment['total_amount'], 2) }}</span></p>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @else
            <div class="rounded-2xl border border-dashed border-line bg-surface p-5 text-center sm:text-left">
                <div class="sm:flex sm:items-center sm:gap-4">
                    <span class="mx-auto inline-flex h-11 w-11 items-center justify-center rounded-xl bg-surface-soft text-muted sm:mx-0">
                        <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 12a9 9 0 1 0 3-6.7L3 8m0-5v5h5M12 7v5l3 2" /></svg>
                    </span>
                    <div class="mt-3 sm:mt-0">
                        <p class="font-black text-ink">Este servicio aún no tiene pagos vinculados</p>
                        <p class="mt-1 text-sm text-muted">El historial se mostrará cuando un pago sea asignado a uno de los cobros de este servicio.</p>
                    </div>
                </div>
            </div>
        @endif
    </div>
</section>

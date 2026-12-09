<x-ui-page>
    <x-slot name="navbar">
        <x-ui-page-navbar title="Wiederkehrende Rechnungen" icon="heroicon-o-arrow-path" />
    </x-slot>

    <x-slot name="sidebar">
        @include('drip::partials.inner-sidebar')
    </x-slot>

    <x-slot name="actionbar">
        <x-ui-page-actionbar :breadcrumbs="[
            ['label' => 'Drip', 'href' => route('drip.dashboard'), 'icon' => 'chart-bar'],
            ['label' => 'Wiederkehrende Rechnungen', 'href' => route('drip.recurring-invoices'), 'icon' => 'arrow-path'],
        ]" />
    </x-slot>

    <x-ui-page-container width="contained">
        <div class="mb-6 flex items-center gap-1">
            @foreach(['RUNNING' => 'Laufend', 'PAUSE' => 'Pausiert', 'WAITING' => 'Wartend', 'STOP' => 'Gestoppt', 'all' => 'Alle'] as $key => $label)
                <x-nx-button :variant="$status === $key ? 'secondary' : 'ghost'" size="sm" wire:click="$set('status', '{{ $key }}')">{{ $label }}</x-nx-button>
            @endforeach
        </div>

        @if($error)
            <p class="text-sm text-[color:var(--nx-faint)]">{{ $error }}</p>
        @elseif(empty($months))
            <p class="text-sm text-[color:var(--nx-faint)]">Keine wiederkehrenden Rechnungen in diesem Status.</p>
        @endif

        @foreach($months as $month)
            <div class="mb-8">
                <div class="mb-2 flex items-baseline justify-between">
                    <h2 class="text-sm font-semibold">{{ \Carbon\Carbon::createFromFormat('Y-m', $month['label'])->locale('de')->translatedFormat('F Y') }}</h2>
                    <span class="text-sm tabular-nums">{{ number_format($month['total'], 2, ',', '.') }} €</span>
                </div>
                @foreach($month['rows'] as $row)
                    <div class="mb-2 rounded border border-[color:var(--nx-border)] p-3">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <span class="text-sm font-medium">{{ $row['customer'] }}</span>
                            <span class="text-sm tabular-nums">{{ number_format($row['amount'], 2, ',', '.') }} €</span>
                        </div>
                        <div class="text-[11px] text-[color:var(--nx-faint)]">
                            alle {{ $row['interval'] }} × {{ $row['frequency'] }} · nächste: {{ \Carbon\Carbon::parse($row['next_date'])->format('d.m.Y') }} · {{ $row['status'] }}
                        </div>
                        <table class="mt-2 w-full text-xs">
                            @foreach($row['items'] as $item)
                                <tr>
                                    <td class="py-0.5 pr-2">{{ \Illuminate\Support\Str::before($item['description'], "\n") }}</td>
                                    <td class="py-0.5 pr-2 text-[color:var(--nx-faint)]">{{ $item['person'] ?? 'Person: nicht zugeordnet' }}</td>
                                    <td class="py-0.5 pr-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($item['quantity'], 2, ',', '.'), '0'), ',') }} ×</td>
                                    <td class="py-0.5 pr-2 text-right tabular-nums">{{ number_format($item['unit_price'], 2, ',', '.') }} €</td>
                                    <td class="py-0.5 text-right tabular-nums">{{ number_format($item['total'], 2, ',', '.') }} €</td>
                                </tr>
                            @endforeach
                        </table>
                    </div>
                @endforeach
            </div>
        @endforeach
    </x-ui-page-container>
</x-ui-page>

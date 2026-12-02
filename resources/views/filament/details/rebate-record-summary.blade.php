@php
    $money = fn ($cents): string => 'R$ '.\Brick\Math\BigDecimal::ofUnscaledValue($cents, 2);
@endphp

<section class="rebate-summary" aria-labelledby="rebate-summary-title">
    <h2 id="rebate-summary-title">返利统计</h2>

    <dl class="rebate-summary-totals">
        @foreach (['rebate' => '总返利', 'packet' => '总红包', 'deposit' => '总充值', 'wager' => '总打码'] as $field => $label)
            <div class="rebate-summary-metric" data-metric="{{ $field }}">
                <dt>{{ $label }}</dt>
                <dd>{{ $money($totals[$field]) }}</dd>
            </div>
        @endforeach
    </dl>

    @if ($platforms->isNotEmpty())
        <div class="rebate-summary-platforms" tabindex="0" role="region" aria-label="各平台返利及红包汇总">
            <table class="rebate-summary-platform-table">
                <thead>
                    <tr>
                        <th scope="col">平台</th>
                        <th scope="col">返利总额</th>
                        <th scope="col">红包总额</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($platforms as $platform)
                        <tr>
                            <th scope="row">{{ $platform->platform_name ?? '—' }}</th>
                            <td>{{ $money($platform->rebate) }}</td>
                            <td>{{ $money($platform->packet) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<style>
    .rebate-summary {
        --rebate-summary-line: #e2e8f0;
        --rebate-summary-panel: #f8fafc;
        --rebate-summary-muted: #475569;
        container-type: inline-size;
        display: grid;
        gap: .875rem;
        padding: 1rem;
    }

    .dark .rebate-summary {
        --rebate-summary-line: #353946;
        --rebate-summary-panel: #272a33;
        --rebate-summary-muted: #c4cad4;
    }

    .rebate-summary h2 { margin: 0; font-size: 1.0625rem; font-weight: 700; }

    .rebate-summary-totals {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .625rem;
        margin: 0;
    }

    @container (min-width: 40rem) {
        .rebate-summary-totals { grid-template-columns: repeat(4, minmax(0, 1fr)); }
    }

    .rebate-summary-metric {
        --metric-accent: #64748b;
        --metric-value: inherit;
        min-width: 0;
        padding: .75rem .875rem;
        background: var(--rebate-summary-panel);
        border: 1px solid var(--rebate-summary-line);
        border-inline-start: 3px solid var(--metric-accent);
        border-radius: .625rem;
    }

    .rebate-summary-metric[data-metric='rebate'] { --metric-accent: #059669; --metric-value: #047857; }
    .rebate-summary-metric[data-metric='packet'] { --metric-accent: #d97706; --metric-value: #92400e; }
    .dark .rebate-summary-metric[data-metric='rebate'] { --metric-value: #6ee7b7; }
    .dark .rebate-summary-metric[data-metric='packet'] { --metric-value: #fcd34d; }

    .rebate-summary-metric dt { color: var(--rebate-summary-muted); font-size: .8125rem; }
    .rebate-summary-metric dd {
        margin: .25rem 0 0;
        color: var(--metric-value);
        font-size: clamp(1rem, 2.5cqi, 1.375rem);
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
    }

    .rebate-summary-platforms {
        min-width: 0;
        max-height: 15rem;
        overflow: auto;
        border: 1px solid var(--rebate-summary-line);
        border-radius: .625rem;
    }

    .rebate-summary-platform-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .875rem; }
    .rebate-summary-platform-table th, .rebate-summary-platform-table td { padding: .5rem .75rem; }
    .rebate-summary-platform-table th { text-align: start; font-weight: 600; }
    .rebate-summary-platform-table thead th {
        position: sticky;
        top: 0;
        background: var(--rebate-summary-panel);
        color: var(--rebate-summary-muted);
        white-space: nowrap;
    }
    .rebate-summary-platform-table tbody tr > * { border-top: 1px solid var(--rebate-summary-line); }
    .rebate-summary-platform-table tbody th { width: 48%; overflow-wrap: anywhere; }
    .rebate-summary-platform-table :is(td, th:not(:first-child)) { text-align: end; font-variant-numeric: tabular-nums; }
    .rebate-summary-platform-table td { white-space: nowrap; }
</style>

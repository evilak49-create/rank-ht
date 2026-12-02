@php
    $money = fn ($cents): string => 'R$ '.\Brick\Math\BigDecimal::ofUnscaledValue($cents, 2);
@endphp

<section class="rebate-summary" aria-labelledby="rebate-summary-title">
    <div class="rebate-time-filter" aria-label="按结算时间筛选">
        <div class="rebate-time-heading">
            <h2>结算时间</h2>
            <span>{{ $timezone }}</span>
        </div>
        <div class="rebate-time-presets" role="group" aria-label="快捷时间范围">
            @foreach ($presets as $key => $label)
                <button type="button" wire:click="useSettlementPreset('{{ $key }}')" wire:loading.attr="disabled"
                    wire:target="useSettlementPreset,applySettlementRange,clearSettlementRange" aria-pressed="{{ $activePreset === $key ? 'true' : 'false' }}">
                    {{ $label }}
                </button>
            @endforeach
        </div>
        <form class="rebate-time-range" wire:submit="applySettlementRange">
            <label>开始时间<input type="datetime-local" step="1" wire:model="rangeFrom"></label>
            <label>结束时间<input type="datetime-local" step="1" wire:model="rangeUntil"></label>
            <div class="rebate-time-actions">
                <x-filament::button type="submit" size="sm">查询</x-filament::button>
                <x-filament::button type="button" size="sm" color="gray" wire:click="clearSettlementRange">清除</x-filament::button>
            </div>
            @if ($errors->has('rangeFrom') || $errors->has('rangeUntil'))
                <p class="rebate-time-error" role="alert">{{ $errors->first('rangeFrom') ?: $errors->first('rangeUntil') }}</p>
            @endif
        </form>
    </div>

    <h2 id="rebate-summary-title">返利统计</h2>

    <dl class="rebate-summary-totals">
        @foreach (['rebate' => '总返利', 'packet' => '总红包', 'deposit' => '总充值', 'wager' => '总打码', 'loss' => '总亏损'] as $field => $label)
            <div class="rebate-summary-metric" data-metric="{{ $field }}">
                <dt @if ($field === 'loss') title="按当前列表已记录的本期亏损逐条合计。" @endif>{{ $label }}</dt>
                <dd>{{ $money($totals[$field]) }}</dd>
            </div>
        @endforeach
    </dl>

    @if ($platforms->isNotEmpty())
        <details class="rebate-summary-breakdown" x-data="{ expanded: false }" :open="expanded" @toggle="expanded = $el.open">
            <summary>按平台汇总</summary>
            <div class="rebate-summary-platforms" tabindex="0" role="region" aria-label="各平台返利及红包汇总">
            <table class="rebate-summary-platform-table">
                <thead>
                    <tr>
                        <th scope="col">平台</th>
                        <th scope="col">返利总额</th>
                        <th scope="col">红包总额</th>
                        <th scope="col">亏损总额</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($platforms as $platform)
                        <tr>
                            <th scope="row">{{ $platform->platform_name ?? '—' }}</th>
                            <td>{{ $money($platform->rebate) }}</td>
                            <td>{{ $money($platform->packet) }}</td>
                            <td>{{ $platform->loss === null ? '—' : $money($platform->loss) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </details>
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

    .rebate-time-filter { display: grid; gap: .625rem; padding-bottom: .875rem; border-bottom: 1px solid var(--rebate-summary-line); }
    .rebate-time-heading, .rebate-time-presets, .rebate-time-actions { display: flex; align-items: center; flex-wrap: wrap; gap: .5rem; }
    .rebate-time-heading span { color: var(--rebate-summary-muted); font-size: .75rem; }
    .rebate-time-presets button, .rebate-time-range input {
        border: 1px solid var(--rebate-summary-line);
        border-radius: .5rem;
        background: var(--rebate-summary-panel);
        padding: .375rem .625rem;
        font-size: .875rem;
    }
    .rebate-time-presets button[aria-pressed='true'] { color: #075a43; background: #d1fae5; border-color: #34d399; font-weight: 700; }
    .dark .rebate-time-presets button[aria-pressed='true'] { color: #a7f3d0; background: #183c33; border-color: #34d399; }
    .rebate-time-range { display: flex; flex-wrap: wrap; align-items: end; gap: .625rem; }
    .rebate-time-range label { min-width: 0; display: grid; gap: .25rem; font-size: .8125rem; }
    .rebate-time-range input { width: 100%; min-width: 0; }
    .dark .rebate-time-range input { color-scheme: dark; }
    .rebate-time-error { flex-basis: 100%; margin: 0; color: #b91c1c; font-size: .8125rem; }
    .dark .rebate-time-error { color: #fca5a5; }

    .rebate-summary-totals {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: .625rem;
        margin: 0;
    }

    @container (min-width: 40rem) {
        .rebate-summary-totals { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    @container (min-width: 55rem) {
        .rebate-summary-totals { grid-template-columns: repeat(5, minmax(0, 1fr)); }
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
    .rebate-summary-metric[data-metric='loss'] { --metric-accent: #e11d48; --metric-value: #be123c; }
    .dark .rebate-summary-metric[data-metric='rebate'] { --metric-value: #6ee7b7; }
    .dark .rebate-summary-metric[data-metric='packet'] { --metric-value: #fcd34d; }
    .dark .rebate-summary-metric[data-metric='loss'] { --metric-value: #fda4af; }

    .rebate-summary-metric dt { color: var(--rebate-summary-muted); font-size: .8125rem; }
    .rebate-summary-metric dd {
        margin: .25rem 0 0;
        color: var(--metric-value);
        font-size: clamp(1rem, 2.5cqi, 1.375rem);
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
    }

    .rebate-summary-breakdown {
        border: 1px solid var(--rebate-summary-line);
        border-radius: .625rem;
    }
    .rebate-summary-breakdown > summary { cursor: pointer; padding: .625rem .75rem; font-size: .875rem; font-weight: 600; }
    .rebate-summary-platforms {
        min-width: 0;
        max-height: 15rem;
        overflow: auto;
        border-top: 1px solid var(--rebate-summary-line);
        border-radius: 0 0 .625rem .625rem;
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

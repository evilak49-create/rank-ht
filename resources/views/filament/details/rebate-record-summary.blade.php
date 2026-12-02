@php
    $money = fn ($cents): string => 'R$ '.\Brick\Math\BigDecimal::ofUnscaledValue($cents, 2);
@endphp

<section aria-label="返利记录统计" style="padding: 1rem; display: grid; gap: 1rem;">
    <dl style="margin: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr)); gap: 1rem;">
        @foreach (['rebate' => '总返利', 'packet' => '总红包', 'deposit' => '总充值', 'wager' => '总打码'] as $field => $label)
            <div>
                <dt>{{ $label }}</dt>
                <dd style="margin: .25rem 0 0; font-weight: 700; font-size: 1.125rem;">{{ $money($totals[$field]) }}</dd>
            </div>
        @endforeach
    </dl>

    @if ($platforms->isNotEmpty())
        <div style="overflow-x: auto;">
            <table style="width: 100%; text-align: start; font-variant-numeric: tabular-nums;">
                <thead>
                    <tr>
                        <th scope="col" style="text-align: start;">平台</th>
                        <th scope="col" style="text-align: end;">返利总额</th>
                        <th scope="col" style="text-align: end;">红包总额</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($platforms as $platform)
                        <tr>
                            <th scope="row" style="text-align: start; padding-block: .25rem; font-weight: 400;">{{ $platform->platform_name ?? '—' }}</th>
                            <td style="text-align: end; padding-inline-start: 1rem; white-space: nowrap;">{{ $money($platform->rebate) }}</td>
                            <td style="text-align: end; padding-inline-start: 1rem; white-space: nowrap;">{{ $money($platform->packet) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

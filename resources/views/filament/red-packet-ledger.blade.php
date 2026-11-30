<div class="admin-red-packet-ledger" role="region" aria-label="红包流水" tabindex="0">
    <table>
        <thead>
            <tr>
                <th scope="col">时间</th>
                <th scope="col">类型</th>
                <th scope="col">金额</th>
                <th scope="col">红包余额</th>
                <th scope="col">冻结金额</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($entries as $entry)
                <tr>
                    <td><span class="admin-red-packet-ledger-label" aria-hidden="true">时间</span>{{ $entry->created_at }}</td>
                    <td><span class="admin-red-packet-ledger-label" aria-hidden="true">类型</span>{{ ['initial' => '初始红包', 'daily' => '每日免费红包', 'invite' => '邀请奖励', 'frozen' => '提现冻结', 'released' => '提现退回', 'paid' => '提现到账', 'rejected' => '拒绝扣款'][$entry->kind] ?? $entry->kind }}</td>
                    <td><span class="admin-red-packet-ledger-label" aria-hidden="true">金额</span>R$ {{ \App\Points\PointRules::display($entry->amount_cents, 2) }}</td>
                    <td><span class="admin-red-packet-ledger-label" aria-hidden="true">红包余额</span>R$ {{ \App\Points\PointRules::display($entry->balance_after, 2) }}</td>
                    <td><span class="admin-red-packet-ledger-label" aria-hidden="true">冻结金额</span>R$ {{ \App\Points\PointRules::display($entry->frozen_after, 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="admin-red-packet-ledger-empty">暂无流水</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<style>
    .admin-red-packet-ledger { overflow-x: auto; border: 1px solid rgb(128 128 128 / 22%); border-radius: 0.75rem; }
    .admin-red-packet-ledger table { width: 100%; min-width: 36rem; border-collapse: collapse; font-size: 0.875rem; }
    .admin-red-packet-ledger th, .admin-red-packet-ledger td { text-align: start; padding: 0.75rem 0.95rem; white-space: nowrap; }
    .admin-red-packet-ledger th { background: rgb(128 128 128 / 8%); font-weight: 600; }
    .admin-red-packet-ledger td { border-top: 1px solid rgb(128 128 128 / 17%); font-variant-numeric: tabular-nums; }
    .admin-red-packet-ledger :is(th, td):nth-child(n+3) { text-align: end; }
    .admin-red-packet-ledger .admin-red-packet-ledger-empty { padding: 1.15rem; text-align: center; opacity: 0.75; }
    .admin-red-packet-ledger-label { display: none; }
    @media (max-width: 42rem) {
        .admin-red-packet-ledger table,
        .admin-red-packet-ledger tbody,
        .admin-red-packet-ledger tr { display: block; min-width: 0; }
        .admin-red-packet-ledger thead { position: absolute; width: 1px; height: 1px; clip-path: inset(50%); overflow: hidden; }
        .admin-red-packet-ledger tbody tr { padding: 0.65rem 0.95rem; }
        .admin-red-packet-ledger tbody tr + tr { border-top: 1px solid rgb(128 128 128 / 17%); }
        .admin-red-packet-ledger td { display: flex; justify-content: space-between; gap: 0.6rem; padding: 0.25rem 0; border: 0; white-space: normal; }
        .admin-red-packet-ledger-label { display: inline; flex-shrink: 0; opacity: 0.75; }
        .admin-red-packet-ledger .admin-red-packet-ledger-empty { display: block; padding: 0.5rem; }
    }
</style>

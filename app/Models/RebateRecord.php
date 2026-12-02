<?php

namespace App\Models;

use App\Points\PointRules;
use Brick\Math\BigInteger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class RebateRecord extends Model
{
    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['calculation' => 'array', 'amount_cents' => 'integer', 'settled_at' => 'datetime',
            'period_deposit' => 'integer', 'period_wager' => 'integer'];
    }

    public static function history(): Builder
    {
        $grammar = DB::connection()->getQueryGrammar();
        $json = fn (string $column, string $path): string => "NULLIF({$grammar->wrap($column.'->'.$path)}, 'null')";
        $cents = fn (string $path): string => 'CAST('.$json('calculation', $path).' AS DECIMAL(30, 0))';
        $sameStart = $json('quotes.snapshot', 'baseline_observed_at').' = '.$json('linked_packet.calculation', 'start->observed_at');
        $sameEnd = $json('quotes.snapshot', 'observed_at').' = '.$json('linked_packet.calculation', 'end->observed_at');
        $linkedLoss = $json('linked_packet.calculation', 'net_loss_cents');
        $rebates = DB::table('point_quotes as quotes')->leftJoin('platforms', 'platforms.id', '=', 'quotes.platform_id')
            ->leftJoin('rescue_packets as linked_packet', 'linked_packet.point_quote_id', '=', 'quotes.id')
            ->whereNotNull('quotes.confirmed_at')->where('quotes.rebate_cents', '>', 0)
            ->selectRaw("CONCAT('RB-', quotes.id) as id, 'rebate' as source")
            ->addSelect(['quotes.member_id', 'quotes.platform_id', 'platforms.name as platform_name', 'quotes.rebate_cents as amount_cents',
                'quotes.snapshot as calculation', 'quotes.confirmed_at as settled_at'])
            ->selectRaw("CASE WHEN $sameStart AND $sameEnd THEN CAST($linkedLoss AS DECIMAL(30, 0)) END as linked_loss");
        $claims = DB::table('rescue_fund_claims')->whereNotNull('credited_at')
            ->selectRaw("CONCAT('RF-', id) as id, 'rescue_fund' as source")
            ->addSelect(['member_id', 'platform_id', 'platform_name', 'amount_cents', 'calculation', 'credited_at as settled_at'])
            ->selectRaw('NULL as linked_loss');
        $packets = DB::table('rescue_packets')->where('release_at', '<=', now())
            ->selectRaw("CONCAT('RP-', id) as id, 'rescue_packet' as source")
            ->addSelect(['member_id', 'platform_id', 'platform_name', 'amount_cents', 'calculation', 'release_at as settled_at'])
            ->selectRaw('NULL as linked_loss');

        $claimWager = $cents('period_end_snapshot->valid_bet_cents').' - '.$cents('period_start_snapshot->valid_bet_cents');
        $packetWager = $cents('end->valid_bet_cents').' - '.$cents('start->valid_bet_cents');
        $loss = 'COALESCE('.$cents('net_loss_cents').', linked_loss)';

        return self::query()->fromSub($rebates->unionAll($claims)->unionAll($packets), 'rebate_records')
            ->select('rebate_records.*')->selectRaw($cents('deposit_cents').' as period_deposit')
            ->selectRaw('COALESCE('.$cents('valid_bet_cents').", CASE source WHEN 'rescue_fund' THEN $claimWager WHEN 'rescue_packet' THEN $packetWager END) as period_wager")
            ->selectRaw("CASE WHEN $loss < 0 THEN 0 ELSE $loss END as period_loss")
            ->with('member');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function periodTime(bool $start): ?string
    {
        return match ($this->source) {
            'rebate' => $this->calculation[$start ? 'baseline_observed_at' : 'observed_at'] ?? null,
            'rescue_fund' => $this->calculation[$start ? 'period_start_snapshot' : 'period_end_snapshot']['observed_at'] ?? null,
            'rescue_packet' => $this->calculation[$start ? 'start' : 'end']['observed_at'] ?? null,
        };
    }

    public static function summarize(Builder $filtered): array
    {
        $platforms = $filtered->getConnection()->query()->fromSub($filtered->toBase()->reorder(), 'filtered_records')
            ->groupBy('platform_id')->selectRaw("MAX(platform_name) as platform_name,
                SUM(CASE WHEN source = 'rebate' THEN amount_cents ELSE 0 END) as rebate,
                SUM(CASE WHEN source = 'rescue_packet' THEN amount_cents ELSE 0 END) as packet,
                SUM(period_deposit) as deposit, SUM(period_wager) as wager, SUM(period_loss) as loss")
            ->orderBy('platform_name')->get();
        $totals = [];
        foreach (['rebate', 'packet', 'deposit', 'wager', 'loss'] as $field) {
            $totals[$field] = $platforms->reduce(
                fn (BigInteger $sum, object $row): BigInteger => $sum->plus($row->{$field} ?? 0), BigInteger::zero());
        }

        return ['totals' => $totals, 'platforms' => $platforms];
    }

    public function settlementPercent(): ?string
    {
        $data = $this->calculation ?? [];
        $micros = match ($this->source) {
            'rebate' => isset($data['rebate_percent']) ? PointRules::toUnits((string) $data['rebate_percent']) : null,
            'rescue_fund' => $data['settings']['percent_micros'] ?? null,
            'rescue_packet' => isset($data['maximum_percent_micros'], $data['actual_percent_micros'])
                ? $data['maximum_percent_micros'] - $data['actual_percent_micros'] : null,
        };

        return $micros === null ? null : rtrim(rtrim(PointRules::display((int) $micros), '0'), '.').'%';
    }
}

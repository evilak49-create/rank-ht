<?php

namespace App\Models;

use App\Points\PointRules;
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
        return ['calculation' => 'array', 'amount_cents' => 'integer', 'settled_at' => 'datetime'];
    }

    public static function history(): Builder
    {
        $rebates = DB::table('point_quotes as quotes')->leftJoin('platforms', 'platforms.id', '=', 'quotes.platform_id')
            ->whereNotNull('quotes.confirmed_at')->where('quotes.rebate_cents', '>', 0)
            ->selectRaw("CONCAT('RB-', quotes.id) as id, 'rebate' as source")
            ->addSelect(['quotes.member_id', 'platforms.name as platform_name', 'quotes.rebate_cents as amount_cents',
                'quotes.snapshot as calculation', 'quotes.confirmed_at as settled_at']);
        $claims = DB::table('rescue_fund_claims')->whereNotNull('credited_at')
            ->selectRaw("CONCAT('RF-', id) as id, 'rescue_fund' as source")
            ->addSelect(['member_id', 'platform_name', 'amount_cents', 'calculation', 'credited_at as settled_at']);
        $packets = DB::table('rescue_packets')->where('release_at', '<=', now())
            ->selectRaw("CONCAT('RP-', id) as id, 'rescue_packet' as source")
            ->addSelect(['member_id', 'platform_name', 'amount_cents', 'calculation', 'release_at as settled_at']);

        return self::query()->fromSub($rebates->unionAll($claims)->unionAll($packets), 'rebate_records')->with('member');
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

    public function periodWager(): ?int
    {
        $data = $this->calculation ?? [];
        if (isset($data['valid_bet_cents'])) {
            return (int) $data['valid_bet_cents'];
        }
        [$start, $end] = match ($this->source) {
            'rescue_fund' => ['period_start_snapshot', 'period_end_snapshot'],
            'rescue_packet' => ['start', 'end'],
            default => [null, null],
        };

        return isset($data[$start]['valid_bet_cents'], $data[$end]['valid_bet_cents'])
            ? (int) $data[$end]['valid_bet_cents'] - (int) $data[$start]['valid_bet_cents'] : null;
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

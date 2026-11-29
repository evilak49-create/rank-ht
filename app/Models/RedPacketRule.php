<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['threshold_cents', 'page_copy', 'ratio_bps', 'daily_min_cents', 'daily_max_cents', 'invite_requirements', 'user_id'])]
class RedPacketRule extends Model
{
    public const DEFAULT_RATIOS = ['initial_min' => 8500, 'initial_max' => 9500, 'invite_min' => 5000, 'invite_max' => 7000];

    public const INVITE_REQUIREMENTS = ['binding' => '绑定平台', 'deposit' => '存款'];

    public function inviteRequirements(): array
    {
        return $this->invite_requirements ?? array_keys(self::INVITE_REQUIREMENTS);
    }

    public function ratios(): array
    {
        return ($this->ratio_bps ?? []) + self::DEFAULT_RATIOS;
    }

    protected function casts(): array
    {
        return ['threshold_cents' => 'integer', 'page_copy' => 'array', 'ratio_bps' => 'array',
            'daily_min_cents' => 'integer', 'daily_max_cents' => 'integer', 'invite_requirements' => 'array'];
    }
}

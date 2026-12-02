<?php

namespace App\Http\Controllers;

use App\Activities\RecordDateRange;
use App\Models\RescuePacket;
use App\Points\RescuePackets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RescuePacketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $dates = RecordDateRange::fromRequest($request);
        $filters = $request->validate([
            'platform_name' => ['nullable', 'string', 'max:120'],
            'platform_name_exact' => ['nullable', 'string', 'max:120'],
        ]);
        $query = RescuePacket::query()->where('member_id', $request->user()->id);
        $pendingOnly = $request->boolean('pending_only');
        $platformNames = $pendingOnly ? [] : (clone $query)
            ->where(fn ($visible) => $visible->whereNotNull('opened_at')->orWhere('release_at', '<=', now()))
            ->distinct()->orderBy('platform_name')->pluck('platform_name');
        $exactName = trim($filters['platform_name_exact'] ?? '');
        $name = trim($filters['platform_name'] ?? '');
        if ($exactName !== '') {
            $query->where('platform_name', $exactName);
        } elseif ($name !== '') {
            $pattern = '%'.strtr($name, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("LOWER(platform_name) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
        }
        $pending = $dates->apply(clone $query, 'release_at')->whereNull('opened_at')->where('release_at', '<=', now())
            ->orderBy('release_at')->orderBy('id')->get()->map(fn (RescuePacket $packet) => $this->item($packet));
        $records = $pendingOnly ? null : $dates->apply($query, 'opened_at')->whereNotNull('opened_at')
            ->latest('opened_at')->orderByDesc('id')->paginate(20)->appends($dates->filters + $filters)
            ->through(fn (RescuePacket $packet) => $this->item($packet));

        $payload = compact('pending', 'records');
        if (! $pendingOnly) {
            $payload['platform_names'] = $platformNames;
        }

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    public function open(Request $request, RescuePackets $packets, int $packet): JsonResponse
    {
        return response()->json(['data' => $this->item($packets->open($request->user(), $packet))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function rain(Request $request, RescuePackets $packets, int $packet): JsonResponse
    {
        return response()->json(['play' => $packets->markRainSeen($request->user(), $packet)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function item(RescuePacket $packet): array
    {
        return [
            'id' => $packet->id,
            'platform_name' => $packet->platform_name,
            'business_day' => $packet->business_day,
            'release_at' => $packet->release_at?->toISOString(),
            'rain_seen' => $packet->rain_seen_at !== null,
            ...($packet->opened_at === null ? [] : [
                'amount_cents' => $packet->amount_cents, 'opened_at' => $packet->opened_at->toISOString(),
            ]),
        ];
    }
}

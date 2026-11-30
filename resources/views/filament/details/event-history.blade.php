<ol role="list" aria-label="处理记录" style="list-style: none; margin: 0; padding: 0; display: grid; gap: 0.6rem;">
    @forelse ($events as $event)
        <li style="min-width: 0; padding: 0.75rem 0.95rem; border: 1px solid rgb(128 128 128 / 22%); border-radius: 0.65rem; overflow-wrap: anywhere;">
            <div style="font-weight: 650;">{{ $event['title'] }}</div>
            <div style="display: flex; flex-wrap: wrap; gap: 0.25rem 1rem; margin-top: 0.25rem; font-size: 0.8125rem; opacity: 0.8;">
                <time datetime="{{ str_replace(' ', 'T', $event['time']) }}" style="font-variant-numeric: tabular-nums;">{{ $event['time'] }}</time>
                @if (filled($event['operator']))
                    <span>操作人 {{ $event['operator'] }}</span>
                @endif
            </div>
            @if (filled($event['reference'] ?? null))
                <div style="margin-top: 0.4rem; font-size: 0.875rem;">出款单号 {{ $event['reference'] }}</div>
            @endif
            @if (filled($event['reason'] ?? null))
                <div style="margin-top: 0.4rem; font-size: 0.875rem; white-space: pre-wrap;">拒绝原因 {{ $event['reason'] }}</div>
            @endif
        </li>
    @empty
        <li style="padding: 1rem; text-align: center; opacity: 0.75;">暂无处理记录</li>
    @endforelse
</ol>

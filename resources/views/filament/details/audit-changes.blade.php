<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); gap: 0.85rem; align-items: start;">
    @foreach ($groups as $heading => $group)
        <x-filament::section compact>
            <x-slot name="heading">{{ $heading }}</x-slot>

            @if (isset($group['fields']))
                @include('filament.details.fields', ['fields' => $group['fields']])
            @endif

            @if (isset($group['items']))
                @if ($group['items'] === [])
                    <p style="margin-top: 0.35rem; opacity: 0.75;">{{ $group['empty'] ?? '无' }}</p>
                @else
                    <ul style="display: flex; flex-wrap: wrap; gap: 0.35rem; margin: 0.55rem 0 0; padding: 0; list-style: none; overflow-wrap: anywhere;">
                        @foreach ($group['items'] as $item)
                            <li style="min-width: 0;"><x-filament::badge color="gray">{{ $item }}</x-filament::badge></li>
                        @endforeach
                    </ul>
                @endif
            @endif
        </x-filament::section>
    @endforeach
</div>

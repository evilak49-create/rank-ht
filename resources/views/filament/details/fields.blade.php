<dl style="display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 9rem), 1fr)); gap: 0.9rem 1.25rem; margin: 0;">
    @foreach ($fields as $label => $value)
        <div style="min-width: 0;">
            <dt style="font-size: 0.8125rem; opacity: 0.75;">{{ $label }}</dt>
            <dd style="margin: 0.2rem 0 0; font-weight: 600; font-variant-numeric: tabular-nums; overflow-wrap: anywhere;">{{ $value ?? '—' }}</dd>
        </div>
    @endforeach
</dl>

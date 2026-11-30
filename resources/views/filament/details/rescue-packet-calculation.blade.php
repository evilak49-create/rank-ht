<div style="display: grid; gap: 0.85rem;">
    <div style="padding: 1rem 1.15rem; border: 1px solid rgb(128 128 128 / 22%); border-radius: 0.75rem; background: rgb(128 128 128 / 7%);">
        <p style="font-size: 0.8125rem; opacity: 0.78;">救援红包金额</p>
        <p style="margin-top: 0.2rem; font-size: 1.75rem; line-height: 1.2; font-weight: 700; font-variant-numeric: tabular-nums;">{{ $amount }}</p>
        <p style="margin-top: 0.55rem; font-size: 0.875rem;">本次返利充值 ×（最高返利档 − 实际返利档）</p>
    </div>

    @foreach ($groups as $heading => $fields)
        <x-filament::section compact>
            <x-slot name="heading">{{ $heading }}</x-slot>
            @include('filament.details.fields', ['fields' => $fields])
        </x-filament::section>
    @endforeach
</div>

<div style="display:flex;flex-direction:column;gap:6px;max-width:100%;">
    @forelse ($getState() ?? [] as $item)
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <span style="font-size:13px;font-weight:600;">
                {{ $item['title'] }}
            </span>

            <span style="flex-shrink:0;">
                <x-filament::badge :color="$item['color']" :icon="$item['icon']" :tooltip="$item['tooltip']">
                    {{ $item['label'] }}
                </x-filament::badge>
            </span>
        </div>
    @empty
        <span style="color:#6b7280;">—</span>
    @endforelse
</div>

@forelse($breakdownItems as $item)
    @php
        $percentage = $totalUnits > 0 ? round(($item->count / $totalUnits) * 100, 1) : 0;
        $label = $item->{$field} ?: $fallback;
    @endphp
    <div>
        <div style="display: flex; justify-content: space-between; gap: 12px; font-size: 12.5px; font-weight: 700; margin-bottom: 4px;">
            <span>{{ $label }}</span>
            <span>{{ number_format($item->count) }} ({{ $percentage }}%)</span>
        </div>
        <div style="background: #e2e8f0; height: 7px; border-radius: 999px; overflow: hidden;">
            <div style="background: {{ $color }}; height: 100%; width: {{ $percentage }}%;"></div>
        </div>
    </div>
@empty
    <p style="font-size: 13px; color: #64748b; margin: 0;">No vehicles recorded yet.</p>
@endforelse

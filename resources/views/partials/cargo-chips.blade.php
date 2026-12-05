@php
    $chipItems = [];
    if (! empty($raw)) {
        foreach (explode(',', (string) $raw) as $part) {
            $clean = trim($part);
            if ($clean !== '' && strtolower($clean) !== 'none') {
                $chipItems[] = $clean;
            }
        }
    }
    if (empty($chipItems) && ($qty ?? 0) > 0) {
        $chipItems[] = $qty.' item(s)';
    }
    $visibleChips = array_slice($chipItems, 0, 2);
    $hiddenChips = array_slice($chipItems, 2);
@endphp

@if(count($chipItems) > 0)
    <div class="cargo-items-list">
        @foreach($visibleChips as $label)
            <span class="cargo-item-chip" title="{{ $label }}">{{ $label }}</span>
        @endforeach
        @if(count($hiddenChips) > 0)
            <details class="cargo-more">
                <summary>
                    <span class="more-open">+{{ count($hiddenChips) }} more</span>
                    <span class="more-close">Show less</span>
                </summary>
                <div class="cargo-more-list">
                    @foreach($hiddenChips as $label)
                        <span class="cargo-item-chip is-full" title="{{ $label }}">{{ $label }}</span>
                    @endforeach
                </div>
            </details>
        @endif
    </div>
@else
    <span class="muted">None</span>
@endif

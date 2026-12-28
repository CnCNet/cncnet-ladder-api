<span class="queue-wait-player">
    <span>{{ $player?->username ?? 'Unknown' }}</span>
    @if ($restricted)
        <span class="badge text-bg-warning">Restricted</span>
    @endif
    @if ($observer)
        <span class="badge text-bg-secondary">Observer</span>
    @endif
</span>

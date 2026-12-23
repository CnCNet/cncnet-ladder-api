{{-- Shown wherever Quick Match rules are needed but the ladder has none. --}}
<div class="player-box player-card ladder-setup-qm-disabled">
    @if ($compact ?? false)
        <h5 class="ladder-setup-card-title">Quick Match</h5>
        <p class="mb-0">Quick Match is not enabled for this ladder. Use the <strong>Enable QuickMatch</strong> button on the Matchmaking tab to configure these settings.</p>
    @else
        <h5 class="ladder-setup-card-title">Quick Match is not enabled for this ladder</h5>
        <p>Enabling Quick Match creates a set of default rules that you can then adjust on the Matchmaking, Scoring and Game &amp; Client tabs.</p>
        <form method="POST" action="rules">
            @csrf
            <input type="hidden" name="id" value="new">
            <button type="submit" class="btn btn-primary btn-md">Enable QuickMatch</button>
        </form>
    @endif
</div>

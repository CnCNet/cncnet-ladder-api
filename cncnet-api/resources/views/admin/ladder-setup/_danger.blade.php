@if ($rule !== null)
    <div class="player-box player-card border border-danger ladder-setup-danger">
        <h5 class="ladder-setup-card-title text-danger">Delete Quick Match rules</h5>
        <p>
            Permanently deletes this ladder's Quick Match rules (matchmaking, scoring, faction, map and client settings).
            Quick Match will be disabled until it is enabled again, which recreates the default rules.
        </p>

        <form method="POST" action="rules" id="deleteQmRulesForm"
            onsubmit="return confirm('This action will delete the quick match rules permanently.');">
            @csrf
            <input type="hidden" name="id" value="{{ $rule->id }}">
            <button type="submit" name="submit" value="delete" class="btn btn-danger" id="deleteQmRulesBtn">Delete Quick Match rules</button>
        </form>
    </div>
@else
    @include('admin.ladder-setup._qm-disabled')
@endif

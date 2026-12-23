@if ($rule !== null)
    <div class="player-box player-card">
        <h5 class="ladder-setup-card-title">Game &amp; client</h5>

        <form method="POST" action="rules">
            @csrf
            <input type="hidden" name="id" value="{{ $rule->id }}">

            <div class="row g-3 mb-3">
                <div class="col-12 col-md-4">
                    <label for="qm_bail_time" class="form-label">Bail Time (seconds)</label>
                    <input id="qm_bail_time" type="number" name="bail_time" class="form-control" value="{{ $rule->bail_time }}" />
                </div>

                <div class="col-12 col-md-4">
                    <label for="qm_bail_fps" class="form-label">Bail FPS</label>
                    <input id="qm_bail_fps" type="number" name="bail_fps" class="form-control" value="{{ $rule->bail_fps }}" />
                </div>

                <div class="col-12 col-md-4">
                    <label for="qm_replays" class="form-label">Replays
                        <span class="material-symbols-outlined ladder-setup-help" data-bs-toggle="tooltip" title="Records a replay per player and uploads it after the match. Only supported on RA2/YR ladders. Staff can always download; this setting decides who else can.">help</span>
                    </label>
                    <select id="qm_replays" name="replays" class="form-control">
                        <option value="{{ \App\Models\QmLadderRules::REPLAYS_DISABLED }}" @if ((int) $rule->replays === \App\Models\QmLadderRules::REPLAYS_DISABLED) selected @endif>Disabled</option>
                        <option value="{{ \App\Models\QmLadderRules::REPLAYS_TESTERS }}" @if ((int) $rule->replays === \App\Models\QmLadderRules::REPLAYS_TESTERS) selected @endif>Enabled - testers can download</option>
                        <option value="{{ \App\Models\QmLadderRules::REPLAYS_ALL }}" @if ((int) $rule->replays === \App\Models\QmLadderRules::REPLAYS_ALL) selected @endif>Enabled - everyone can download</option>
                    </select>
                </div>

                <div class="col-12">
                    <label for="qm_ladder_rules_message" class="form-label">Ladder Rules Message</label>
                    <textarea id="qm_ladder_rules_message" name="ladder_rules_message" rows="12" class="form-control">{{ $rule->ladder_rules_message }}</textarea>
                </div>

                <div class="col-12">
                    <label for="qm_ladder_discord" class="form-label">Ladder Discord Url</label>
                    <input id="qm_ladder_discord" type="text" name="ladder_discord" class="form-control" value="{{ $rule->ladder_discord }}" />
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save game &amp; client</button>
        </form>
    </div>
@else
    @include('admin.ladder-setup._qm-disabled')
@endif

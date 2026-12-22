<form method="POST" action="/account/settings">
    @csrf

    <div class="row g-3">
        @if ($userSettings->isRanked2v2Locked())
            @if ($limited2v2Ladders->isEmpty())
                <div class="col-12">
                    <div class="player-box player-card">
                        <h5 class="account-settings-card-title">Ranked 2v2 locked</h5>
                        <div class="alert alert-info mb-0">
                            <p class="mb-2">
                                Ranked 2v2 isn't unlocked for your account yet. Our community is small, so we keep competitive 2v2 matches fair
                                for teammates and opponents by recommending newer players practice in unranked 2v2 first.
                            </p>
                            <p class="mb-2">This is not a ban. Your other ladders are not affected.</p>
                            <p class="mb-0">
                                Once you've improved, ask an admin to review your access on the
                                <a href="https://discord.gg/grHVS7DZsJ" target="_blank" rel="noopener noreferrer">CnCNet Discord</a>.
                            </p>
                        </div>
                    </div>
                </div>
            @else
                <div class="col-12">
                    <div class="player-box player-card">
                        <h5 class="account-settings-card-title">Ranked 2v2 limited matchmaking</h5>
                        <div class="alert alert-info mb-0">
                            <p class="mb-2">
                                You can play ranked 2v2 on {{ $limited2v2Ladders->pluck('name')->implode(', ') }}. To keep matches fair, you are only
                                matched with players who have a similar ELO rating, so you may wait longer for a match.
                            </p>
                            @if ($locked2v2Ladders->isNotEmpty())
                                <p class="mb-2">Still locked for your account: {{ $locked2v2Ladders->pluck('name')->implode(', ') }}.</p>
                            @endif
                            <p class="mb-2">This is not a ban. Your other ladders are not affected.</p>
                            <p class="mb-0">
                                Once you've improved, ask an admin to review your access on the
                                <a href="https://discord.gg/grHVS7DZsJ" target="_blank" rel="noopener noreferrer">CnCNet Discord</a>.
                            </p>
                        </div>
                    </div>
                </div>
            @endif
        @endif

        <div class="col-12 col-lg-6">
            <div class="player-box player-card h-100">
                <h5 class="account-settings-card-title">Ladder AI Bot</h5>
                <p class="form-text">
                    This preference is only for the {{ \App\Helpers\LeagueHelper::getLeagueNameByTier(2) }}.
                    If no matches are found after some time you are matched against an AI.
                </p>
                <div class="form-check form-switch">
                    <input type="hidden" name="match_ai" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="settings_match_ai"
                        name="match_ai" value="1" @checked($userSettings->match_ai)>
                    <label class="form-check-label" for="settings_match_ai">Enable matches against AI</label>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="player-box player-card h-100">
                <h5 class="account-settings-card-title">Skip Score Screen</h5>
                <p class="form-text">Go straight back to the client when a match ends.</p>
                <div class="form-check form-switch">
                    <input type="hidden" name="skip_score_screen" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="settings_skip_score_screen"
                        name="skip_score_screen" value="1" @checked($userSettings->skip_score_screen)>
                    <label class="form-check-label" for="settings_skip_score_screen">Skip the score screen after a match ends</label>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="player-box player-card h-100">
                <h5 class="account-settings-card-title">Ladder Point Filter</h5>
                <div class="alert alert-warning">
                    <strong>Advanced players only!</strong> Disabling this as a new player is strongly discouraged.
                </div>
                <p class="form-text">
                    Disabling the Point Filter lets you match against players outside your point range in 1v1 and 2v2 Quick Match.
                    Opponents will also need it disabled.
                    In 2v2, the point check is only skipped between players who have both disabled it, so players who keep the filter on are still matched near their own points.
                    You are still only matched within your own league.
                </p>
                <div class="form-check form-switch">
                    <input type="hidden" name="disabledPointFilter" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="settings_disabled_point_filter"
                        name="disabledPointFilter" value="1" @checked($userSettings->disabledPointFilter)>
                    <label class="form-check-label" for="settings_disabled_point_filter">Disable Point Filter &amp; match with anyone</label>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-6">
            <div class="player-box player-card h-100">
                <h5 class="account-settings-card-title">Match Any Map</h5>
                <div class="form-check form-switch">
                    <input type="hidden" name="match_any_map" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="settings_match_any_map"
                        name="match_any_map" value="1" @checked($userSettings->match_any_map)>
                    <label class="form-check-label" for="settings_match_any_map">Allow matching on any map regardless of your rank</label>
                </div>
                <p class="form-text mt-2 mb-0">
                    Used when both matched players have this option selected. Affects ladders which use map divisions, like RA2.
                </p>
            </div>
        </div>
    </div>

    <div class="mt-4">
        <button type="submit" class="btn btn-primary">Save</button>
    </div>
</form>

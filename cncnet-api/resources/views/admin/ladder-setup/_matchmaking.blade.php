@if ($rule !== null)
    <div class="player-box player-card">
        <h5 class="ladder-setup-card-title">Matchmaking</h5>

        <form method="POST" action="rules">
            @csrf
            <input type="hidden" name="id" value="{{ $rule->id }}">

            <div class="row g-3 mb-3">
                <div class="col-12 col-md-6">
                    <label for="qm_player_count" class="form-label">Player Count</label>
                    <input id="qm_player_count" type="number" name="player_count" class="form-control" value="{{ $rule->player_count }}" />
                </div>
                <div class="col-12 col-md-6">
                    <label for="qm_match_ai_after_seconds" class="form-label">Match AI after (seconds)</label>
                    <input id="qm_match_ai_after_seconds" type="number" name="match_ai_after_seconds" class="form-control" value="{{ $rule->match_ai_after_seconds }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_max_difference" class="form-label">Matchup rating filter</label>
                    <input id="qm_max_difference" type="number" name="max_difference" class="form-control" value="{{ $rule->max_difference }}" />
                </div>
                <div class="col-12 col-md-6">
                    <label for="qm_rating_per_second" class="form-label">Filter - rating per q-second</label>
                    <input id="qm_rating_per_second" type="number" step="0.05" name="rating_per_second" class="form-control" value="{{ $rule->rating_per_second }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_max_points_difference" class="form-label">Matchup points filter</label>
                    <input id="qm_max_points_difference" type="number" name="max_points_difference" class="form-control" value="{{ $rule->max_points_difference }}" />
                </div>
                <div class="col-12 col-md-6">
                    <label for="qm_points_per_second" class="form-label">Filter - points per q-second</label>
                    <input id="qm_points_per_second" type="number" step="0.05" name="points_per_second" class="form-control" value="{{ $rule->points_per_second }}" />
                </div>

                <div class="col-12">
                    <label for="qm_restricted_elo_range" class="form-label">Restricted player ELO range</label>
                    <input id="qm_restricted_elo_range" type="number" min="0" max="10000" step="1" name="restricted_elo_range" class="form-control" value="{{ $rule->restricted_elo_range }}" />
                    <div class="form-text">
                        2v2 ladders only. Users with "Unrestricted 2v2 matchmaking" unticked can queue here, but only match players within this many ELO points.
                        It never widens with wait time. 0 keeps them locked out.
                    </div>
                </div>
                <div class="col-12">
                    <label for="qm_restricted_assumed_elo" class="form-label">Restricted player assumed ELO</label>
                    <input id="qm_restricted_assumed_elo" type="number" min="0" max="10000" step="1" name="restricted_assumed_elo" class="form-control" value="{{ $rule->restricted_assumed_elo }}" />
                    <div class="form-text">
                        Restricted players with fewer than {{ \App\Models\QmLadderRules::RESTRICTED_MIN_RATED_GAMES }} rated games count as this ELO, or their own if it is lower.
                    </div>
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_point_filter_rank_threshold" class="form-label">Min Rank for Pt Filter to be Disabled</label>
                    <input id="qm_point_filter_rank_threshold" min="0" type="number" name="point_filter_rank_threshold" class="form-control" value="{{ $rule->point_filter_rank_threshold }}" />
                </div>
                <div class="col-12 col-md-6">
                    <label for="qm_tier2_rating" class="form-label">Tier 2 If Rating Below</label>
                    <input id="qm_tier2_rating" type="number" name="tier2_rating" class="form-control" value="{{ $rule->tier2_rating }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_max_active_players" class="form-label">Max Active Players Allowed per User</label>
                    <input id="qm_max_active_players" type="text" name="max_active_players" class="form-control" value="{{ $rule->max_active_players }}" />
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save matchmaking</button>
        </form>
    </div>
@else
    @include('admin.ladder-setup._qm-disabled')
@endif

<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="player-box player-card">
            <h5 class="ladder-setup-card-title">Map pool</h5>

            <form method="POST" action="mappool">
                @csrf
                <input type="hidden" name="ladder_id" value="{{ $ladder->id }}" />
                <div class="mb-2">
                    <label for="mapPoolSelector" class="form-label">Active map pool</label>
                    <select id="mapPoolSelector" name="map_pool_id" class="form-control border">
                        <option value=""></option>
                        @foreach ($mapPools as $pool)
                            <option value="{{ $pool->id }}" @if ($pool->id == $ladder->map_pool_id) selected @endif>{{ $pool->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-secondary btn-md">Set</button>
                    <a class="btn btn-secondary btn-md" id="editMapPool" href="mappool/{{ $ladder->map_pool_id }}/edit">Edit</a>
                    <button type="button" class="btn btn-secondary btn-md" data-bs-toggle="modal" data-bs-target="#newMapPool">New</button>
                    <button type="button" class="btn btn-secondary btn-md" id="doClone" data-bs-toggle="modal" data-bs-target="#cloneMapPool">Clone</button>
                </div>
            </form>
        </div>

        @if ($rule !== null)
            <div class="player-box player-card">
                <h5 class="ladder-setup-card-title">Quick Match map rules</h5>

                <form method="POST" action="rules">
                    @csrf
                    <input type="hidden" name="id" value="{{ $rule->id }}">

                    <div class="row g-3 mb-3">
                        <div class="col-12 col-sm-6">
                            <label for="qm_map_vetoes" class="form-label">Map Vetoes</label>
                            <input id="qm_map_vetoes" type="number" name="map_vetoes" class="form-control" value="{{ $rule->map_vetoes }}" />
                        </div>
                        <div class="col-12 col-sm-6">
                            <label for="qm_reduce_map_repeats" class="form-label">Reduce Map Repeats</label>
                            <input id="qm_reduce_map_repeats" min="0" type="number" name="reduce_map_repeats" class="form-control" value="{{ $rule->reduce_map_repeats }}" />
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="qm_show_map_preview" class="form-label">Show Map Preview in Client</label>
                        <select id="qm_show_map_preview" name="show_map_preview" class="form-control">
                            <option value="1" @if ($rule->show_map_preview) selected @endif>Yes</option>
                            <option value="0" @if (!$rule->show_map_preview) selected @endif>No</option>
                        </select>
                    </div>

                    <div class="form-check mb-3">
                        <input type="hidden" name="use_elo_map_picker" value="0" />
                        <input class="form-check-input" type="checkbox" id="qm_use_elo_map_picker" name="use_elo_map_picker" value="1"
                            @if ($rule->use_elo_map_picker) checked @endif />
                        <label class="form-check-label" for="qm_use_elo_map_picker">Use Elo Based Map Picker</label>
                    </div>

                    <div class="mb-3">
                        <label for="qm_team_map_unlock_games" class="form-label">Team ladder: games to unlock all map tiers</label>
                        <input id="qm_team_map_unlock_games" type="number" min="0" name="team_map_unlock_games" class="form-control"
                            value="{{ $rule->team_map_unlock_games }}" />
                        <p class="form-text mb-0">
                            Team (2v2) ladders only. Players with fewer lifetime games on this ladder only get tier 1 maps; after that they get all maps
                            unless they choose fewer in their account settings. 0 turns this off.
                        </p>
                    </div>

                    <button type="submit" class="btn btn-primary">Save map rules</button>
                </form>
            </div>
        @else
            @include('admin.ladder-setup._qm-disabled', ['compact' => true])
        @endif
    </div>

    <div class="col-12 col-lg-6">
        <div class="player-box player-card">
            <h5 class="ladder-setup-card-title">Ladder spawn options</h5>

            @if ($spawnOptionValues->isNotEmpty())
                <div class="row g-2 d-none d-sm-flex text-muted small mb-1">
                    <div class="col-sm-5">Option</div>
                    <div class="col-sm-3">Value</div>
                </div>
            @endif

            @foreach ($spawnOptionValues as $sov)
                @include('admin.ladder-setup._spawn-option-row', ['sov' => $sov])
            @endforeach

            <hr>

            @include('admin.ladder-setup._spawn-option-row', ['sov' => (object) ['id' => 'new', 'spawn_option_id' => null]])
        </div>
    </div>
</div>

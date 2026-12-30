<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="player-box player-card">
            <h5 class="ladder-setup-card-title">Ladder details</h5>

            <form method="POST" action="ladder">
                @csrf

                <div class="mb-3">
                    <label for="ladder_name" class="form-label">Ladder Name</label>
                    <input id="ladder_name" name="name" type="text" class="form-control" value="{{ $ladder->name }}" />
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-12 col-sm-6">
                        <label for="ladder_abbreviation" class="form-label">Abbreviation</label>
                        <input id="ladder_abbreviation" name="abbreviation" type="text" class="form-control" value="{{ $ladder->abbreviation }}" />
                    </div>
                    <div class="col-12 col-sm-6">
                        <label for="ladder_game" class="form-label">Game</label>
                        <input id="ladder_game" name="game" type="text" class="form-control" value="{{ $ladder->game }}" />
                    </div>
                </div>

                <div class="mb-3">
                    <label for="gameObjectSchema" class="form-label">Game Object Schema</label>
                    <select name="game_object_schema_id" id="gameObjectSchema" class="form-control">
                        <option value=""></option>
                        @foreach ($objectSchemas as $gos)
                            <option value="{{ $gos->id }}" @if ($ladder->game_object_schema_id == $gos->id) selected @endif>{{ $gos->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-12 col-sm-6">
                        <label for="ladderType" class="form-label">Ladder Type</label>
                        <select name="ladder_type" id="ladderType" class="form-control">
                            @foreach ($ladderTypes as $ladder_type)
                                <option value="{{ $ladder_type }}" @if ($ladder->ladder_type == $ladder_type) selected @endif>{{ $ladder_type }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-sm-6">
                        <label for="privateLadder" class="form-label">Visibility</label>
                        <select name="private" id="privateLadder" class="form-control">
                            <option value="0" @if (!$ladder->private) selected @endif>Public</option>
                            <option value="1" @if ($ladder->private) selected @endif>Private</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="matchReportsEnabled" class="form-label">Match reports</label>
                    <select name="match_reports_enabled" id="matchReportsEnabled" class="form-control">
                        <option value="0" @if (!$ladder->match_reports_enabled) selected @endif>Off</option>
                        <option value="1" @if ($ladder->match_reports_enabled) selected @endif>On</option>
                    </select>
                </div>

                <button type="submit" class="btn btn-primary btn-md">Save ladder details</button>
            </form>
        </div>
    </div>

    @if ($user->isGod() || $user->isLadderAdmin($ladder))
        <div class="col-12 col-lg-6">
            <div class="player-box player-card" id="ladderAlertsCard">
                <h5 class="ladder-setup-card-title">Ladder alerts</h5>
                <label for="alertList" class="form-label">Active alerts</label>
                <select id="alertList" class="form-control" size="4">
                    @foreach ($alerts as $alert)
                        <option value="{{ $alert->id }}">{{ $alert->message }}</option>
                    @endforeach
                    <option value="new">&lt;new&gt;</option>
                </select>
                <button type="button" class="btn btn-primary btn-md mt-2" data-bs-toggle="modal" data-bs-target="#editAlert">Edit</button>
            </div>
        </div>
    @endif
</div>

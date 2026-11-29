<form method="POST" action="/account/settings">
    @csrf

    <div class="player-box player-card">
        <h5 class="account-settings-card-title">Observer Mode</h5>
        <div class="alert alert-info">
            <strong>Invite only, strictly for streaming games.</strong>
            Watch any match on any ladder. You <strong>must</strong> be streaming on Twitch while observing.
        </div>

        @php($mode = $userSettings->observer_mode ?: \App\Models\UserSettings::OBSERVER_MODE_PLAY)

        <div class="form-check mb-2">
            <input class="form-check-input" type="radio" name="observer_mode" id="settings_observer_mode_play"
                value="play" @checked($mode === 'play')>
            <label class="form-check-label" for="settings_observer_mode_play">
                <strong>Play Only</strong> - Join matches as player only
            </label>
        </div>
        <div class="form-check mb-2">
            <input class="form-check-input" type="radio" name="observer_mode" id="settings_observer_mode_play_and_observe"
                value="play_and_observe" @checked($mode === 'play_and_observe')>
            <label class="form-check-label" for="settings_observer_mode_play_and_observe">
                <strong>Play &amp; Observe</strong> - Join as player if selected, otherwise observe if excluded
            </label>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="radio" name="observer_mode" id="settings_observer_mode_observe_only"
                value="observe_only" @checked($mode === 'observe_only')>
            <label class="form-check-label" for="settings_observer_mode_observe_only">
                <strong>Observe Only</strong> - Always observe, never play
            </label>
        </div>
    </div>

    <div class="mt-4">
        <button type="submit" class="btn btn-primary">Save</button>
    </div>
</form>

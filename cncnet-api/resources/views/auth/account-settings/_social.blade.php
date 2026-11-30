<form method="POST" action="/account/settings">
    @csrf

    <div class="player-box player-card">
        <h5 class="account-settings-card-title">Social profiles</h5>
        <p class="form-text">
            These will be shown on all your ladder profiles.
            <strong class="highlight">Enter usernames only, not URLs to your social profiles.</strong>
        </p>

        <div class="row g-3">
            <div class="col-12 col-md-6 col-lg-4">
                <label for="settings_twitch" class="form-label">Twitch username</label>
                <input id="settings_twitch" type="text" class="form-control @error('twitch_profile') is-invalid @enderror"
                    name="twitch_profile" value="{{ old('twitch_profile', $user->twitch_profile) }}"
                    placeholder="e.g. myTwitchUsername" maxlength="255">
                @error('twitch_profile')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-12 col-md-6 col-lg-4">
                <label for="settings_discord" class="form-label">Discord username</label>
                <input id="settings_discord" type="text" class="form-control @error('discord_profile') is-invalid @enderror"
                    name="discord_profile" value="{{ old('discord_profile', $user->discord_profile) }}"
                    placeholder="Enter your Discord username only" maxlength="255">
                @error('discord_profile')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            </div>

            <div class="col-12 col-md-6 col-lg-4">
                <label for="settings_youtube" class="form-label">YouTube channel name</label>
                <input id="settings_youtube" type="text" class="form-control @error('youtube_profile') is-invalid @enderror"
                    name="youtube_profile" value="{{ old('youtube_profile', $user->youtube_profile) }}"
                    placeholder="e.g. myYouTubeChannel" maxlength="255">
                @error('youtube_profile')
                    <div class="invalid-feedback d-block">{{ $message }}</div>
                @enderror
            </div>
        </div>
    </div>

    <div class="mt-4">
        <button type="submit" class="btn btn-primary">Save</button>
    </div>
</form>

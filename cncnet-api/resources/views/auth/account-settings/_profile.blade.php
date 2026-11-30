<form method="POST" action="/account/settings" enctype="multipart/form-data" id="profileSettingsForm">
    @csrf

    <div class="row g-3">
        <div class="col-12 col-lg-6">
            <div class="player-box player-card h-100">
                <h5 class="account-settings-card-title">Ladder Anonymity</h5>
                <p class="form-text">
                    Keeps ladder usernames anonymous. This will hide certain features or stats from your profiles.
                </p>
                <div class="form-check form-switch">
                    <input type="hidden" name="is_anonymous" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="settings_is_anonymous"
                        name="is_anonymous" value="1" @checked($userSettings->is_anonymous)>
                    <label class="form-check-label" for="settings_is_anonymous">Enable Anonymity</label>
                </div>
            </div>
        </div>

        @if ($user->getIsAllowedToUploadAvatarOrEmoji())
            <div class="col-12 col-lg-6">
                <div class="player-box player-card h-100">
                    <h5 class="account-settings-card-title">Ladder Avatar</h5>
                    <p class="form-text">
                        <strong>Recommended dimensions are 300x300. Max file size: {{ $avatarMaxKb / 1000 }} MB.
                            File types allowed: jpg, png, gif.</strong>
                    </p>
                    <p class="form-text">
                        Avatars that are not deemed suitable by CnCNet will be removed without warning.
                        Inappropriate images and advertising is not allowed.
                    </p>

                    <div class="mb-3">
                        @include('components.avatar', ['avatar' => $user->getUserAvatar()])
                    </div>

                    <div class="mb-3">
                        <label for="settings_avatar" class="form-label">Upload an avatar</label>
                        <input type="file" class="form-control @error('avatar') is-invalid @enderror" id="settings_avatar"
                            name="avatar" accept=".jpg,.jpeg,.png,.gif">
                        @error('avatar')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>

                    @if ($user->getUserAvatar())
                        <div class="form-check">
                            <input type="hidden" name="removeAvatar" value="0">
                            <input class="form-check-input" type="checkbox" id="settings_remove_avatar" name="removeAvatar" value="1">
                            <label class="form-check-label" for="settings_remove_avatar">Remove avatar</label>
                        </div>
                    @endif
                </div>
            </div>

            <div class="col-12 col-lg-6">
                <div class="player-box player-card h-100">
                    <h5 class="account-settings-card-title">Emoji</h5>
                    <p class="form-text">Pick up to 3 emojis to show alongside your username on the ladder.</p>

                    <input type="hidden" name="user_emoji" id="emojiInput">

                    <div><strong>Current emojis</strong></div>
                    <div class="emoji-container mb-2">{{ $user->getEmoji() }}</div>
                    @error('user_emoji')
                        <div class="invalid-feedback d-block mb-2">{{ $message }}</div>
                    @enderror

                    <div class="form-check mb-3">
                        <input type="hidden" name="remove_emoji" value="0">
                        <input class="form-check-input" type="checkbox" id="settings_remove_emoji" name="remove_emoji" value="1">
                        <label class="form-check-label" for="settings_remove_emoji">Remove emoji</label>
                    </div>

                    <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#emojiModal">
                        Change Emoji
                    </button>
                </div>
            </div>
        @else
            <div class="col-12">
                <div class="alert alert-secondary mb-0">Avatar and emoji uploads are disabled for this account.</div>
            </div>
        @endif
    </div>

    <div class="mt-4">
        <button type="submit" class="btn btn-primary">Save</button>
    </div>
</form>

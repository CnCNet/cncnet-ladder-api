@if ($deletionScheduledFor)
    <div class="player-box player-card">
        <h5 class="account-settings-card-title">Account deletion scheduled</h5>
        <div class="alert alert-warning">
            Your account is scheduled for deletion on <strong>{{ $deletionScheduledFor->copy()->utc()->format('Y-m-d H:i') }} UTC</strong>.
            Until then you can still log in on the website and cancel the deletion. Quick Match and the game client are unavailable while it is pending.
        </div>
        <form method="POST" action="/account/deletion/cancel">
            @csrf
            <button type="submit" class="btn btn-primary">Cancel deletion</button>
        </form>
    </div>
@else
    <x-danger-zone title="Delete account">
            <p class="form-text">
                Your account is scheduled for deletion 7 days after you confirm. You can cancel at any time before then by logging in.
            </p>
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <strong>What is deleted</strong>
                    <ul>
                        <li>Email address, name and alias</li>
                        <li>Social profiles (Twitch, Discord, YouTube)</li>
                        <li>Avatar and account settings</li>
                        <li>IP address and client history</li>
                        <li>Your nicknames are renamed to an anonymous name</li>
                    </ul>
                </div>
                <div class="col-12 col-md-6">
                    <strong>What is kept</strong>
                    <ul>
                        <li>Games played and their results</li>
                        <li>Stats, points, ratings and achievements, under an anonymous name</li>
                    </ul>
                </div>
            </div>

            <form id="accountDeletionForm" method="POST" action="/account/deletion">
                @csrf
                <div class="row g-3 mt-1">
                    <div class="col-12 col-md-6">
                        <label for="deletion_password" class="form-label">Confirm your password</label>
                        <input id="deletion_password" type="password" name="password" autocomplete="current-password" data-confirm-gate="#deleteAccountButton"
                            class="form-control @error('password') is-invalid @enderror">
                        @error('password')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>
                </div>

                <div class="mt-3">
                    <button type="button" id="deleteAccountButton" class="btn btn-danger" disabled data-bs-toggle="modal" data-bs-target="#accountDeletionModal">
                        Delete my account
                    </button>
                </div>

                <div class="modal fade" id="accountDeletionModal" tabindex="-1" aria-labelledby="accountDeletionModalLabel" aria-hidden="true">
                    <div class="modal-dialog">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h5 class="modal-title" id="accountDeletionModalLabel">Delete your account?</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <p>Your personal data will be permanently removed after 7 days. Any linked accounts are deleted with it. This cannot be undone once the 7 days are up.</p>
                                <div class="form-check">
                                    <input class="form-check-input @error('confirm_deletion') is-invalid @enderror" type="checkbox"
                                        id="confirm_deletion" name="confirm_deletion" value="1" required
                                        data-confirm-gate="#confirmDeleteAccountButton">
                                    <label class="form-check-label" for="confirm_deletion">
                                        I understand and want to delete my account.
                                    </label>
                                    @error('confirm_deletion')
                                        <div class="invalid-feedback d-block">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep my account</button>
                                <button type="submit" id="confirmDeleteAccountButton" class="btn btn-danger" disabled>Permanently delete my account</button>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
    </x-danger-zone>
@endif

{{-- Rendered outside the tab panes. Its Save submits only the Profile form. --}}
<div class="modal fade" tabindex="-1" id="emojiModal" aria-labelledby="emojiModalTitle" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="emojiModalTitle">Pick your emoji</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <small>Pick up to 3. Click a selected emoji to remove it.</small>

                <div id="emojiPreview" class="emoji-container emoji-preview my-2"></div>

                <emoji-picker id="emojiPicker" class="account-settings-emoji-picker"></emoji-picker>
            </div>
            <div class="modal-footer">
                <button type="submit" form="profileSettingsForm" class="btn btn-primary">Save</button>
            </div>
        </div>
    </div>
</div>

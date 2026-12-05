@extends('layouts.app')
@section('title', 'Account')

@section('feature')
<x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
    <x-slot name="title">Ladder Account Settings</x-slot>
    <x-slot name="description">
        Profile, social links, Quick Match and observer preferences, and account deletion.
    </x-slot>


    <div class="mini-breadcrumb d-none d-lg-flex">
        <div class="mini-breadcrumb-item">
            <a href="/">
                <span class="material-symbols-outlined">
                    home
                </span>
            </a>
        </div>
        <div class="mini-breadcrumb-item">
            <a href="/account">
                <span class="material-symbols-outlined icon pe-3">
                    person
                </span>
                Manage Ladder Account
            </a>
        </div>
        <div class="mini-breadcrumb-item">
            <a href="#">
                <span class="material-symbols-outlined icon pe-3">
                    settings
                </span>
                Ladder Account Settings
            </a>
        </div>
    </div>
</x-hero-with-video>
@endsection

@section('breadcrumb')
<nav aria-label="breadcrumb" class="breadcrumb-nav">
    <div class="container">
        <ol class="breadcrumb">
            <li class="breadcrumb-item">
                <a href="/">
                    <span class="material-symbols-outlined">
                        home
                    </span>
                </a>
            </li>
            <li class="breadcrumb-item">
                <a href="/account">
                    <span class="material-symbols-outlined icon pe-3">
                        person
                    </span>
                    Manage Ladder Account
                </a>
            </li>
            <li class="breadcrumb-item">
                <a href="#">
                    <span class="material-symbols-outlined icon pe-3">
                        settings
                    </span>
                    Ladder Account Settings
                </a>
            </li>
        </ol>
    </div>
</nav>
@endsection

@section('content')
<section class="account-settings">
    <div class="container">

        <div class="row">
            <div class="col-md-12 mt-2">
                @include('components.form-messages')
            </div>
        </div>

        <div class="mb-4">
            @include('auth.account-settings-nav')
        </div>

        <ul class="nav nav-tabs account-settings-tabs flex-nowrap overflow-auto" id="accountSettingsTabs" role="tablist">
            @foreach ($tabs as $key => $label)
                <li class="nav-item" role="presentation">
                    <button class="nav-link text-nowrap {{ $activeTab === $key ? 'active' : '' }}"
                        id="tab-{{ $key }}-btn" data-bs-toggle="tab" data-bs-target="#tab-{{ $key }}"
                        data-tab-key="{{ $key }}" type="button" role="tab"
                        aria-controls="tab-{{ $key }}" aria-selected="{{ $activeTab === $key ? 'true' : 'false' }}">
                        {{ $label }}
                    </button>
                </li>
            @endforeach
        </ul>

        <div class="tab-content pt-4 pb-5">
            @foreach ($tabs as $key => $label)
                <div class="tab-pane fade {{ $activeTab === $key ? 'show active' : '' }}" id="tab-{{ $key }}"
                    role="tabpanel" aria-labelledby="tab-{{ $key }}-btn" tabindex="0">
                    @include('auth.account-settings._' . $key)
                </div>
            @endforeach
        </div>

        @if ($user->getIsAllowedToUploadAvatarOrEmoji())
            @include('auth.account-settings._emoji-modal')
        @endif
    </div>
</section>
@endsection

@section('js')
    @if ($user->getIsAllowedToUploadAvatarOrEmoji())
        <script type="module" src="https://cdn.jsdelivr.net/npm/emoji-picker-element@1.29.1/index.js"></script>
    @endif
    <script type="text/javascript">
        // Keep ?tab= in sync with the active tab so redirect()->back() (via Referer) returns here.
        (function() {
            document.querySelectorAll('#accountSettingsTabs [data-bs-toggle="tab"]').forEach(function(btn) {
                btn.addEventListener('shown.bs.tab', function() {
                    const url = new URL(window.location.href);
                    url.searchParams.set('tab', btn.dataset.tabKey);
                    history.replaceState(null, '', url);
                });
            });
        })();

        // Emoji picker: up to 3 emojis, written to the Profile form's hidden user_emoji input.
        (function() {
            const emojiPicker = document.getElementById('emojiPicker');
            if (!emojiPicker) return;

            const emojiInput = document.getElementById('emojiInput');
            const emojiPreview = document.getElementById('emojiPreview');
            let selectedEmojis = [];

            emojiPicker.addEventListener('emoji-click', function(event) {
                if (selectedEmojis.length < 3) {
                    selectedEmojis.push(event.detail.unicode);
                    updateEmojiPreview();
                } else {
                    alert('You can select up to 3 emojis. Click to remove one if you want to change any.');
                }
            });

            function updateEmojiPreview() {
                emojiPreview.innerHTML = '';
                selectedEmojis.forEach(function(emoji, index) {
                    const emojiSpan = document.createElement('span');
                    emojiSpan.classList.add('emoji-item');
                    emojiSpan.textContent = emoji;
                    emojiSpan.addEventListener('click', function() {
                        selectedEmojis.splice(index, 1);
                        updateEmojiPreview();
                    });
                    emojiPreview.appendChild(emojiSpan);
                });
                emojiInput.value = selectedEmojis.join('');
            }
        })();
    </script>
@endsection

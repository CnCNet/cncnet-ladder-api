@extends('layouts.app')
@section('title', 'Ladder Setup')

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
        <x-slot name="title">Edit - {{ $ladder->name }}</x-slot>
        <x-slot name="description">
            View and manage ladders
        </x-slot>

        <div class="mini-breadcrumb d-none d-lg-flex">
            <div class="mini-breadcrumb-item">
                <a href="/" class="">
                    <span class="material-symbols-outlined">
                        home
                    </span>
                </a>
            </div>
            <div class="mini-breadcrumb-item">
                <a href="/admin" class="">
                    <span class="material-symbols-outlined">
                        admin_panel_settings
                    </span>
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
                    <a href="/admin">
                        <span class="material-symbols-outlined pe-3">
                            admin_panel_settings
                        </span>
                        Admin
                    </a>
                </li>
            </ol>
        </div>
    </nav>
@endsection

@section('content')
    <div class="ladder-admin ladder-setup">
        <section class="mt-5 pt-5">
            <div class="container">
                <div class="feature">
                    <h2>Ladder Setup</h2>
                    <p class="lead">Manage the configurables for {{ $ladder->name }}</p>

                    @include('components.form-messages')

                    <ul class="nav nav-tabs ladder-setup-tabs flex-nowrap overflow-auto" id="ladderSetupTabs" role="tablist">
                        @foreach ($tabs as $key => $label)
                            <li class="nav-item" role="presentation">
                                <button class="nav-link text-nowrap {{ $activeTab === $key ? 'active' : '' }} {{ $key === 'danger' ? 'text-danger' : '' }}"
                                    id="tab-{{ $key }}-btn" data-bs-toggle="tab" data-bs-target="#tab-{{ $key }}"
                                    data-tab-key="{{ $key }}" type="button" role="tab"
                                    aria-controls="tab-{{ $key }}" aria-selected="{{ $activeTab === $key ? 'true' : 'false' }}">
                                    {{ $label }}
                                </button>
                            </li>
                        @endforeach
                    </ul>

                    <div class="tab-content pt-4">
                        @foreach ($tabs as $key => $label)
                            <div class="tab-pane fade {{ $activeTab === $key ? 'show active' : '' }}" id="tab-{{ $key }}"
                                role="tabpanel" aria-labelledby="tab-{{ $key }}-btn" tabindex="0">
                                @include('admin.ladder-setup._' . $key)
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        @include('admin._modal-new-map-pool')
        @include('admin._modal-clone-map-pool')
        @include('admin._modal-edit-alert')
    </div>
@endsection

@section('js')
    <script src="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-datepicker/1.9.0/js/bootstrap-datepicker.min.js"></script>
    <script type="text/javascript">
        // Keep ?tab= in sync with the active tab so redirect()->back() (via Referer) returns here.
        (function() {
            document.querySelectorAll('#ladderSetupTabs [data-bs-toggle="tab"]').forEach(function(btn) {
                btn.addEventListener('shown.bs.tab', function() {
                    const url = new URL(window.location.href);
                    url.searchParams.set('tab', btn.dataset.tabKey);
                    history.replaceState(null, '', url);
                });
            });
        })();

        (function() {
            const selector = document.getElementById("mapPoolSelector");
            if (!selector) return;

            selector.onchange = function() {
                document.getElementById("editMapPool").href = "mappool/" + this.value + "/edit";
            };

            document.getElementById("doClone").onclick = function() {
                document.getElementById("cloneMapPoolId").value = selector.value;
            };
        })();

        $(function() {
            $("#alertDate").datepicker({
                format: 'yyyy-mm-dd',
                startDate: "{{ \Carbon\Carbon::now()->addDay(1) }}"
            });
        });

        @if ($user->isGod() || $user->isLadderAdmin($ladder))
            (function() {
                const alertList = document.getElementById("alertList");
                if (!alertList) return;

                const ladderAlerts = {
                    @foreach ($alerts as $alert)
                        "{{ $alert->id }}": {
                            "id": "{{ $alert->id }}",
                            "message": {!! json_encode($alert->message) !!},
                            "expires_at": "{{ $alert->expires_at }}"
                        },
                    @endforeach
                    "new": {
                        "id": "new",
                        "message": "",
                        "expires_at": "{{ \Carbon\Carbon::now()->addMonth(1)->startOfMonth() }}"
                    }
                };

                alertList.onchange = function() {
                    const alert = ladderAlerts[this.value];
                    if (!alert) return;
                    document.getElementById("alertId").value = alert["id"];
                    document.getElementById("alertText").innerHTML = alert["message"];
                    document.getElementById("alertText").value = alert["message"];
                    document.getElementById("alertDate").value = alert["expires_at"];
                };

                if (alertList.value === '')
                    alertList.selectedIndex = 0;

                window.addEventListener('load', function() {
                    alertList.onchange();
                });
            })();
        @endif

        (function() {
            var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
            tooltipTriggerList.map(function(el) {
                return new bootstrap.Tooltip(el);
            });
        })();
    </script>
@endsection

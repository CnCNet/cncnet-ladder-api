@extends('layouts.app')
@section('title', 'Ladder')

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
        <x-slot name="title">CnCNet Admin</x-slot>
        <x-slot name="description">
            Top Secret Clearance Required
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
    <section class="pt-4 mt-5 mb-5">
        <div class="container">
            <div>
                <div class="row mb-5">
                    <div class="col-md-4">
                        <div class="player-box player-card">
                            <h3>News</h3>
                            <p>Post news to the ladder </p>
                            <ul class="list-unstyled">
                                <li><a href="/admin/news" class="btn btn-md btn-secondary">News</a></li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="player-box player-card">
                            <h3>Chat</h3>
                            <p>Games whose replay chat has a listed word or spam</p>
                            <ul class="list-unstyled">
                                <li><a href="{{ route('admin.chat-flags') }}" class="btn btn-md btn-secondary">Flagged chat</a></li>
                                @if ($user->isAdmin())
                                    <li><a href="{{ route('admin.chat-filter') }}" class="btn btn-md btn-secondary mt-2">Word list and spam limits</a></li>
                                @endif
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="player-box player-card">
                            <h3>Queue waits</h3>
                            <p>How long players wait for a match, and who gives up</p>
                            <ul class="list-unstyled">
                                <li><a href="{{ route('admin.queue-wait') }}" class="btn btn-md btn-secondary">Queue waits</a></li>
                            </ul>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="player-box player-card">
                            <h3>Map polls</h3>
                            <p>Ask players which maps they like and dislike</p>
                            <ul class="list-unstyled">
                                <li><a href="{{ route('admin.map-polls') }}" class="btn btn-md btn-secondary">Map polls</a></li>
                            </ul>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="player-box player-card">
                            <h3>Users &amp; Clans</h3>
                            <p>Manage everything to do with Users</p>
                            <ul class="list-unstyled">
                                <li><a href="/admin/users" class="btn btn-md btn-secondary">User List</a></li>
                                <li><a href="/admin/users/observers" class="btn btn-md btn-secondary mt-2">Observer List</a></li>
                                <li><a href="/admin/users/chatbans" class="btn btn-md btn-secondary mt-2">Chat Ban User List</a></li>
                                <li><a href="/admin/players/ratings" class="btn btn-md btn-secondary mt-2">User Ratings</a></li>
                                <li><a href="/admin/clans" class="btn btn-md btn-secondary mt-2">Clan List</a></li>
                                <li><a href="/admin/duplicates" class="btn btn-md btn-secondary mt-2">Active Duplicates</a></li>
                                <li><a href="/admin/pointsystemsimulation" class="btn btn-md btn-secondary mt-2">Point System Simulator</a></li>
                                <li><a href="/admin/audit-log" class="btn btn-md btn-secondary mt-2">Audit Log</a></li>
                            </ul>
                        </div>
                        <div class="player-box player-card">
                            <h3>Data</h3>
                            <p>Get some data</p>
                            <ul class="list-unstyled">
                                <li><a href="/admin/podium" class="btn btn-md btn-secondary mt-2">Most-win Podium</a></li>
                            </ul>
                        </div>
                        <div class="player-box player-card">
                            <h3>Events</h3>
                            <p>Event dashboards: named groups, manual winners, finalise</p>
                            <ul class="list-unstyled">
                                @foreach (config('ladder_events', []) as $eventSlug => $eventConfig)
                                    <li><a href="/admin/events/{{ $eventSlug }}" class="btn btn-md btn-secondary mt-2">{{ $eventConfig['name'] ?? $eventSlug }}</a></li>
                                @endforeach
                            </ul>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="profile-link">
                            <div class="player-box player-card">
                                <h3>Games</h3>
                                <p>Manage maps, rules, and all things related to the ladder</p>

                                <ul class="list-styled">
                                    @foreach ($all_ladders as $ladder)
                                        <li>
                                            <a href="/admin/setup/{{ $ladder->id }}/edit">{{ $ladder->name }}</a>
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($user->isGod())
                                    <button type="button" class="btn btn-primary btn-md" data-bs-toggle="modal" data-bs-target="#newLadder">New
                                        Ladder</button>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="col-md-4">
                        <div class="profile-link">
                            <div class="player-box player-card">
                                <h3>Game Schemas</h3>
                                <p>Manage Object Lists And Sides for games</p>

                                <ul class="list-styled">
                                    @foreach ($schemas as $schema)
                                        <li><a href="/admin/schema/{{ $schema->id }}">{{ $schema->name }}</a></li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-4 mt-4">
                        <div class="profile-link">
                            <div class="player-box player-card">
                                <h3>Canceled Matches</h3>

                                <label for="ladders_label">Ladder</label>

                                <select name="ladder_dropdown" id="ladder_dropdown" class="form-control border">
                                    @foreach ($ladders as $ladder)
                                        <option value="{{ $ladder->abbreviation }}"> {{ $ladder->abbreviation }} </option>
                                    @endforeach
                                </select>

                                <a id="canceledMatchesLink" href="/canceledMatches/{{ $ladders[0]->abbreviation }}"
                                    class="btn btn-md btn-secondary mt-2">View</a>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-4 mt-4">
                        <div class="profile-link">
                            <div class="player-box player-card">
                                <h3>Washed Games</h3>

                                <label for="ladders_label">Ladder</label>

                                <select name="ladder_dropdown2" id="ladder_dropdown2" class="form-control border">
                                    @foreach ($ladders as $ladder)
                                        <option value="{{ $ladder->abbreviation }}"> {{ $ladder->abbreviation }} </option>
                                    @endforeach
                                </select>

                                <a id="washedGamesLink" href="/admin/washedGames/{{ $ladders[0]->abbreviation }}"
                                    class="btn btn-md btn-secondary mt-2">View</a>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-4 mt-4">
                        <div class="profile-link">
                            <div class="player-box player-card">
                                <h3>Observed Games</h3>

                                <label for="ladders_label">Ladder</label>

                                <select name="ladder_dropdown3" id="ladder_dropdown3" class="form-control border">
                                    @foreach ($ladders as $ladder)
                                        <option value="{{ $ladder->abbreviation }}"> {{ $ladder->abbreviation }} </option>
                                    @endforeach
                                </select>

                                <a id="observedGamesLink" href="/admin/observedGames/{{ $ladders[0]->abbreviation }}"
                                    class="btn btn-md btn-secondary mt-2">View</a>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </section>

@section('js')
    <script type="text/javascript">
        (function() {
            let ladderDropdown = document.getElementById("ladder_dropdown")
            let cancelLink = document.getElementById("canceledMatchesLink")

            ladderDropdown.onchange = function() {
                let value = ladderDropdown.value
                cancelLink.setAttribute("href", "canceledMatches/" + value);
            }
        })();

        (function() {
            let ladderDropdown2 = document.getElementById("ladder_dropdown2")
            let washLink = document.getElementById("washedGamesLink")

            ladderDropdown2.onchange = function() {
                let value = ladderDropdown2.value
                washLink.setAttribute("href", "washedGames/" + value);
            }
        })();

        (function() {
            let ladderDropdown3 = document.getElementById("ladder_dropdown3")
            let washLink = document.getElementById("observedGamesLink")

            ladderDropdown3.onchange = function() {
                let value = ladderDropdown3.value
                washLink.setAttribute("href", "observedGames/" + value);
            }
        })();
    </script>
@endsection

<div class="modal fadae" tabindex="-1" id="newLadder">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">New Ladder</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="POST" action="ladder/new">
                    <input type="hidden" name="_token" value="{{ csrf_token() }}">
                    <input type="hidden" name="id" value="new">

                    <div class="form-group mb-2">
                        <label for="ladder_name">Ladder Name</label>
                        <input id="ladder_name" name="name" type="text" class="form-control border" value="" />
                    </div>

                    <div class="form-group col-md-6 mb-2" style="padding-left: 0;">
                        <label for="abbreviation">Abbreviation</label>
                        <input id="ladder_abbreviation" name="abbreviation" type="text" class="form-control border" value="" />
                    </div>

                    <div class="form-group col-md-6 mb-2" style="padding-right: 0;">
                        <label for="ladder_game">Game</label>
                        <input id="ladder_game" name="game" type="text" class="form-control border" value="" />
                    </div>

                    <div class="form-group mb-2">
                        <label for="gameObjectSchema">Game Object Schema</label>
                        <select name="game_object_schema_id" id="gameObjectSchema" class="form-control border">
                            @foreach ($schemas as $gos)
                                <option value="{{ $gos->id }}">{{ $gos->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="form-group mb-2">
                        <label for="clansAllowed">Clans Allowed</label>
                        <select name="clans_allowed" id="clansAllowed" class="form-control border">
                            <option value="0">No</option>
                            <option value="1">Yes</option>
                        </select>
                    </div>

                    <div class="form-group mb-2">
                        <label for="privateLadder">Visibility</label>
                        <select name="private" id="privateLadder" class="form-control">
                            <option value="0">Public</option>
                            <option value="1">Private</option>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary">Create</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@extends('layouts.app')

@php
$pageTitle = 'Viewing Game - ';
$reports = $playerGameReports;

if ($history->ladder->ladder_type === \App\Models\Ladder::TWO_VS_TWO) {
    $teams = [];
    foreach ($groupedByTeamPlayerGameReports as $team => $teamPlayerGameReportArr) {
        $playersName = [];
        foreach ($teamPlayerGameReportArr as $k => $pgr) {
            $playersName[] = $pgr->player->username;
        }
        $teams[] = join(' & ', $playersName);
    }
    $pageTitle .= join(' vs ', $teams);
}
else {
    foreach ($reports as $k => $pgr) {
        if ($k == 1) {
            $pageTitle .= ' vs ';
        }
        $pageTitle .= $pgr->player->username;
    }
}
@endphp

@section('title', $pageTitle)
@section('feature-video', \App\Models\URLHelper::getVideoUrlbyAbbrev($history->ladder->abbreviation))
@section('feature-video-poster', \App\Models\URLHelper::getVideoPosterUrlByAbbrev($history->ladder->abbreviation))
@section('page-body-class', $history->ladder->abbreviation)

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
                    <a href="{{ \App\Models\URLHelper::getLadderUrl($history) }}">
                        <span class="material-symbols-outlined icon pe-3">
                            military_tech
                        </span>
                        {{ $history->ladder->name }}
                    </a>
                </li>
                <li class="breadcrumb-item active">
                    <a href="">
                        <span class="material-symbols-outlined pe-3">
                            swords
                        </span>
                        {{ $pageTitle }}
                    </a>
                </li>
            </ol>
        </div>
    </nav>
@endsection

@section('feature')
    <x-hero-split>
        <x-slot name="subpage">true</x-slot>
        <x-slot name="video">{{ \App\Models\URLHelper::getVideoUrlbyAbbrev($history->ladder->abbreviation) }}</x-slot>
        <x-slot name="title">
            <strong class="fw-bold">{{ $history->ladder->name }}</strong> <br />
            <span>Ladder Rankings</span>
        </x-slot>

        <x-slot name="description">

            @if ($history->ladder->clans_allowed)
                {{ $history->starts->format('F Y') }} - <strong>Clan Ranked Match</strong>
            @else
                {{ $history->starts->format('F Y') }} - <strong>Ranked Match</strong>
            @endif

            <br />

            <div class="mini-breadcrumb d-none d-lg-flex">
                <div class="mini-breadcrumb-item">
                    <a href="/" class="">
                        <span class="material-symbols-outlined">
                            home
                        </span>
                    </a>
                </div>
                <div class="mini-breadcrumb-item">
                    <a href="{{ \App\Models\URLHelper::getLadderUrl($history) }}">
                        <span class="material-symbols-outlined icon">
                            military_tech
                        </span>
                        {{ $history->ladder->name }}
                    </a>
                </div>
            </div>
        </x-slot>

        <x-slot name="logo">
            <img src="{{ \App\Models\URLHelper::getLadderLogoByAbbrev($history->ladder->abbreviation) }}" alt="{{ $history->ladder->name }}" />
        </x-slot>
    </x-hero-split>
@endsection

@section('content')
    @if (\Auth::user() && \Auth::user()->isLadderMod($history->ladder))
        <div class="container mt-5 mb-5">
            <a class="btn btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#adminTools" aria-expanded="false" aria-controls="adminTools">
                Show admin tools
            </a>
            <div class="collapse " id="adminTools">
                @include('ladders.game._admin-game-tools')
            </div>
        </div>
    @endif

    @include('ladders.game._game-replays')

    <section class="game-detail">
        <div class="game-players-container">
            <div class="{{ $history->ladder->qmLadderRules->player_count > 2 ? 'container-xl' : 'container' }}">
                <section class="game-players">

                    @if ($history->ladder->ladder_type === \App\Models\Ladder::TWO_VS_TWO)

                        @php $i = 0; @endphp
                        @foreach ($groupedByTeamPlayerGameReports as $team => $teamPlayerGameReportArr)
                            @foreach ($teamPlayerGameReportArr as $k => $pgr)
                                @php $gameStats = $pgr->stats; @endphp
                                @php $player = $pgr->player; @endphp
                                @php $playerRank = $pgr->playerRank; @endphp
                                @php $points = $pgr->playerPoints; @endphp
                                @php
                                    if (\Auth::user() && \Auth::user()->isLadderMod($history->ladder)) {
                                        $disablePointFilter = $player->user?->userSettings?->disabledPointFilter == 1 ? 'yes' : 'no';
                                    }
                                @endphp

                                @if ($i == 2)
                                    <div class="text-center mt-5 mb-5 mt-lg-0 mb-lg-0">
                                        <div class="player-vs d-flex align-items-center">
                                            <em class="h1 font-impact">Vs</em>
                                        </div>
                                    </div>
                                @endif

                                @if (request()->debug)
                                    <h6 style="color:red;">Debug Team: {{ $team }}</h6>
                                @endif

                                @include('ladders.game._player-card')

                                @php $i++; @endphp
                            @endforeach
                        @endforeach
                    @else
                        {{-- 1vs1 --}}
                        @foreach ($playerGameReports as $k => $pgr)
                            @php $gameStats = $pgr->stats; @endphp
                            @php $player = $pgr->player; @endphp
                            @php $playerRank = $pgr->playerRank; @endphp
                            @php $points = $pgr->playerPoints; @endphp

                            @if ($k == floor($history->ladder->qmLadderRules->player_count) / 2)
                                <div class="text-center mt-5 mb-5 mt-lg-0 mb-lg-0">
                                    <div class="player-vs d-flex align-items-center">
                                        <em class="h1 font-impact">Vs</em>
                                    </div>
                                </div>
                            @endif
                            @include('ladders.game._player-card')
                        @endforeach
                    @endif

                </section>
            </div>
        </div>

        <div class="mt-2">
            <div class="match-details text-center mt-2">
                <h4>{{ $game->qmMap?->description ?? $game->map?->name }}</h4>
                <p>
                    {{ $gameReport->created_at->diffForHumans() }} -
                    <em>{{ $gameReport->created_at->format('Y-m-d') }}</em>
                    <br />
                    <strong>Duration:</strong> {{ gmdate('H:i:s', $gameReport->duration) }}
                    <br />
                    <strong>FPS:</strong> {{ $gameReport->fps }}

                    @if ($gameReport !== null)
                        @if ($gameReport->oos)
                            <br />
                            <strong>Game ended in reconnection error (OOS)</strong>
                        @endif
                        @if ($gameReport->disconnected())
                            <strong>Game disconnected</strong>
                        @endif
                    @endif
                </p>

                @if ($history->ladder->acceptsMatchReports())
                    @include('ladders.game._match-report')
                @endif
            </div>

            @include('ladders.game._map-preview-with-players', [
                'map' => $map,
                'playerGameReports' => $playerGameReports,
            ])
        </div>

        <section class="game {{ $gameAbbreviation }} mt-2 mb-2">
            <div class="{{ $history->ladder->qmLadderRules->player_count > 2 ? 'container-xl' : 'container' }}">
                @include('ladders.game._game-cameo-stats', [
                    'playerGameReports' => $playerGameReports,
                    'abbreviation' => $gameAbbreviation,
                ])
            </div>
        </section>
    </section>

    @include('ladders.game._game-replay-stats')
@endsection

@extends('layouts.app')
@section('title', 'Canceled Matches')

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
        <x-slot name="title">CnCNet Canceled Matches</x-slot>
        <x-slot name="description">
            View canceled games, connection failures, games that aborted while loading, and other failed launches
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
    <section class="mt-4">
        <div class="container">
            @include('components.pagination.paginate', ['paginator' => $canceled_matches->appends(request()->query())])
            
            <table class="table col-md-12">
                <thead>
                    <tr>
                        <th>Created At</th>
                        <th>Reason</th>
                        <th>Players</th>
                        <th>Map</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($canceled_matches as $canceled_match)
                        @php
                            $playerData = $canceled_match->player_data ?? [];
                            $canceledByList = $canceled_match->canceled_by ? explode(',', $canceled_match->canceled_by) : [];
                        @endphp
                        <tr title="QM Match ID: {{ $canceled_match->qm_match_id }}">
                            <td>{{ $canceled_match->created_at->format('F j, Y, g:i a T') }}</td>
                            <td>
                                @php $badge = \App\Models\QmCanceledMatch::reasonBadge($canceled_match->reason); @endphp
                                <span style="background-color: {{ $badge['bg'] }}; color: {{ $badge['fg'] }}; padding: 0.25rem 0.5rem; border-radius: 0.25rem; font-size: 0.875rem; font-weight: 500; display: inline-block;">{{ $badge['label'] }}</span>
                            </td>
                            <td>
                                @if(is_array($playerData) && count($playerData) > 0)
                                    @foreach($playerData as $player)
                                        @php
                                            $color = \App\Models\QmCanceledMatch::getColorForId($player['color'] ?? null);
                                            $stateLabel = \App\Models\QmCanceledMatch::stateLabel($player);
                                            $username = $player['username'] ?? 'Unknown';
                                            $isCanceler = in_array($username, $canceledByList);
                                        @endphp
                                        @if($stateLabel !== null)
                                            <span style="color: {{ $color }}; font-weight: bold;">{{ $username }}</span> <small style="color: #999;">({{ $stateLabel }})</small>@if(!$loop->last), @endif
                                        @else
                                        <span style="color: {{ $color }}; font-weight: bold;">{{ $username }}@if($isCanceler && $canceled_match->reason === 'player_canceled')<small style="color: #999;"> (canceled)</small>@endif</span>@if(!$loop->last), @endif
                                        @endif
                                    @endforeach
                                @else
                                    {{-- Fallback to legacy comma-separated format --}}
                                    @if($canceled_match->canceled_by)
                                        <strong>{{ $canceled_match->canceled_by }}</strong>
                                        @if($canceled_match->affected_players), @endif
                                    @endif
                                    {{ $canceled_match->affected_players ?? '-' }}
                                @endif
                            </td>
                            <td>{{ $canceled_match->map ?? 'Unknown' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @include('components.pagination.paginate', ['paginator' => $canceled_matches->appends(request()->query())])
        </div>
    </section>
@endsection

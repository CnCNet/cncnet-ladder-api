@extends('layouts.app')
@section('title', $poll->title)

@include('admin.map-polls._header')

@php
    $columns = ['likes' => 'Likes', 'dislikes' => 'Dislikes', 'net' => 'Net score', 'games' => 'Games', 'veto' => 'Veto rate'];
    $sortUrl = fn (string $column) => route('admin.map-polls.results', [
        'ladderId' => $ladder->id,
        'pollId' => $poll->id,
        'sort' => $column,
        'dir' => $column === $sort && $direction === 'desc' ? 'asc' : 'desc',
    ]);
@endphp

@section('content')
    <section class="pt-4 mb-5">
        <div class="container">
            <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
                <h2 class="mb-0">{{ $poll->title }}</h2>
                <span class="text-muted small">
                    {{ $poll->isOpen() ? 'Open until' : 'Closed' }}
                    {{ ($poll->endedAt() ?? $poll->closes_at)->format('j M Y, H:i') }} UTC
                </span>
            </div>

            <p>
                <strong>Ballots cast: {{ $turnout }}</strong><br>
                @if ($stats['from'] !== null)
                    Games and veto rate cover {{ $stats['from']->format('j M Y, H:i') }} to {{ $stats['until']->format('j M Y, H:i') }} UTC.
                @else
                    No Quick Matches are available for this pool, so there are no games or veto rates to show.
                @endif
            </p>

            <div class="table-responsive mb-3">
                <table class="table table-dark table-striped align-middle">
                    <thead>
                        <tr>
                            <th scope="col">Map</th>
                            @foreach ($columns as $column => $label)
                                <th scope="col" class="text-end" @if ($column === $sort) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                                    <a href="{{ $sortUrl($column) }}" class="text-nowrap">{{ $label }}{{ $column === $sort ? ($direction === 'asc' ? ' ▲' : ' ▼') : '' }}</a>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <th scope="row" class="fw-normal">
                                    @if ($row['image_url'])
                                        <img src="{{ $row['image_url'] }}" alt="" width="48" height="36" class="me-2 object-fit-contain" loading="lazy">
                                    @endif
                                    {{ $row['name'] }}
                                </th>
                                <td class="text-end">{{ $row['likes'] }}</td>
                                <td class="text-end">{{ $row['dislikes'] }}</td>
                                <td class="text-end">{{ $row['net'] }}</td>
                                <td class="text-end">{{ $row['games'] }}</td>
                                <td class="text-end">{{ $row['veto'] === null ? '—' : round($row['veto']) . '%' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <ul class="text-muted small">
                <li>Net score is likes minus dislikes.</li>
                <li>Veto rate is the share of match entries that vetoed the map, so players who play more count for more.</li>
                <li>Quick Match data is pruned monthly, so the period only goes back as far as the data that was kept.</li>
                <li>Vetoes are read by the map's position in the pool when the poll opened. Reordering the pool or removing a map can attribute older vetoes to the wrong map.</li>
            </ul>

            <div class="player-box player-card">
                <h3>Comments</h3>
                @forelse ($comments as $comment)
                    <div class="border-top py-2" style="white-space: pre-line; overflow-wrap: anywhere;">{{ $comment }}</div>
                @empty
                    <p class="mb-0">No comments.</p>
                @endforelse
            </div>
        </div>
    </section>
@endsection

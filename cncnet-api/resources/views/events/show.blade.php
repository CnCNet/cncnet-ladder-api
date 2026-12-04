@extends('layouts.app')
@section('title', $payload['event']['name'])

@php
    $ordinal = function (int $n) {
        $m = $n % 100;
        if ($m >= 11 && $m <= 13) { return $n . 'th'; }
        return $n . (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    };
    $placeLabel = fn (array $e) => ($e['tied'] ? 'T-' : '') . $ordinal($e['place']);
    $money = fn ($v) => $v === null ? '' : '$' . number_format($v, floor($v) == $v ? 0 : 2);   // tied shares can have cents
    $fmt = function ($v, $unit) {
        if ($unit === 'hours') { return number_format((float) $v, 2) . ' h'; }
        return $v . ($unit ? ' ' . $unit : '');
    };
    $statusLabels = [
        'upcoming' => 'Starts ' . $starts->format('j M Y'),
        'live' => 'Live',
        'pending_final' => 'Awaiting final results',
        'final' => 'Final',
    ];
    $statusClass = ['upcoming' => 'is-upcoming', 'live' => '', 'pending_final' => 'is-pending', 'final' => 'is-final'];
    $medals = [1 => '🥇', 2 => '🥈', 3 => '🥉'];
    $months = $payload['months'] ?? [];
@endphp

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
        <x-slot name="title">{{ $payload['event']['name'] }}</x-slot>
        <x-slot name="description">
            {{ $starts->format('j M Y') }} – {{ $ends->format('j M Y') }} · {{ strtoupper($payload['event']['ladder']) }}
        </x-slot>
    </x-hero-with-video>
@endsection

@section('content')
    <section class="pt-4 mt-4 mb-5 ladder-event">
        <div class="container">

            {{-- Header --}}
            <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
                <span class="event-status-badge {{ $statusClass[$payload['status']] ?? 'is-upcoming' }}" data-event-status="{{ $payload['status'] }}">
                    {{ $statusLabels[$payload['status']] ?? $payload['status'] }}
                </span>
                @if ($previewAt ?? null)
                    <span class="badge bg-danger">Local preview as of {{ $previewAt->format('j M Y H:i') }} UTC</span>
                @elseif ($computedAt)
                    <span class="text-muted small">Updated {{ $computedAt->diffForHumans() }}</span>
                @endif
            </div>

            <p class="small text-muted mb-4" id="event-disclaimer">
                Standings and leaders update automatically and are provisional. Sponsors and admins have the final say on all prize outcomes.
            </p>

            {{-- Tabs use Bootstrap's tab data API; the script at the bottom keeps the open tab in the URL hash --}}
            <ul class="nav event-tabs mb-4" role="tablist" id="event-tabs">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="tab-awards" data-bs-toggle="tab" data-bs-target="#awards" data-hash="awards"
                            type="button" role="tab" aria-controls="awards" aria-selected="true">Standings &amp; awards</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="tab-prize-money" data-bs-toggle="tab" data-bs-target="#prize-money" data-hash="prize-money"
                            type="button" role="tab" aria-controls="prize-money" aria-selected="false">Projected winnings</button>
                </li>
                @if ($prizeImage ?? null)
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="tab-prize-list" data-bs-toggle="tab" data-bs-target="#prize-list" data-hash="prize-list"
                                type="button" role="tab" aria-controls="prize-list" aria-selected="false">Full prize list</button>
                    </li>
                @endif
            </ul>

            <div class="tab-content">
            <div class="tab-pane show active" id="awards" role="tabpanel" aria-labelledby="tab-awards" tabindex="0">

            @if ($payload['status'] !== 'upcoming' && $computedAt === null)
                <div class="alert alert-info">Results will appear shortly.</div>
            @endif

            {{-- Overall standings --}}
            @if ($payload['status'] !== 'upcoming')
                <h2 class="mt-4 mb-3">🏆 Overall Ladder Standings</h2>
                <div class="table-responsive mb-5">
                    <table class="table table-dark table-striped align-middle">
                        <thead>
                            <tr>
                                <th>Place</th>
                                <th>Player</th>
                                @foreach ($months as $m)
                                    <th class="text-end">{{ $m['label'] }}</th>
                                @endforeach
                                <th class="text-end">Total</th>
                                <th class="text-end">Prize</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($payload['standings'] as $row)
                                <tr class="{{ $row['place'] <= 3 ? 'fw-bold' : '' }}">
                                    <td>{{ $medals[$row['place']] ?? '' }} {{ $placeLabel($row) }}</td>
                                    <td>
                                        @if ($row['url'])
                                            <a href="{{ $row['url'] }}">{{ $row['name'] }}</a>
                                        @else
                                            {{ $row['name'] }}
                                        @endif
                                    </td>
                                    @foreach ($months as $m)
                                        <td class="text-end">{{ number_format($row[$m['key']] ?? 0) }}</td>
                                    @endforeach
                                    <td class="text-end">{{ number_format($row['points']) }}</td>
                                    <td class="text-end">{{ $money($row['prize']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ 4 + count($months) }}" class="text-muted">No standings yet</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif

            {{-- Award sections --}}
            @foreach ($sections as $section)
                <h2 class="mt-5 mb-3" id="section-{{ $section['key'] }}">{{ $section['emoji'] }} {{ $section['title'] }}</h2>
                <div class="row g-3 event-award-grid">
                    @foreach ($section['cards'] as $card)
                        @php
                            $result = $card['result'];
                            $leaders = $card['leaders'];
                            $runnersUp = array_slice(array_values(array_filter($card['entries'], fn ($e) => $e['place'] !== 1)), 0, 4);
                        @endphp
                        <div class="col-12 col-md-6 col-xl-4">
                            <div class="card h-100 event-award-card text-light border-secondary" data-award="{{ $card['key'] }}">
                                <div class="card-body d-flex flex-column">
                                    <div class="d-flex justify-content-between align-items-start mb-1">
                                        <h5 class="card-title mb-0 d-flex align-items-center gap-2">
                                            @if (!empty($card['faction']))
                                                <span class="player-faction player-faction-{{ $card['faction'] }} flex-shrink-0"
                                                      style="width: 44px; height: 28px;" title="{{ ucwords(str_replace('-', ' ', $card['faction'])) }}" data-faction="{{ $card['faction'] }}"></span>
                                            @endif
                                            {{ $card['title'] }}
                                        </h5>
                                        <span class="prize-badge ms-2">
                                            <span class="material-symbols-outlined" aria-hidden="true">payments</span>
                                            {{ implode(' / ', array_map($money, $card['prizes'])) }}
                                        </span>
                                    </div>
                                    <p class="card-text small text-muted mb-2">{{ $card['description'] }}</p>

                                    <div class="mb-2">
                                        @if ($card['estimated'])
                                            <span class="event-tag" data-bs-toggle="tooltip"
                                                  title="Estimated: only QM games are counted, live status is checked at match start, and a Twitch profile must be set on your ladder account.">estimated*</span>
                                        @endif
                                        @if ($card['type'] === 'manual' && !empty($card['selector']))
                                            <span class="event-tag">selected by {{ $card['selector'] }}</span>
                                        @elseif ($card['type'] === 'manual' && !empty($card['decided_by']))
                                            <span class="event-tag">{{ $card['decided_by'] }}</span>
                                        @endif
                                        @if ($result && $result['kind'] === 'override')
                                            <span class="event-status-badge is-pending">set by organisers</span>
                                        @endif
                                        @if ($card['status'] === 'final')
                                            <span class="event-status-badge is-final">Final</span>
                                        @endif
                                    </div>

                                    <div class="mt-auto">
                                        @if ($card['status'] === 'upcoming')
                                            <p class="fs-5 text-muted mb-0">Starts {{ \Carbon\Carbon::parse($card['starts'])->format('j M') }}</p>
                                        @elseif ($card['type'] === 'manual')
                                            @if ($result)
                                                @include('events._result', ['result' => $result])
                                            @elseif (!empty($card['selector']))
                                                <p class="fs-5 mb-0">To be decided</p>
                                                <p class="small text-muted mb-0">{{ $card['candidate_count'] ?? 0 }} candidate wins — selected by {{ $card['selector'] }}</p>
                                            @else
                                                <p class="fs-5 mb-0">To be decided ({{ $card['decided_by'] ?? 'organisers' }})</p>
                                            @endif
                                        @else
                                            @if ($result)
                                                @include('events._result', ['result' => $result])
                                                <p class="small text-muted mt-2 mb-1">Computed ranking</p>
                                            @endif

                                            @if (count($leaders) === 0)
                                                <p class="fs-5 text-muted mb-0">No leader yet</p>
                                            @else
                                                @foreach ($leaders as $e)
                                                    <p class="{{ $result ? 'mb-0' : 'fs-4 fw-bold mb-0' }}">
                                                        {{ $placeLabel($e) }}
                                                        @if ($e['url'])<a href="{{ $e['url'] }}">{{ $e['name'] }}</a>@else{{ $e['name'] }}@endif
                                                        <span class="{{ $result ? '' : 'fs-6 fw-normal' }} text-muted">· {{ $fmt($e['value'], $card['unit']) }}</span>
                                                    </p>
                                                @endforeach
                                            @endif

                                            @if (count($runnersUp))
                                                <ul class="list-unstyled small text-muted mt-2 mb-0">
                                                    @foreach ($runnersUp as $e)
                                                        <li>
                                                            {{ $placeLabel($e) }}
                                                            @if ($e['url'])<a href="{{ $e['url'] }}">{{ $e['name'] }}</a>@else{{ $e['name'] }}@endif
                                                            · {{ $fmt($e['value'], $card['unit']) }}
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        @endif

                                        @foreach ($card['notes'] as $note)
                                            <p class="small fst-italic text-warning mt-2 mb-0">{{ $note }}</p>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endforeach

            <p class="small text-muted mt-5" id="streaming-footnote">
                * Streaming hours are estimated: only QM games are counted, a player's live status is checked when the match starts,
                and it requires a Twitch profile set on the ladder account before queueing.
                Holiday days run 00:00–23:59 UTC. Players are shown by account, so alts and renamed players are combined.
            </p>
            </div>

            {{-- Projected winnings: what each player would win if the event ended now --}}
            <div class="tab-pane" id="prize-money" role="tabpanel" aria-labelledby="tab-prize-money" tabindex="0">
                <h2 class="mb-3">💰 Projected winnings</h2>
                <div class="row g-3 mb-4">
                    <div class="col-12 col-md-4">
                        <div class="event-total">
                            <b class="text-secondary">{{ $money($projected['projected']) }}</b>
                            <span>projected to {{ $projected['players'] }} {{ $projected['players'] === 1 ? 'player' : 'players' }}</span>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="event-total">
                            <b>{{ $money($projected['open']) }}</b>
                            <span>with no leader yet ({{ $projected['open_prizes'] }} {{ $projected['open_prizes'] === 1 ? 'prize' : 'prizes' }})</span>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="event-total">
                            <b>{{ $money($projected['pool']) }}</b>
                            <span>total prize pool</span>
                        </div>
                    </div>
                </div>

                @if (count($projected['rows']))
                    <div class="table-responsive mb-5">
                        <table class="table table-dark table-striped align-middle event-projected">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Player</th>
                                    <th class="text-end">Standings</th>
                                    <th>Awards</th>
                                    <th class="text-end">Projected total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($projected['rows'] as $i => $row)
                                    <tr class="{{ $i < 3 ? 'fw-bold' : '' }}">
                                        <td>{{ $i + 1 }}</td>
                                        <td>
                                            @if ($row['url'])
                                                <a href="{{ $row['url'] }}">{{ $row['name'] }}</a>
                                            @else
                                                {{ $row['name'] }}
                                            @endif
                                        </td>
                                        <td class="text-end text-nowrap">{{ $row['standings'] ? $money($row['standings']) : '—' }}</td>
                                        <td>
                                            <div class="d-flex flex-wrap gap-1">
                                                @forelse ($row['awards'] as $award)
                                                    @php
                                                        $chipPlace = $award['place'] ? ($award['tied'] ? 'T-' : '') . $ordinal($award['place']) : ($award['tied'] ? 'tied' : null);
                                                    @endphp
                                                    <span class="event-award-chip {{ $award['tied'] ? 'is-tied' : '' }}"
                                                          @if ($award['tied']) title="Tied: the prizes for the tied places are shared" @endif>
                                                        {{ $award['title'] }}{{ $chipPlace ? ' · ' . $chipPlace : '' }}
                                                        <em>{{ $money($award['amount']) }}</em>
                                                    </span>
                                                @empty
                                                    <span class="text-muted">—</span>
                                                @endforelse
                                            </div>
                                        </td>
                                        <td class="text-end text-nowrap">{{ $money($row['total']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="fs-5 text-muted">No one is in line for a prize yet.</p>
                @endif
            </div>

            @if ($prizeImage ?? null)
                <div class="tab-pane" id="prize-list" role="tabpanel" aria-labelledby="tab-prize-list" tabindex="0">
                    <h2 class="mb-3">🎁 Full prize list</h2>
                    <div class="text-center">
                        <a href="{{ $prizeImage }}" target="_blank" rel="noopener">
                            <img src="{{ $prizeImage }}" loading="lazy" width="1024" height="1024"
                                 class="img-fluid rounded" style="max-width: 720px; width: 100%; height: auto;"
                                 alt="{{ $payload['event']['name'] }}: full prize list, {{ $money($projected['pool']) }} USD total">
                        </a>
                        <p class="small text-muted mt-1 mb-0">Click to open full size</p>
                    </div>
                </div>
            @endif
            </div>
        </div>
    </section>
@endsection

@section('scripts')
    <script>
        // Keep the open tab in the URL hash (#prize-money, #prize-list) so a tab can be linked to.
        // Runs on DOMContentLoaded: Bootstrap is a module script, so its tab handler isn't ready before then.
        document.addEventListener('DOMContentLoaded', function () {
            var tabs = document.querySelectorAll('#event-tabs [data-hash]');
            function showFromHash() {
                var hash = location.hash.slice(1);
                tabs.forEach(function (t) { if (t.dataset.hash === hash && !t.classList.contains('active')) { t.click(); } });
            }
            tabs.forEach(function (t) {
                t.addEventListener('shown.bs.tab', function () {
                    history.replaceState(null, '', t.dataset.hash === 'awards' ? location.pathname + location.search : '#' + t.dataset.hash);
                });
            });
            window.addEventListener('hashchange', showFromHash);
            showFromHash();
        });
    </script>
@endsection

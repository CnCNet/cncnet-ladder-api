@extends('layouts.app')
@section('title', 'Queue waits')

@php
    $session = \App\Models\QmQueueSession::class;
    $periodLabels = ['24h' => '24 hours', '7d' => '7 days', '30d' => '30 days'];
    $wait = fn (?float $seconds) => \App\Models\QmQueueSession::formatWait($seconds === null ? null : (int) round($seconds));
    $percent = fn (?float $rate) => $rate === null ? '—' : round($rate * 100) . '%';
    $hasOutcomes = array_sum($summary['outcomes']) > 0;
    $hasHours = array_sum(array_column($summary['hours'], 'matched')) > 0;
@endphp

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev('ra2') }}">
        <x-slot name="title">Queue Waits</x-slot>

        <div class="mini-breadcrumb d-none d-lg-flex">
            <div class="mini-breadcrumb-item">
                <a href="/"><span class="material-symbols-outlined">home</span></a>
            </div>
            <div class="mini-breadcrumb-item">
                <a href="/admin"><span class="material-symbols-outlined">admin_panel_settings</span></a>
            </div>
        </div>
    </x-hero-with-video>
@endsection

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="breadcrumb-nav">
        <div class="container">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="/"><span class="material-symbols-outlined">home</span></a></li>
                <li class="breadcrumb-item">
                    <a href="/admin"><span class="material-symbols-outlined pe-3">admin_panel_settings</span>Admin</a>
                </li>
                <li class="breadcrumb-item active">Queue waits</li>
            </ol>
        </div>
    </nav>
@endsection

@section('content')
    <section class="pt-4 mb-5">
        <div class="container">
            <div class="row g-2 align-items-center mb-4">
                <div class="col-auto">
                    <select class="form-select form-select-sm" aria-label="Ladder" onchange="window.location = this.value">
                        @foreach ($ladders as $option)
                            <option value="{{ route('admin.queue-wait.ladder', ['ladderId' => $option->id, 'period' => $period]) }}"
                                    @selected($option->id === $ladder->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto">
                    <div class="btn-group" role="group">
                        @foreach ($periodLabels as $value => $label)
                            <a href="{{ route('admin.queue-wait.ladder', ['ladderId' => $ladder->id, 'period' => $value]) }}"
                               class="btn btn-sm {{ $period === $value ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
                        @endforeach
                    </div>
                </div>
                <div class="col-auto ms-auto text-muted small">Times are UTC</div>
            </div>

            <div class="player-box player-card mb-3">
                <h3>Summary</h3>
                <div class="row text-center mb-3">
                    @foreach ([
                        '90th percentile wait' => $wait($summary['p90']),
                        'Give-up rate' => $percent($summary['give_up_rate']),
                        'Median wait' => $wait($summary['median']),
                        'Waiting now' => $waiting->where('is_observer', false)->count(),
                    ] as $label => $value)
                        <div class="col-6 col-md-3">
                            <div class="h2 mb-0">{{ $value }}</div>
                            <div class="text-muted">{{ $label }}</div>
                        </div>
                    @endforeach
                </div>

                @if ($hasOutcomes)
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                @foreach ($session::OUTCOME_LABELS as $label)
                                    <th>{{ $label }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                @foreach ($session::OUTCOME_LABELS as $outcome => $label)
                                    <td>{{ $summary['outcomes'][$outcome] }}</td>
                                @endforeach
                            </tr>
                        </tbody>
                    </table>
                @else
                    <p class="text-muted mb-0">No sessions ended in this period.</p>
                @endif
            </div>

            <div class="player-box player-card mb-3">
                <h3>Waiting now</h3>
                <div id="queue-wait-waiting" data-url="{{ route('admin.queue-wait.waiting', $ladder->id) }}">
                    @include('admin.queue-wait._waiting')
                </div>
            </div>

            @if ($summary['restricted'] !== null)
                @php($restricted = $summary['restricted'])
                <div class="player-box player-card mb-3">
                    <h3>Restricted players</h3>

                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th></th>
                                <th>Attempts</th>
                                <th>Match rate</th>
                                <th>Median wait</th>
                                <th>90th percentile wait</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (['restricted' => 'Restricted', 'others' => 'Everyone else'] as $key => $label)
                                <tr>
                                    <th>{{ $label }}</th>
                                    <td>{{ $restricted[$key]['attempts'] }}</td>
                                    <td>{{ $percent($restricted[$key]['match_rate']) }}</td>
                                    <td>{{ $wait($restricted[$key]['median']) }}</td>
                                    <td>{{ $wait($restricted[$key]['p90']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>

                    <div class="row">
                        <div class="col-md-6">
                            <h5>Why restricted players gave up</h5>
                            @if (empty($restricted['reasons']))
                                <p class="text-muted">No restricted player gave up.</p>
                            @else
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Last reason for no match</th>
                                            <th>Players gave up</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($restricted['reasons'] as $row)
                                            <tr>
                                                <td>{{ $session::REASON_LABELS[$row['reason']] ?? 'No reason recorded' }}</td>
                                                <td>{{ $row['total'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                        <div class="col-md-6">
                            <h5>Refused attempts</h5>
                            @if (empty($restricted['refused']))
                                <p class="text-muted">No attempts were refused.</p>
                            @else
                                <table class="table table-sm">
                                    <thead>
                                        <tr>
                                            <th>Player</th>
                                            <th>Refused</th>
                                            <th>Latest</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($restricted['refused'] as $row)
                                            <tr>
                                                <td>@include('admin.queue-wait._player', ['player' => $row['player'], 'restricted' => true, 'observer' => false])</td>
                                                <td>{{ $row['total'] }}</td>
                                                <td>{{ \Carbon\Carbon::parse($row['latest'])->format('j M H:i') }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            <div class="player-box player-card mb-3">
                <h3>Recent matches</h3>
                @if ($matches->isEmpty())
                    <p class="text-muted mb-0">No matches to show.</p>
                @else
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Matched</th>
                                <th>Game</th>
                                <th>Map</th>
                                <th>Players and their waits</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($matches as $match)
                                <tr>
                                    <td>{{ $match->matched_at->format('j M H:i') }}</td>
                                    <td>
                                        @if ($match->game_url)
                                            <a href="{{ $match->game_url }}">Game {{ $match->game_id }}</a>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td>{{ $match->map ?? '—' }}</td>
                                    <td>
                                        @foreach ($match->sessions as $row)
                                            @php($longest = !$row->is_observer && $row->wait_seconds === $match->longest_wait)
                                            <div>
                                                @include('admin.queue-wait._player', ['player' => $row->player, 'restricted' => $row->is_restricted, 'observer' => $row->is_observer])
                                                <span @class(['queue-wait-longest text-warning fw-bold' => $longest])>{{ $session::formatWait($row->wait_seconds) }}</span>
                                            </div>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @include('components.pagination.paginate', ['paginator' => $matches])
                @endif
            </div>

            <div class="player-box player-card mb-3">
                <h3>Gave up</h3>
                @if ($gaveUp->isEmpty())
                    <p class="text-muted mb-0">Nobody gave up.</p>
                @else
                    <table class="table table-sm">
                        <thead>
                            <tr>
                                <th>Left</th>
                                <th>Player</th>
                                <th>Waited</th>
                                <th>How</th>
                                <th>Last reason for no match</th>
                                <th>Matched within 10 minutes</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($gaveUp as $row)
                                <tr>
                                    <td>{{ $row->ended_at->format('j M H:i') }}</td>
                                    <td>@include('admin.queue-wait._player', ['player' => $row->player, 'restricted' => $row->is_restricted, 'observer' => $row->is_observer])</td>
                                    <td>{{ $session::formatWait($row->wait_seconds) }}</td>
                                    <td>
                                        {{ $session::EXIT_LABELS[$row->exit_type] ?? '—' }}
                                        @if ($row->outcome === $session::LEFT_QUICKLY)
                                            <span class="badge text-bg-secondary">{{ $session::OUTCOME_LABELS[$row->outcome] }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $session::REASON_LABELS[$row->last_no_match_reason] ?? '—' }}</td>
                                    <td>{{ $row->matched_soon ? 'Matched soon after' : 'No' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    @include('components.pagination.paginate', ['paginator' => $gaveUp])
                @endif
            </div>

            <div class="player-box player-card mb-3">
                <h3>Waits by hour</h3>
                @if ($hasHours)
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Hour joined</th>
                                <th>Matched</th>
                                <th>Median wait</th>
                                <th>90th percentile wait</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($summary['hours'] as $hour => $row)
                                <tr>
                                    <td>{{ sprintf('%02d:00', $hour) }}</td>
                                    <td>{{ $row['matched'] ?: '—' }}</td>
                                    <td>{{ $wait($row['median']) }}</td>
                                    <td>{{ $wait($row['p90']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @else
                    <p class="text-muted mb-0">No matched players in this period.</p>
                @endif
            </div>
        </div>
    </section>
@endsection

@section('js')
    <script type="text/javascript">
        (function() {
            const list = document.getElementById('queue-wait-waiting');
            let timer = null;

            // A failed refresh keeps the last list; the next interval tries again.
            function refresh() {
                fetch(list.dataset.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then((response) => response.ok && !response.redirected ? response.text() : null)
                    .then((html) => {
                        if (html !== null) {
                            list.innerHTML = html;
                        }
                    })
                    .catch(() => {});
            }

            function stop() {
                clearInterval(timer);
                timer = null;
            }

            function start() {
                stop();
                timer = setInterval(refresh, 15000);
            }

            document.addEventListener('visibilitychange', () => {
                stop();
                if (!document.hidden) {
                    refresh();
                    start();
                }
            });

            if (!document.hidden) {
                start();
            }
        })();
    </script>
@endsection

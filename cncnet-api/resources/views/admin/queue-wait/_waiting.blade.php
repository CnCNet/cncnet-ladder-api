@php
    $reasons = \App\Models\QmQueueSession::REASON_LABELS;
@endphp

@if ($waiting->isEmpty())
    <p class="text-muted mb-0">Nobody is waiting.</p>
@else
    <table class="table table-sm mb-0">
        <thead>
            <tr>
                <th>Player</th>
                <th>Waiting</th>
                <th>Last reason for no match</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($waiting as $session)
                <tr>
                    <td>@include('admin.queue-wait._player', ['player' => $session->player, 'restricted' => $session->is_restricted, 'observer' => $session->is_observer])</td>
                    <td>{{ \App\Models\QmQueueSession::formatWait(max(0, (int) $session->joined_at->diffInSeconds(now()))) }}</td>
                    <td>{{ $reasons[$session->last_no_match_reason] ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

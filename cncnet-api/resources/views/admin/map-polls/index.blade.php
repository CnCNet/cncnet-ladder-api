@extends('layouts.app')
@section('title', 'Map polls')

@include('admin.map-polls._header')

@section('content')
    <section class="pt-4 mb-5">
        <div class="container">
            @include('components.form-messages')

            <div class="row g-2 align-items-center mb-4">
                <div class="col-auto">
                    <select class="form-select form-select-sm" aria-label="Ladder" onchange="window.location = this.value">
                        {{-- A clan ladder reached by its URL is not one of the options --}}
                        @unless ($ladders->contains('id', $ladder->id))
                            <option selected disabled>{{ $ladder->name }}</option>
                        @endunless
                        @foreach ($ladders as $option)
                            <option value="{{ route('admin.map-polls.ladder', $option->id) }}" @selected($option->id === $ladder->id)>{{ $option->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto ms-auto text-muted small">Times are UTC</div>
            </div>

            @if ($canManage)
                <div class="player-box player-card mb-3">
                    <h3>Open a poll</h3>
                    <p class="text-muted">The poll asks about the valid maps in the ladder's current pool. Later pool changes do not affect it.</p>
                    <form method="POST" action="{{ route('admin.map-polls.store', $ladder->id) }}" class="row g-3 align-items-end">
                        @csrf
                        <div class="col-md-6">
                            <label for="title" class="form-label">Title</label>
                            <input type="text" id="title" name="title" class="form-control border" maxlength="100" required value="{{ old('title') }}">
                        </div>
                        <div class="col-md-4">
                            <label for="closes_at" class="form-label">Closes at (UTC)</label>
                            <input type="datetime-local" id="closes_at" name="closes_at" class="form-control border" required value="{{ old('closes_at') }}">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary w-100">Open poll</button>
                        </div>
                    </form>
                </div>
            @endif

            <div class="player-box player-card">
                <h3>Polls</h3>
                @if ($polls->isEmpty())
                    <p class="mb-0">This ladder has no polls yet.</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-dark align-middle mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Title</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Closes / closed</th>
                                    <th scope="col"><span class="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($polls as $poll)
                                    <tr>
                                        <td>{{ $poll->title }}</td>
                                        <td>{{ $poll->isOpen() ? 'Open' : 'Closed' }}</td>
                                        <td>{{ ($poll->endedAt() ?? $poll->closes_at)->format('j M Y, H:i') }}</td>
                                        <td class="text-end">
                                            <a href="{{ route('admin.map-polls.results', [$ladder->id, $poll->id]) }}" class="btn btn-sm btn-secondary">Results</a>
                                            @if ($poll->isOpen())
                                                <a href="{{ route('map-polls.show', $poll->id) }}" class="btn btn-sm btn-outline-secondary">Voting page</a>
                                                @if ($canManage)
                                                    <form method="POST" action="{{ route('admin.map-polls.close', [$ladder->id, $poll->id]) }}" class="d-inline"
                                                          onsubmit="return confirm('Close this poll now? Voting stops and it cannot be reopened.')">
                                                        @csrf
                                                        <button type="submit" class="btn btn-sm btn-danger">Close</button>
                                                    </form>
                                                @endif
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </section>
@endsection

@extends('layouts.app')
@section('title', $poll->title)

@php
    // After a refused save the form shows what was submitted, not what is stored.
    $resubmitted = session()->hasOldInput();
    $selected = [
        'likes' => array_map('intval', array_filter((array) ($resubmitted ? old('likes', []) : $likes), 'is_scalar')),
        'dislikes' => array_map('intval', array_filter((array) ($resubmitted ? old('dislikes', []) : $dislikes), 'is_scalar')),
    ];
    $limits = [
        'likes' => \App\Services\MapPolls\MapPollService::MAX_LIKES,
        'dislikes' => \App\Services\MapPolls\MapPollService::MAX_DISLIKES,
    ];
    $commentText = $resubmitted ? old('comment') : $comment;
@endphp

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev($poll->ladder->abbreviation) }}">
        <x-slot name="title">{{ $poll->title }}</x-slot>
        <x-slot name="description">{{ $poll->ladder->name }} map poll</x-slot>
    </x-hero-with-video>
@endsection

@section('content')
    <section class="pt-4 mb-5 map-poll">
        <div class="container">
            <p class="text-muted">
                {{ $poll->isOpen() ? 'Open until' : 'Closed' }}
                {{ ($poll->endedAt() ?? $poll->closes_at)->format('j M Y, H:i') }} UTC
            </p>

            @include('components.form-messages')

            @if ($refusal !== null)
                @if (session('error') !== $refusal)
                    <div class="alert alert-warning">{{ $refusal }}</div>
                @endif
            @else
                <p>
                    Pick up to {{ $limits['likes'] }} maps you like and up to {{ $limits['dislikes'] }} you dislike.
                    You can change your votes until the poll closes.
                </p>
                <p class="text-muted">Moderators see totals and comments, not who cast them.</p>

                <form method="POST" action="{{ route('map-polls.ballot', $poll->id) }}" data-map-poll>
                    @csrf

                    <div class="row row-cols-2 row-cols-md-3 row-cols-lg-4 g-3 mb-4">
                        @foreach ($poll->maps as $map)
                            <div class="col">
                                <div class="card h-100 map-poll-card">
                                    @if ($map->imageUrl())
                                        <img src="{{ $map->imageUrl() }}" class="card-img-top map-poll-image" alt="" loading="lazy">
                                    @else
                                        <div class="map-poll-image map-poll-no-image" aria-hidden="true">No image</div>
                                    @endif
                                    <div class="card-body p-2 d-flex flex-column">
                                        <h2 class="map-poll-name">{{ $map->name }}</h2>
                                        <div class="d-flex flex-wrap gap-2 mt-auto">
                                            @foreach (['likes' => ['Like', 'Liked', 'up'], 'dislikes' => ['Dislike', 'Disliked', 'down']] as $list => [$label, $selectedLabel, $thumb])
                                                <input type="checkbox" class="btn-check map-poll-check-{{ $list }}" autocomplete="off"
                                                       id="{{ $list }}-{{ $map->id }}" name="{{ $list }}[]" value="{{ $map->id }}"
                                                       aria-label="{{ $label }} {{ $map->name }}"
                                                       @checked(in_array($map->id, $selected[$list], true))>
                                                <label class="btn btn-sm map-poll-button" for="{{ $list }}-{{ $map->id }}">
                                                    <span class="map-poll-when-off"><i class="bi bi-hand-thumbs-{{ $thumb }}" aria-hidden="true"></i> {{ $label }}</span>
                                                    <span class="map-poll-when-on"><i class="bi bi-hand-thumbs-{{ $thumb }}-fill" aria-hidden="true"></i> {{ $selectedLabel }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <div class="mb-3">
                        <label for="comment" class="form-label">Comment (optional)</label>
                        <textarea id="comment" name="comment" class="form-control border" rows="3"
                                  maxlength="{{ \App\Services\MapPolls\MapPollService::MAX_COMMENT }}">{{ $commentText }}</textarea>
                    </div>

                    <div class="map-poll-bar">
                        <div aria-live="polite">
                            <span class="me-3">
                                <strong data-map-poll-left="likes" data-limit="{{ $limits['likes'] }}">{{ max(0, $limits['likes'] - count($selected['likes'])) }}</strong>
                                likes left
                            </span>
                            <span>
                                <strong data-map-poll-left="dislikes" data-limit="{{ $limits['dislikes'] }}">{{ max(0, $limits['dislikes'] - count($selected['dislikes'])) }}</strong>
                                dislikes left
                            </span>
                        </div>
                        <button type="submit" class="btn btn-primary">{{ $hasBallot ? 'Save changes' : 'Save votes' }}</button>
                    </div>
                </form>
            @endif
        </div>
    </section>
@endsection

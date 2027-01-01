@extends('layouts.app')
@section('title', $poll->title)

@section('meta')
    <meta property="og:description" content="{{ $poll->ladder->name }} map poll. {{ $poll->isOpen() ? 'Open until' : 'Closed' }} {{ ($poll->endedAt() ?? $poll->closes_at)->format('j M Y, H:i') }} UTC." />
@endsection

@section('feature')
    <x-hero-with-video video="{{ \App\Models\URLHelper::getVideoUrlbyAbbrev($poll->ladder->abbreviation) }}">
        <x-slot name="title">{{ $poll->title }}</x-slot>
        <x-slot name="description">{{ $poll->ladder->name }} map poll</x-slot>
    </x-hero-with-video>
@endsection

@section('content')
    <section class="pt-4 mb-5">
        <div class="container">
            <p class="text-muted">
                {{ $poll->isOpen() ? 'Open until' : 'Closed' }}
                {{ ($poll->endedAt() ?? $poll->closes_at)->format('j M Y, H:i') }} UTC
            </p>

            @if ($poll->isOpen())
                <p>Log in to vote on the maps in this poll.</p>
                <a href="/auth/login" class="btn btn-primary">Log in to vote</a>
            @else
                <p>This poll has closed.</p>
            @endif
        </div>
    </section>
@endsection

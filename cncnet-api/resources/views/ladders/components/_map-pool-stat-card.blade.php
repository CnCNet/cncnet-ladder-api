@php
    $qmMap = $stat['qm_map'];
    $map = $stat['map'];
    $gameCount = $stat['game_count'];
    $percentage = $stat['percentage'];
    $noGamesClass = $gameCount == 0 ? 'opacity-50' : '';
    $imageHash = $map->image_hash ?: $map->hash;
    $imageUrl = "/images/maps/{$ladder->game}/{$imageHash}.png";
    $title = filled($qmMap->description) ? $qmMap->description : $map->name;
@endphp

<div class="col-xl-3 col-lg-4 col-md-6 mb-4">
    <div class="card bg-dark text-white h-100 {{ $noGamesClass }}">
        <img src="{{ $imageUrl }}"
             class="card-img-top"
             alt="{{ $title }}"
             style="height: 200px; object-fit: cover; background: #2c3e50;"
             loading="lazy"
             onerror="this.style.display='none'">
        <div class="card-body">
            <h5 class="card-title">{{ $title }}</h5>

            <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top border-secondary">
                <div>
                    <h3 class="mb-0 {{ $gameCount > 0 ? 'text-primary' : 'text-muted' }}">{{ $gameCount }}</h3>
                    <small class="text-muted text-uppercase">Games</small>
                </div>
                <div class="text-end">
                    <h3 class="mb-0 {{ $gameCount > 0 ? 'text-success' : 'text-muted' }}">{{ $percentage }}%</h3>
                    <small class="text-muted text-uppercase">Share</small>
                </div>
            </div>

            @if ($totalGames > 0)
                <div class="progress mt-3" style="height: 8px;">
                    <div class="progress-bar bg-gradient"
                         role="progressbar"
                         style="width: {{ min($percentage, 100) }}%;"
                         aria-valuenow="{{ $percentage }}"
                         aria-valuemin="0"
                         aria-valuemax="100">
                    </div>
                </div>
            @endif
        </div>
    </div>
    </div>

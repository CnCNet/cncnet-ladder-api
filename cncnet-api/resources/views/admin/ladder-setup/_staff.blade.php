@php
    $isGod = $user->isGod();
    $isLadderAdmin = $user->isLadderAdmin($ladder);
    $isLadderMod = $user->isLadderMod($ladder);

    $sections = [
        [
            'key' => 'admin',
            'title' => 'Admins',
            'members' => $admins,
            'canManage' => $isGod,
            'showEmail' => $isGod,
            'placeholder' => 'newAdmin@email.com',
        ],
        [
            'key' => 'moderator',
            'title' => 'Moderators',
            'members' => $moderators,
            'canManage' => $isGod || $isLadderAdmin,
            'showEmail' => $isGod,
            'placeholder' => 'newMod@email.com',
        ],
        [
            'key' => 'tester',
            'title' => 'Testers',
            'members' => $testers,
            'canManage' => $isGod || $isLadderAdmin || $isLadderMod,
            'showEmail' => $isGod || $isLadderAdmin || $isLadderMod,
            'placeholder' => 'newTester@email.com',
        ],
    ];
@endphp

<div class="row g-3">
    @foreach ($sections as $section)
        <div class="col-12 col-lg-4">
            <div class="player-box player-card" id="staff-{{ $section['key'] }}">
                <h5 class="ladder-setup-card-title">{{ $section['title'] }}</h5>

                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                @if ($section['showEmail'])
                                    <th scope="col">Email</th>
                                @endif
                                @if ($section['canManage'])
                                    <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($section['members'] as $member)
                                <tr>
                                    <td>{{ $member->user->name }}</td>
                                    @if ($section['showEmail'])
                                        <td class="text-break">{{ $member->user->email }}</td>
                                    @endif
                                    @if ($section['canManage'])
                                        <td class="text-end">
                                            <form method="POST" action="remove/{{ $section['key'] }}" class="d-inline">
                                                @csrf
                                                <input type="hidden" name="ladder_admin_id" value="{{ $member->id }}">
                                                <button type="submit" id="remove_{{ $section['key'] }}_{{ $member->id }}" class="btn btn-link btn-sm p-0">Remove</button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="text-muted">None</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                @if ($section['canManage'])
                    <form method="POST" action="add/{{ $section['key'] }}" class="mt-3">
                        @csrf
                        <label for="add_{{ $section['key'] }}_email" class="form-label">Add {{ strtolower(\Illuminate\Support\Str::singular($section['title'])) }} by email</label>
                        <input type="text" id="add_{{ $section['key'] }}_email" name="email" class="form-control border"
                            placeholder="{{ $section['placeholder'] }}" />
                        <button type="submit" class="btn btn-primary btn-md mt-2">Add</button>
                    </form>
                @endif
            </div>
        </div>
    @endforeach
</div>

<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="player-box player-card">
            <h5 class="ladder-setup-card-title">Ladder sides</h5>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Name</th>
                            <th scope="col" class="text-end"><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sides as $side)
                            <tr>
                                <td>{{ $side->local_id }}</td>
                                <td>{{ $side->name }}</td>
                                <td class="text-end">
                                    <form method="POST" action="remSide" class="d-inline"
                                        onsubmit="return confirm(@js('Remove side ' . $side->local_id . ' (' . $side->name . ')?'));">
                                        @csrf
                                        <input type="hidden" name="local_id" value="{{ $side->local_id }}">
                                        <button type="submit" class="btn btn-link btn-sm p-0 text-danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3" class="text-muted">No sides yet</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <form method="POST" action="addSide" class="mt-3">
                @csrf
                <div class="row g-2 align-items-end">
                    <div class="col-4 col-sm-3">
                        <label for="add_side_local_id" class="form-label">Index</label>
                        <input id="add_side_local_id" name="local_id" type="number" class="form-control border" value="{{ $nextSideIndex }}" />
                    </div>
                    <div class="col-8 col-sm-6">
                        <label for="add_side_name" class="form-label">Side Name</label>
                        <input id="add_side_name" name="name" type="text" class="form-control border" value="">
                    </div>
                    <div class="col-12 col-sm-3">
                        <button type="submit" class="btn btn-primary btn-md w-100">Add Side</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="col-12 col-lg-6">
        @if ($rule !== null)
            <div class="player-box player-card">
                <h5 class="ladder-setup-card-title">Quick Match faction rules</h5>

                <form method="POST" action="rules">
                    @csrf
                    <input type="hidden" name="id" value="{{ $rule->id }}">
                    <input type="hidden" name="allowed_sides_present" value="1">

                    @php $sideIdsAllowed = array_map('trim', explode(',', (string) $rule->allowed_sides)); @endphp
                    <fieldset class="mb-3">
                        <legend class="form-label fs-6">Allowed Sides</legend>
                        <div class="ladder-setup-checklist">
                            @forelse ($sides as $side)
                                <div class="form-check">
                                    <input class="form-check-input" id="qm_allowed_side_{{ $side->id }}" type="checkbox" name="allowed_sides[]"
                                        value="{{ $side->local_id }}" @if (in_array((string) $side->local_id, $sideIdsAllowed, true)) checked @endif />
                                    <label class="form-check-label" for="qm_allowed_side_{{ $side->id }}">{{ $side->local_id }} - {{ $side->name }}</label>
                                </div>
                            @empty
                                <p class="text-muted mb-0">Add sides first.</p>
                            @endforelse
                        </div>
                    </fieldset>

                    <div class="mb-3">
                        <label for="qm_all_sides" class="form-label">Random Sides</label>
                        <input id="qm_all_sides" name="all_sides" type="text" class="form-control" value="{{ $rule->all_sides }}" />
                    </div>

                    <button type="submit" class="btn btn-primary">Save faction rules</button>
                </form>
            </div>
        @else
            @include('admin.ladder-setup._qm-disabled', ['compact' => true])
        @endif
    </div>
</div>

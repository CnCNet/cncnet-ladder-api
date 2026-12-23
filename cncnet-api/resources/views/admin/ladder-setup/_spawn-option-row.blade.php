{{-- One ladder spawn option value as an inline form. $sov->id is 'new' for the Add row. --}}
@php $isNew = $sov->id === 'new'; @endphp
<form method="POST" action="optval" class="ladder-setup-sov-row row g-2 align-items-end mb-2">
    @csrf
    <input type="hidden" name="id" value="{{ $sov->id }}" />
    <input type="hidden" name="ladder_id" value="{{ $ladder->id }}" />
    <input type="hidden" name="qm_map_id" value="" />

    <div class="col-12 col-sm-5">
        <label for="sov_option_{{ $sov->id }}" class="form-label {{ $isNew ? '' : 'visually-hidden' }}">{{ $isNew ? 'New option' : 'Option' }}</label>
        <select name="spawn_option_id" class="form-control" id="sov_option_{{ $sov->id }}">
            @foreach ($spawnOptions as $opt)
                <option value="{{ $opt->id }}" @if ($opt->id == $sov->spawn_option_id) selected @endif>{{ $opt->name->string }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-12 col-sm-3">
        <label for="sov_value_{{ $sov->id }}" class="form-label {{ $isNew ? '' : 'visually-hidden' }}">Value</label>
        <input type="text" name="value" class="form-control" id="sov_value_{{ $sov->id }}"
            value="{{ !$isNew && $sov->value ? $sov->value->string : '' }}" />
    </div>
    <div class="col-12 col-sm-4 d-flex gap-2">
        @if ($isNew)
            <button type="submit" name="update" value="1" class="btn btn-primary btn-md">Add</button>
        @else
            <button type="submit" name="update" value="1" class="btn btn-primary btn-md">Update</button>
            <button type="submit" name="update" value="2" class="btn btn-danger btn-md">Remove</button>
        @endif
    </div>
</form>

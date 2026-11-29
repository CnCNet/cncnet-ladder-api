@if ($rule !== null)
    <div class="player-box player-card">
        <h5 class="ladder-setup-card-title">Point system</h5>

        <form method="POST" action="rules">
            @csrf
            <input type="hidden" name="id" value="{{ $rule->id }}">

            <div class="row g-3 mb-3">
                <div class="col-12 col-md-6">
                    <label for="qm_wol_k" class="form-label">WOL Points K Value
                        <span class="material-symbols-outlined ladder-setup-help" data-bs-toggle="tooltip" title="The Westwood Online (WOL) component. This is an ELO-like system that resets every month.">help</span>
                    </label>
                    <input id="qm_wol_k" type="number" min="0" name="wol_k" class="form-control" value="{{ $rule->wol_k }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_upset_k" class="form-label">Upset K Value
                        <span class="material-symbols-outlined ladder-setup-help" data-bs-toggle="tooltip" title="Based on continuous CnCNet-ELO. Depending on win probability, the winner may gain up to upset_k bonus points.">help</span>
                    </label>
                    <input id="qm_upset_k" type="number" min="0" name="upset_k" class="form-control" value="{{ $rule->upset_k }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_upset_k_loser_multiplier" class="form-label">Upset K Loser Multiplier
                        <span class="material-symbols-outlined ladder-setup-help" data-bs-toggle="tooltip" title="Factor applied to the loser's penalty for the upset component (upset_k × upset_k_loser_multiplier).">help</span>
                    </label>
                    <input id="qm_upset_k_loser_multiplier" type="number" step="0.01" min="0" max="1" name="upset_k_loser_multiplier" class="form-control" value="{{ $rule->upset_k_loser_multiplier }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_fixed_points" class="form-label">Fixed Points
                        <span class="material-symbols-outlined ladder-setup-help" data-bs-toggle="tooltip" title="Fixed amount of points granted for each win or loss.">help</span>
                    </label>
                    <input id="qm_fixed_points" type="number" min="0" name="fixed_points" class="form-control" value="{{ $rule->fixed_points }}" />
                </div>

                <div class="col-12 col-md-6">
                    <label for="qm_no_negative_points" class="form-label">No Negative Points
                        <span class="material-symbols-outlined ladder-setup-help" data-bs-toggle="tooltip" title="When turned on, ladder points cannot drop below zero. When turned off, players might end up with negative points.">help</span>
                    </label>
                    <select id="qm_no_negative_points" name="no_negative_points" class="form-control">
                        <option value="1" @if ($rule->no_negative_points) selected @endif>Yes</option>
                        <option value="0" @if (!$rule->no_negative_points) selected @endif>No</option>
                    </select>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Save scoring</button>
        </form>
    </div>
@else
    @include('admin.ladder-setup._qm-disabled')
@endif

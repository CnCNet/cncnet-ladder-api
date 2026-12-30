{{--
    Report control for the game page. The page is publicly cached, so this markup is the same for
    every visitor; MatchReport.ts fetches who is looking and fills it in.
--}}
<div id="matchReport" class="my-3" data-state-url="{{ route('match-reports.state', $game->id) }}"
    data-report-url="{{ route('match-reports.store', $game->id) }}"
    data-message-url="{{ route('match-reports.messages', $game->id) }}">

    <a class="btn btn-report d-none" data-report-login><span aria-hidden="true">🚩</span> Log in to report this match</a>
    <button type="button" class="btn btn-report d-none" data-report-button disabled>
        <span aria-hidden="true">🚩</span> <span data-report-label>Report match</span>
    </button>
    <p class="text-muted small mt-2 mb-0" data-report-reason></p>
    <p class="text-success small mt-2 mb-0" data-report-success></p>
    <a class="d-none small mt-2 text-decoration-underline" target="_blank" rel="noopener" data-report-discord>View in Discord <span aria-hidden="true">↗</span></a>

    <div class="modal fade text-start" id="matchReportModal" tabindex="-1" aria-labelledby="matchReportTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content match-report-dialog" data-report-form novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="matchReportTitle">
                        <span aria-hidden="true">🚩</span> <span data-report-title>Report match</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger d-none" role="alert" data-report-errors></div>

                    <div data-report-new-only>
                        <div class="mb-4">
                            <label for="matchReportPlayer" class="form-label">Who are you reporting?</label>
                            <select id="matchReportPlayer" name="reported_player_id" class="form-select" required
                                aria-describedby="matchReportPlayerError">
                                <option value="" selected disabled>Choose a player</option>
                                <option value="none">Not applicable</option>
                            </select>
                            <div class="invalid-feedback" id="matchReportPlayerError" data-report-error="reported_player_id"></div>
                        </div>

                        <div class="mb-4">
                            <label for="matchReportTag" class="form-label">Reason</label>
                            <select id="matchReportTag" name="tag" class="form-select" required aria-describedby="matchReportTagError">
                                <option value="" selected disabled>Choose a reason</option>
                                @foreach (\App\Models\MatchReport::TAGS as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <div class="invalid-feedback" id="matchReportTagError" data-report-error="tag"></div>
                            <div class="match-report-note mt-2 d-none" data-report-griefing>
                                Read the griefing rules in #ra2yr-ladder-info before reporting.
                            </div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <div class="d-flex justify-content-between align-items-baseline">
                            <label for="matchReportMessage" class="form-label">What happened?</label>
                            <span class="form-text mt-0" data-report-counter>0 / 1000</span>
                        </div>
                        <textarea id="matchReportMessage" name="message" class="form-control" rows="5" maxlength="1000" required
                            placeholder="Describe what happened and roughly when in the match." aria-describedby="matchReportMessageError"></textarea>
                        <div class="invalid-feedback" id="matchReportMessageError" data-report-error="message"></div>
                    </div>

                    <div class="form-check" data-report-new-only>
                        <input class="form-check-input" type="checkbox" id="matchReportAnonymous" name="anonymous" />
                        <label class="form-check-label" for="matchReportAnonymous">Submit anonymously</label>
                        <div class="form-text mt-0">Ladder moderators can still see who you are.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-link text-reset text-decoration-none" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-report-solid" data-report-submit>Send report</button>
                </div>
            </form>
        </div>
    </div>
</div>

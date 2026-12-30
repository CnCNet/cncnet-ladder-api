{{--
    Report control for the game page. The page is publicly cached, so this markup is the same for
    every visitor; MatchReport.ts fetches who is looking and fills it in.
--}}
<div id="matchReport" class="mt-3" data-state-url="{{ route('match-reports.state', $game->id) }}"
    data-report-url="{{ route('match-reports.store', $game->id) }}"
    data-message-url="{{ route('match-reports.messages', $game->id) }}">

    <a class="btn btn-outline-secondary d-none" data-report-login>Log in to report this match</a>
    <button type="button" class="btn btn-outline-secondary d-none" data-report-button disabled>Report match</button>
    <p class="text-muted small mt-2 mb-0" data-report-reason></p>
    <p class="text-success small mt-2 mb-0" data-report-success></p>

    <div class="modal fade text-start" id="matchReportModal" tabindex="-1" aria-labelledby="matchReportTitle" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" data-report-form novalidate>
                <div class="modal-header">
                    <h5 class="modal-title" id="matchReportTitle" data-report-title>Report match</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger d-none" role="alert" data-report-errors></div>

                    <div data-report-new-only>
                        <div class="mb-3">
                            <label for="matchReportPlayer" class="form-label">Reported player</label>
                            <select id="matchReportPlayer" name="reported_player_id" class="form-select">
                                <option value="">Not applicable</option>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="matchReportTag" class="form-label">Tag</label>
                            <select id="matchReportTag" name="tag" class="form-select">
                                <option value="" selected disabled>Choose a tag</option>
                                @foreach (\App\Models\MatchReport::TAGS as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <div class="form-text d-none" data-report-griefing>
                                Read the griefing rules in #ra2yr-ladder-info before reporting.
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="matchReportMessage" class="form-label">Message</label>
                        <textarea id="matchReportMessage" name="message" class="form-control" rows="5" maxlength="1000"></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Evidence links (optional)</label>
                        @for ($i = 0; $i < 3; $i++)
                            <input type="url" class="form-control mb-2" maxlength="500" placeholder="https://"
                                aria-label="Evidence link {{ $i + 1 }}" data-report-link />
                        @endfor
                    </div>

                    <div class="form-check" data-report-new-only>
                        <input class="form-check-input" type="checkbox" id="matchReportAnonymous" name="anonymous" />
                        <label class="form-check-label" for="matchReportAnonymous">Submit anonymously</label>
                        <div class="form-text">Ladder moderators can still see who you are.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" data-report-submit>Send</button>
                </div>
            </form>
        </div>
    </div>
</div>

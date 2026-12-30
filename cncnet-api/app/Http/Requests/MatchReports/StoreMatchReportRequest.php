<?php

namespace App\Http\Requests\MatchReports;

use App\Models\MatchReport;
use App\Services\MatchReports\MatchReportService;
use Illuminate\Validation\Rule;

class StoreMatchReportRequest extends StoreMatchReportMessageRequest
{
    public function rules(): array
    {
        $playerIds = app(MatchReportService::class)->players($this->game())->keys()->all();

        return parent::rules() + [
            'reported_player_id' => ['present', 'nullable', 'integer', Rule::in($playerIds)],
            'tag' => ['required', 'string', Rule::in(array_keys(MatchReport::TAGS))],
            'anonymous' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'reported_player_id.in' => 'Choose a player from this match.',
        ];
    }
}

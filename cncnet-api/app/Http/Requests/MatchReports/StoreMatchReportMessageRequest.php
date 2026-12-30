<?php

namespace App\Http\Requests\MatchReports;

use App\Models\Game;
use App\Services\MatchReports\MatchReportService;
use Illuminate\Foundation\Http\FormRequest;

class StoreMatchReportMessageRequest extends FormRequest
{
    private ?Game $game = null;

    public function authorize(): bool
    {
        return true;
    }

    /** The match named in the route. A match that cannot be reported is a 404, whatever was sent. */
    public function game(): Game
    {
        if ($this->game === null)
        {
            $game = app(MatchReportService::class)->findReportableGame((int) $this->route('gameId'), $this->user());
            abort_if($game === null, 404, 'This match cannot be reported.');
            $this->game = $game;
        }

        return $this->game;
    }

    public function rules(): array
    {
        $this->game();

        return [
            'message' => ['required', 'string', 'max:1000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $message = $this->input('message');
        if (is_string($message))
        {
            // Browsers send CRLF, which would count twice against the length limit.
            $this->merge(['message' => str_replace("\r\n", "\n", $message)]);
        }
    }
}

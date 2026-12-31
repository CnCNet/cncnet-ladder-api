<?php

namespace App\Http\Requests\MapPolls;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

class StoreMapPollRequest extends FormRequest
{
    private const CLOSES_AT_FORMAT = 'Y-m-d\TH:i';

    public function authorize(): bool
    {
        // The route's restrict middleware decides who may open a poll.
        return true;
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:100'],
            'closes_at' => ['required', 'date_format:' . self::CLOSES_AT_FORMAT, 'after:now'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Enter a title.',
            'title.string' => 'Enter a title.',
            'title.max' => 'The title can be at most 100 characters.',
            'closes_at.required' => 'Enter a close time.',
            'closes_at.date_format' => 'Enter the close time as a date and time.',
            'closes_at.after' => 'The close time must be in the future.',
        ];
    }

    public function closesAt(): Carbon
    {
        // "!" zeroes the seconds, which the form does not send.
        return Carbon::createFromFormat('!' . self::CLOSES_AT_FORMAT, $this->validated('closes_at'), 'UTC');
    }
}

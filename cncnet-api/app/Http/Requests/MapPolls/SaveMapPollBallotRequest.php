<?php

namespace App\Http\Requests\MapPolls;

use App\Models\MapPoll;
use App\Services\MapPolls\MapPollService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveMapPollBallotRequest extends FormRequest
{
    private ?MapPoll $poll = null;

    /** An unknown poll, or one on a ladder the user may not view, is not found. */
    public function authorize(): bool
    {
        $this->poll = MapPoll::with('ladder', 'maps')->find($this->route('pollId'));
        abort_if($this->poll === null || !$this->poll->ladder->allowedToView($this->user()), 404);

        return true;
    }

    public function poll(): MapPoll
    {
        return $this->poll;
    }

    protected function prepareForValidation(): void
    {
        // Line breaks count as one character, as they do in the form.
        if (is_string($this->input('comment')))
        {
            $this->merge(['comment' => str_replace("\r\n", "\n", $this->input('comment'))]);
        }
    }

    public function rules(): array
    {
        $mapIds = Rule::in($this->poll->maps->pluck('id')->all());

        return [
            'likes' => ['sometimes', 'array', 'max:' . MapPollService::MAX_LIKES],
            'likes.*' => ['integer', 'distinct', $mapIds],
            'dislikes' => ['sometimes', 'array', 'max:' . MapPollService::MAX_DISLIKES],
            'dislikes.*' => ['integer', 'distinct', $mapIds],
            'comment' => ['nullable', 'string', 'max:' . MapPollService::MAX_COMMENT],
        ];
    }

    public function messages(): array
    {
        $messages = [
            'likes.max' => 'You can like up to ' . MapPollService::MAX_LIKES . ' maps.',
            'dislikes.max' => 'You can dislike up to ' . MapPollService::MAX_DISLIKES . ' maps.',
            'comment.max' => 'The comment can be at most ' . MapPollService::MAX_COMMENT . ' characters.',
            'comment.string' => 'The comment must be text.',
        ];

        foreach (['likes', 'dislikes'] as $list)
        {
            $messages["$list.array"] = 'The selected maps could not be read.';
            $messages["$list.*.integer"] = 'One of the selected maps is not in this poll.';
            $messages["$list.*.in"] = 'One of the selected maps is not in this poll.';
            $messages["$list.*.distinct"] = 'The same map was selected twice.';
        }

        return $messages;
    }

    public function after(): array
    {
        return [
            function (Validator $validator)
            {
                $likes = array_filter((array) $this->input('likes'), 'is_scalar');
                $dislikes = array_filter((array) $this->input('dislikes'), 'is_scalar');

                if (array_intersect($likes, $dislikes))
                {
                    $validator->errors()->add('likes', 'A map cannot be both liked and disliked.');
                }

                if (empty($this->input('likes')) && empty($this->input('dislikes')))
                {
                    $validator->errors()->add('likes', 'Choose at least one map to like or dislike.');
                }
            },
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('map-polls.show', $this->poll->id);
    }
}

<?php

namespace App\Http\Services;

use App\Models\UserSettings;
use Illuminate\Http\Request;

class UserService
{
    public function __construct()
    {
    }


    public function getUserPreferences($user)
    {
        $userSettings = $user->userSettings;

        // Check this user is allowed to set observer mode
        if (!$user->isObserver())
        {
            unset($userSettings["observer_mode"]);
        }

        return $userSettings;
    }

    /**
     * 
     * @param Request $request 
     * @param mixed $user 
     * @return \App\Models\UserSettings
     */
    public function updateUserPreferencesFromRequest(Request $request, $user)
    {
        $userSettings = $user->userSettings;
        if ($userSettings === null)
        {
            $userSettings = new UserSettings();
            $userSettings->user_id = $user->id;
        }

        $requestData = array_map('intval', array_filter($request->only([
            'skip_score_screen',
            'match_any_map',
            'disabledPointFilter', // As column in database
            'is_anonymous', // As column in database
            'match_ai',
        ]), function ($value)
        {
            return $value !== null; // Include 0 in the filtered array
        }));

        // observer_mode (string field) goes through the shared method: forced to null for non-observers,
        // absent/invalid values leave it unchanged. update() below also saves this dirty attribute.
        $observerMode = $request->input('observer_mode');
        $userSettings->applyObserverMode($user, is_string($observerMode) ? $observerMode : null, 'api');

        $userSettings->update($requestData);

        return $user->userSettings;
    }
}

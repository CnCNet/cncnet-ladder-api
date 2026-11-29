<?php

namespace Tests\Feature\Account;

use App\Models\User;
use App\Models\UserSettings;

trait AccountTestHelpers
{
    private function makeUser(string $name, ?string $group = null, array $attributes = []): User
    {
        $user = new User();
        $user->name = $name;
        $user->email = strtolower($name) . '-' . uniqid() . '@test.com';
        $user->password = 'x';
        if ($group !== null)
            $user->group = $group;
        foreach ($attributes as $key => $value)
            $user->{$key} = $value;
        $user->save();

        // Reload so DB defaults (e.g. avatar_upload_allowed = 1) are on the model, as for a real request.
        return $user->fresh();
    }

    private function makeSettings(User $user, array $attributes = []): UserSettings
    {
        $settings = new UserSettings();
        $settings->user_id = $user->id;
        foreach ($attributes as $key => $value)
            $settings->{$key} = $value;
        $settings->save();

        return $settings;
    }

    private function settingsOf(User $user): ?UserSettings
    {
        return UserSettings::where('user_id', $user->id)->first();
    }
}

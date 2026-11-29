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

        return $user;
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

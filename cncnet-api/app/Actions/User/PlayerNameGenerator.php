<?php

namespace App\Actions\User;

use App\Models\Player;

class PlayerNameGenerator
{
    /**
     * A random "Deleted-xxxxxxxx" nickname that no player uses on any ladder.
     */
    public function uniqueDeletedName(): string
    {
        do
        {
            $candidate = 'Deleted-' . $this->randomSuffix();
        }
        while (Player::where('username', $candidate)->exists());

        return $candidate;
    }

    protected function randomSuffix(): string
    {
        return bin2hex(random_bytes(4));
    }
}

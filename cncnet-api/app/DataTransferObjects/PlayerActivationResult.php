<?php

namespace App\DataTransferObjects;

/**
 * The outcome of activating or toggling a player's active handle.
 */
final class PlayerActivationResult
{
    public const ACTIVATED      = 'activated';
    public const ALREADY_ACTIVE = 'already_active';
    public const LIMIT_REACHED  = 'limit_reached';
    public const DEACTIVATED    = 'deactivated';
    public const HAS_GAMES      = 'has_games';

    public function __construct(
        public readonly string $status,
        public readonly int $limit,
        /** @var string[] usernames of the user's active nicknames on the ladder (filled for LIMIT_REACHED) */
        public readonly array $activeUsernames = [],
    ) {}
}

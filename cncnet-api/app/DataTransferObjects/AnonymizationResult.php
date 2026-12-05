<?php

namespace App\DataTransferObjects;

/**
 * The outcome of anonymizing a user's account group.
 */
final readonly class AnonymizationResult
{
    /**
     * @param int[] $userIds ids of the users that were anonymized by this run
     */
    public function __construct(public array $userIds)
    {
    }

    public function count(): int
    {
        return count($this->userIds);
    }
}

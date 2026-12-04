<?php

return [
    // Days between a self-service deletion request and the automatic anonymization.
    'grace_days' => 7,

    // HMAC key for ban-evasion hashes. Null falls back to app.key.
    'ban_hash_secret' => env('BAN_HASH_SECRET') ?: null,
];

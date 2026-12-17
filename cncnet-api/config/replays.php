<?php

return [

    // Largest single replay upload accepted, in megabytes. The Quick Match client applies the same
    // limit before uploading, so exceeding it means a malformed or tampered file.
    'max_upload_mb' => env('REPLAY_MAX_UPLOAD_MB', 20),

    // Total replay storage budget, in megabytes. A size budget rather than a file count, since
    // replay sizes vary a lot with match length. Oldest replays are evicted to stay under it.
    'max_total_mb' => env('REPLAY_MAX_TOTAL_MB', 2000),

    // Must be a private disk - replays are only ever handed out through ReplayController.
    'disk' => env('REPLAY_DISK', 'local'),

    'directory' => 'replays',

    // What each game type's replay files look like, keyed by ladders.game. The file format comes
    // from the game engine, so every ladder of one game (1v1, 2v2, clan) shares it.
    //   extension: stored and downloaded files end in this.
    //   parser:    whether the site can read the file (seals, chat, statistics). That depends on code,
    //              so it only changes with a deploy.
    'formats' => [
        'yr' => ['extension' => 'yrrp', 'parser' => true],
        'ra' => ['extension' => 'rarp', 'parser' => false],
    ],

    // Used for any game type not listed in 'formats'.
    'default_format' => 'yr',

];

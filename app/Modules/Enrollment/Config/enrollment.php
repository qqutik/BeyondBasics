<?php

declare(strict_types=1);

return [
    'pagination' => [
        'per_page' => 20,
        'max_per_page' => 100,
    ],

    'progress' => [
        // A video is completed on its own from this part of its duration: few people watch the credits.
        'completed_percent' => 90,
        // Most that the player may report, seconds. Matters for lessons whose duration is not known.
        'max_watched_sec' => 86400,
    ],
];

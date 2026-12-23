<?php

return [
    // Reject very coarse browser-reported positions; this is not a geofence.
    'max_accuracy_m' => 1000,
    'challenge_seconds' => 180,
    'max_selfie_bytes' => 102400, // 100 KiB
    'max_edge' => 640,
];

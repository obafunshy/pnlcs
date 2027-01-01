<?php

return [
    // Keep customer login off until a staff smoke test has passed.
    'sso_enabled' => env('COWEBPLUS_CPANEL_SSO_ENABLED', false),
    // Client 2 is the rollout pilot; 0 allows all correctly mapped clients.
    'pilot_client_id' => (int) env('COWEBPLUS_CPANEL_SSO_PILOT_CLIENT', 2),
];

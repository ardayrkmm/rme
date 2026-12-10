<?php

return [
    'enabled' => (bool) env('FCM_ENABLED', false),
    'project_id' => env('FCM_PROJECT_ID'),
    'credentials_path' => env('FCM_CREDENTIALS_PATH'),
    'pre_session_hours' => (int) env('FCM_PRE_SESSION_HOURS', 2),
];

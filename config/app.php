<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'env'   => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG'),
    'url'   => rtrim(Env::get('APP_URL', 'http://localhost:8000'), '/'),

    // Разрешённые источники для CORS
    'cors_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', Env::get('FRONTEND_URL', 'http://localhost:3000'))
    ))),

    'session' => [
        'name'     => Env::get('SESSION_NAME', 'HFSESSID'),
        'lifetime' => Env::int('SESSION_LIFETIME', 10080),
        'secure'   => Env::bool('SESSION_SECURE'),
        'samesite' => Env::get('SESSION_SAMESITE', 'Lax'),
        'path'     => BASE_PATH . '/storage/sessions',
    ],

    'rate_limit' => [
        'login_max_attempts'  => Env::int('LOGIN_MAX_ATTEMPTS', 5),
        'login_decay_minutes' => Env::int('LOGIN_DECAY_MINUTES', 15),
        'register_per_hour'   => 10,
    ],

    'gamification' => [
        'xp_per_completion' => 10,
        'xp_perfect_day'    => 25,
    ],

    'uploads' => [
        'avatar_dir'      => BASE_PATH . '/public/uploads/avatars',
        'avatar_url'      => '/uploads/avatars',
        'avatar_max_size' => 2 * 1024 * 1024,
    ],
];

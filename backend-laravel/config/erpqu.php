<?php

declare(strict_types=1);

return [
    'jwt' => [
        'secret' => (string) env('JWT_SECRET', env('INTERNAL_RPC_SHARED_SECRET', '')),
        'expiry_hours' => (int) env('JWT_EXPIRY_HOURS', 24),
    ],

    'rust_engine' => [
        'http_rpc_url' => (string) env('ENGINE_HTTP_RPC_URL', 'http://127.0.0.1:50052'),
        'shared_secret' => (string) env('INTERNAL_RPC_SHARED_SECRET', ''),
        'timeout_seconds' => (int) env('ENGINE_HTTP_RPC_TIMEOUT', 15),
    ],

    'pos_gateway' => [
        'url' => (string) env('POS_GATEWAY_URL', 'http://host.docker.internal:8185'),
        'timeout_seconds' => (int) env('POS_GATEWAY_TIMEOUT', 15),
    ],

    'security' => [
        // In production, dev placeholder secrets are strictly rejected at boot time.
        'allow_dev_secrets' => filter_var(
            env('ERPQU_ALLOW_DEV_SECRETS', env('APP_ENV', 'production') !== 'production'),
            FILTER_VALIDATE_BOOLEAN
        ),
        'login_rate_limit_per_minute' => (int) env('ERPQU_LOGIN_RATE_LIMIT', 10),
    ],

    'db_migrator' => [
        'username' => (string) env('DB_MIGRATE_USER', 'erpqu_migrator'),
        'password' => (string) env('DB_MIGRATE_PASSWORD', 'change_me_migrator_dev_only'),
    ],
];

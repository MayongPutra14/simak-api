<?php
// Centralized environment configuration loader.
// Loads .env, validates required keys, and exposes a read-only config accessor.

declare(strict_types=1);

if (!function_exists('simak_config')) {
    /**
     * Read a raw environment value.
     */
    function simak_env(string $key, string $default = ''): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null || $value === '') {
            return $default;
        }

        return trim((string) $value);
    }

    /**
     * Parse a boolean-like environment value.
     */
    function simak_config_bool(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * Fail fast without exposing secret values.
     */
    function simak_config_error(string $message): void
    {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, '[config] ' . $message . PHP_EOL);
            exit(1);
        }

        http_response_code(500);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status' => 'failed',
            'status_code' => 'Internal Server Error',
            'message' => 'Configuration Error: ' . $message,
        ]);
        exit;
    }

    /**
     * Validate required configuration values.
     */
    function simak_config_validate(array $config): void
    {
        $required = [
            'app.env' => $config['app']['env'],
            'app.url' => $config['app']['url'],
            'cors.origins' => $config['cors']['origins'],
            'jwt.secret' => $config['jwt']['secret'],
            'jwt.issuer' => $config['jwt']['issuer'],
            'jwt.audience' => $config['jwt']['audience'],
            'db.host' => $config['db']['host'],
            'db.port' => $config['db']['port'],
            'db.name' => $config['db']['name'],
            'db.user' => $config['db']['user'],
        ];

        foreach ($required as $key => $value) {
            if ($value === '' || $value === []) {
                simak_config_error('Missing required value: ' . strtoupper(str_replace('.', '_', $key)));
            }
        }

        if (strlen($config['jwt']['secret']) < 32) {
            simak_config_error('JWT_SECRET must be at least 32 characters.');
        }

        if (!in_array($config['app']['env'], ['local', 'development', 'production', 'testing'], true)) {
            simak_config_error('APP_ENV must be one of: local, development, production, testing.');
        }

        if (!in_array($config['cookie']['samesite'], ['Lax', 'Strict', 'None'], true)) {
            simak_config_error('COOKIE_SAMESITE must be one of: Lax, Strict, None.');
        }

        if ($config['cookie']['path'] === '' || $config['cookie']['path'][0] !== '/') {
            simak_config_error('COOKIE_PATH must start with "/".');
        }

        if ($config['cookie']['samesite'] === 'None' && !$config['cookie']['secure']) {
            simak_config_error('COOKIE_SAMESITE=None requires COOKIE_SECURE=true.');
        }

        if ($config['jwt']['access_ttl'] <= 0 || $config['jwt']['refresh_ttl'] <= 0) {
            simak_config_error('ACCESS_TOKEN_TTL and REFRESH_TOKEN_TTL must be positive integers.');
        }
    }

    /**
     * Return the whole config array or a single dotted key (e.g. "db.host").
     */
    function simak_config(?string $key = null, $default = null)
    {
        static $config = null;

        if ($config === null) {
            $config = [
                'app' => [
                    'env' => simak_env('APP_ENV', 'production'),
                    'url' => simak_env('APP_URL'),
                    'debug' => simak_config_bool(simak_env('APP_DEBUG', 'false')),
                ],
                'cors' => [
                    'origins' => array_values(array_filter(array_map(
                        'trim',
                        explode(',', simak_env('FRONTEND_ORIGINS'))
                    ))),
                ],
                'jwt' => [
                    'secret' => simak_env('JWT_SECRET'),
                    'issuer' => simak_env('JWT_ISSUER'),
                    'audience' => simak_env('JWT_AUDIENCE'),
                    'access_ttl' => (int) simak_env('ACCESS_TOKEN_TTL', '900'),
                    'refresh_ttl' => (int) simak_env('REFRESH_TOKEN_TTL', '14400'),
                ],
                'cookie' => [
                    'secure' => simak_config_bool(simak_env('COOKIE_SECURE', 'true')),
                    'samesite' => simak_env('COOKIE_SAMESITE', 'Lax'),
                    'path' => simak_env('COOKIE_PATH', '/'),
                ],
                'auth' => [
                    // Temporary PHPSESSID fallback while frontend migrates (Phases 4-7).
                    'legacy_session_fallback' => simak_config_bool(simak_env('AUTH_LEGACY_SESSION_FALLBACK', 'false')),
                ],
                'db' => [
                    'host' => simak_env('DB_HOST', 'localhost'),
                    'port' => simak_env('DB_PORT', '3306'),
                    'name' => simak_env('DB_NAME'),
                    'user' => simak_env('DB_USER'),
                    'pass' => simak_env('DB_PASS'),
                ],
                'external' => [
                    'ahmad_sanusi_api_key' => simak_env('AHMAD_SANUSI_API_KEY'),
                    'ahmad_sanusi_base_url' => simak_env('AHMAD_SANUSI_BASE_URL', 'https://api.ahmadsanusi.com/v1'),
                ],
            ];

            simak_config_validate($config);
        }

        if ($key === null) {
            return $config;
        }

        $value = $config;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    // Bootstrap: load Composer autoloader and .env once.
    (static function (): void {
        $root = dirname(__DIR__);
        $autoload = $root . '/vendor/autoload.php';

        if (!is_file($autoload)) {
            simak_config_error('Composer dependencies are missing. Run "composer install".');
        }

        require_once $autoload;

        Dotenv\Dotenv::createImmutable($root)->safeLoad();

        // Validate immediately so misconfiguration fails fast.
        simak_config();
    })();
}

<?php
// src/Core/http.php
// Shared CORS, security headers, preflight, and HTTPS bootstrap.

use Simak\Http\HttpSecurity;

require_once __DIR__ . '/../../config/config.php';

// Centralized error handling: log details server-side, never render them in
// responses unless explicitly enabled for local debugging.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

if (in_array(simak_config('app.env'), ['local', 'testing'], true) && simak_config('app.debug')) {
    ini_set('display_errors', '1');
}

if (!isset($httpSecurityProfile) || !is_string($httpSecurityProfile)) {
    $httpSecurityProfile = 'api';
}

HttpSecurity::apply($httpSecurityProfile);

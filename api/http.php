<?php
// api/http.php
// Shared CORS, security headers, preflight, and HTTPS bootstrap.

use Simak\Http\HttpSecurity;

require_once __DIR__ . '/../config/config.php';

if (!isset($httpSecurityProfile) || !is_string($httpSecurityProfile)) {
    $httpSecurityProfile = 'api';
}

HttpSecurity::apply($httpSecurityProfile);

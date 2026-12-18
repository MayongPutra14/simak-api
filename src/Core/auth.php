<?php
// src/Core/auth.php
// Thin compatibility helper that delegates to the centralized auth middleware.

require_once __DIR__ . '/../../config/config.php';

use Simak\Auth\AuthMiddleware;

/**
 * Resolve the authenticated user through the auth middleware.
 * Returns the user shape expected by existing controllers, or null.
 *
 * @return array{id:int,nama_lengkap:string,role:?string,zona:?string}|null
 */
function getAuthenticatedUser(PDO $conn): ?array
{
  $context = (new AuthMiddleware($conn))->authenticate();

  if ($context === null) {
    return null;
  }

  return [
    'id' => $context['userId'],
    'nama_lengkap' => $context['fullName'],
    'role' => $context['role'],
    'zona' => $context['zone'],
  ];
}

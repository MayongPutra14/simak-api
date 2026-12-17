<?php

namespace Simak\Http;

/**
 * Shared validation for event material uploads.
 *
 * Extension, size, and detected MIME type must all match an allowlist.
 */
final class UploadValidator
{
  private const MAX_SIZE_BYTES = 10485760; // 10 MB

  private const MIME_TYPES = [
    'pdf' => ['application/pdf'],
    'doc' => ['application/msword', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'ppt' => ['application/vnd.ms-powerpoint', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
    'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
  ];

  /**
   * Validate an uploaded material file.
   *
   * @param array $file One entry from $_FILES
   * @return array{0:string|null,1:string|null} [extension, error code]
   *         Error code is one of: extension, size, content.
   */
  public static function checkMaterial(array $file): array
  {
    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));

    if (!isset(self::MIME_TYPES[$extension])) {
      return [null, 'extension'];
    }

    if ((int) ($file['size'] ?? 0) > self::MAX_SIZE_BYTES) {
      return [null, 'size'];
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');

    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
      return [null, 'content'];
    }

    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath);

    if (!is_string($mime) || !in_array($mime, self::MIME_TYPES[$extension], true)) {
      return [null, 'content'];
    }

    return [$extension, null];
  }
}

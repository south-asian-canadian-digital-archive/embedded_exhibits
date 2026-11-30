<?php

namespace Drupal\embedded_exhibits;

/**
 * Checks a build directory before it is published.
 *
 * Mirrors scripts/validate.js in the exhibit template.
 */
final class BuildValidator {

  const MANIFEST = 'exhibit.json';
  const SCHEMA = 1;
  const TAG_PATTERN = '/^[a-z][a-z0-9._]*-[a-z0-9._-]*$/';
  const PAGE_PATTERN = '/^(?:[a-z0-9][a-z0-9_-]*(?:\/[a-z0-9][a-z0-9_-]*)*)?$/';
  const RESERVED_TAGS = [
    'annotation-xml', 'color-profile', 'font-face', 'font-face-src',
    'font-face-uri', 'font-face-format', 'font-face-name', 'missing-glyph',
  ];

  /**
   * File types a build may contain. Nothing a web server could execute.
   */
  const ALLOWED_EXTENSIONS = [
    'html', 'css', 'js', 'mjs', 'json', 'map', 'txt', 'xml', 'csv', 'geojson', 'vtt', 'srt', 'pdf',
    'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp',
    'woff', 'woff2', 'ttf', 'otf',
    'mp3', 'm4a', 'ogg', 'oga', 'wav', 'flac', 'mp4', 'm4v', 'webm', 'ogv',
    'glb', 'gltf', 'wasm',
  ];

  /**
   * Files the module rewrites placeholders in.
   */
  const TEXT_EXTENSIONS = ['html', 'css', 'js', 'mjs', 'json', 'map', 'svg', 'xml', 'txt'];

  const MAX_FILES = 20000;

  /**
   * Lists every file under $dir relative to it, or returns errors.
   *
   * @return array{0: string[], 1: string[]}
   *   The relative file paths and the errors found.
   */
  public static function scan(string $dir): array {
    $files = [];
    $errors = [];
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $path => $info) {
      $relative = substr($path, strlen($dir) + 1);
      if ($info->isLink()) {
        $errors[] = "$relative: symbolic links are not allowed";
        continue;
      }
      if ($info->isDir()) {
        continue;
      }
      if (!$info->isFile()) {
        $errors[] = "$relative: not a regular file";
        continue;
      }
      $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
      if (!in_array($extension, self::ALLOWED_EXTENSIONS, TRUE)) {
        $errors[] = "$relative: file type \".$extension\" is not allowed";
      }
      $files[] = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
      if (count($files) > self::MAX_FILES) {
        $errors[] = 'More than ' . self::MAX_FILES . ' files';
        break;
      }
    }
    return [$files, $errors];
  }

  /**
   * Checks the manifest against the files of the build.
   *
   * @param mixed $manifest
   *   The decoded exhibit.json.
   * @param string[] $files
   *   Relative paths from scan().
   *
   * @return string[]
   *   Errors; empty when the manifest is valid.
   */
  public static function validateManifest(mixed $manifest, array $files): array {
    if (!is_array($manifest)) {
      return [self::MANIFEST . ': missing or not valid JSON'];
    }
    $have = array_flip($files);
    $errors = [];
    if (($manifest['schema'] ?? NULL) !== self::SCHEMA) {
      $errors[] = self::MANIFEST . ': schema must be ' . self::SCHEMA;
    }
    $tag = $manifest['tag'] ?? NULL;
    if (!is_string($tag) || !preg_match(self::TAG_PATTERN, $tag) || in_array($tag, self::RESERVED_TAGS, TRUE)) {
      $errors[] = self::MANIFEST . ': tag is not a valid custom element name';
    }
    $entry = $manifest['entry'] ?? NULL;
    if (!is_string($entry) || !isset($have[$entry]) || !preg_match('/\.m?js$/', $entry)) {
      $errors[] = self::MANIFEST . ': entry must be a JavaScript file in the build';
    }
    $global = $manifest['globalCss'] ?? NULL;
    if ($global !== NULL && (!is_string($global) || !isset($have[$global]) || !str_ends_with($global, '.css'))) {
      $errors[] = self::MANIFEST . ': globalCss must be a CSS file in the build';
    }
    $pages = $manifest['pages'] ?? NULL;
    if (!is_array($pages) || !array_is_list($pages)) {
      return [...$errors, self::MANIFEST . ': pages must be a list'];
    }
    $seen = [];
    foreach ($pages as $page) {
      $path = $page['path'] ?? NULL;
      $file = $page['file'] ?? NULL;
      if (!is_string($path) || !preg_match(self::PAGE_PATTERN, $path)) {
        $errors[] = 'A page has an invalid path';
        continue;
      }
      if (isset($seen[$path])) {
        $errors[] = "Page \"$path\" is listed twice";
      }
      $seen[$path] = TRUE;
      if (!is_string($file) || !str_starts_with($file, 'pages/') || !str_ends_with($file, '.html') || !isset($have[$file])) {
        $errors[] = "Page \"$path\": file is missing";
      }
      foreach (['title', 'description'] as $text) {
        if (isset($page[$text]) && !is_string($page[$text])) {
          $errors[] = "Page \"$path\": $text must be text";
        }
      }
    }
    if (!isset($seen[''])) {
      $errors[] = 'The first page (path "") is missing';
    }
    return $errors;
  }

  /**
   * Finds a page in a manifest by path.
   */
  public static function page(array $manifest, string $path): ?array {
    foreach ($manifest['pages'] ?? [] as $page) {
      if (($page['path'] ?? NULL) === $path) {
        return $page;
      }
    }
    return NULL;
  }

}

<?php

namespace Drupal\embedded_exhibits;

/**
 * Helpers for GitHub repository names.
 */
final class Repository {

  /**
   * GitHub account and repository names.
   */
  const PATTERN = '/^([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))\/([A-Za-z0-9._-]{1,100})$/';

  /**
   * Branch names this module accepts.
   */
  const BRANCH_PATTERN = '/^[A-Za-z0-9._\/-]{1,100}$/';

  /**
   * Default branch the build is published to.
   */
  const DEFAULT_BRANCH = 'build';

  /**
   * Turns a GitHub URL or "owner/name" into "owner/name", or NULL.
   */
  public static function normalize(string $input): ?string {
    $value = trim($input);
    $value = preg_replace('#^(?:https?://)?(?:www\.)?github\.com/#i', '', $value);
    $value = preg_replace('#^git@github\.com:#i', '', $value);
    $value = preg_replace('#(?:\.git)?/*$#', '', $value);
    return preg_match(self::PATTERN, $value) && !str_contains($value, '..') ? $value : NULL;
  }

  /**
   * The account part of "owner/name", lowercased.
   */
  public static function owner(string $repository): string {
    return strtolower(explode('/', $repository, 2)[0]);
  }

  /**
   * A filesystem- and state-safe key for one repository and branch.
   */
  public static function key(string $repository, string $branch): string {
    $branch = $branch === '' ? self::DEFAULT_BRANCH : $branch;
    $raw = strtolower($repository) . '@' . $branch;
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(str_replace('/', '--', $repository) . '--' . $branch)), '-');
    // The hash keeps two names that slug the same way apart.
    return substr($slug, 0, 80) . '-' . substr(hash('sha256', $raw), 0, 8);
  }

  /**
   * Whether the configured account list allows a repository.
   *
   * @param string[] $allowed_owners
   */
  public static function isAllowed(string $repository, array $allowed_owners): bool {
    $owner = self::owner($repository);
    foreach ($allowed_owners as $allowed) {
      if (strtolower(trim($allowed)) === $owner) {
        return TRUE;
      }
    }
    return FALSE;
  }

}

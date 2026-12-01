<?php

namespace Drupal\embedded_exhibits;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\State\StateInterface;

/**
 * Which release of each exhibit is live, and the last thing that happened.
 */
class ReleaseStore {

  const RELEASES = 'embedded_exhibits.releases';
  const STATUS = 'embedded_exhibits.status';

  public function __construct(
    protected StateInterface $state,
    protected CacheTagsInvalidatorInterface $invalidator,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * The live release, or NULL.
   *
   * @return array{repository: string, branch: string, sha: string, uri: string, manifest: array, deployed: int}|null
   */
  public function current(string $repository, string $branch): ?array {
    return $this->state->get(self::RELEASES, [])[Repository::key($repository, $branch)] ?? NULL;
  }

  public function setCurrent(string $repository, string $branch, array $release): void {
    $key = Repository::key($repository, $branch);
    $all = $this->state->get(self::RELEASES, []);
    $all[$key] = $release;
    $this->state->set(self::RELEASES, $all);
    $this->invalidator->invalidateTags([self::cacheTag($repository, $branch)]);
  }

  /**
   * Every repository and branch with a release, live or not.
   *
   * @return array<string, array{repository: string, branch: string}>
   */
  public function known(): array {
    $known = [];
    foreach ($this->state->get(self::RELEASES, []) as $key => $release) {
      $known[$key] = ['repository' => $release['repository'], 'branch' => $release['branch']];
    }
    return $known;
  }

  /**
   * Forgets an exhibit's live release and status.
   */
  public function forget(string $repository, string $branch): void {
    $key = Repository::key($repository, $branch);
    foreach ([self::RELEASES, self::STATUS] as $name) {
      $all = $this->state->get($name, []);
      unset($all[$key]);
      $this->state->set($name, $all);
    }
    $this->invalidator->invalidateTags([self::cacheTag($repository, $branch)]);
  }

  /**
   * Records the outcome of the last deploy or setup for the admin page.
   */
  public function setStatus(string $repository, string $branch, string $what, bool $ok, string $message): void {
    $key = Repository::key($repository, $branch);
    $all = $this->state->get(self::STATUS, []);
    $all[$key][$what] = ['ok' => $ok, 'message' => $message, 'time' => time()];
    $this->state->set(self::STATUS, $all);
  }

  public function status(string $repository, string $branch): array {
    return $this->state->get(self::STATUS, [])[Repository::key($repository, $branch)] ?? [];
  }

  /**
   * Root-relative URL of a file inside the live release.
   */
  public function url(array $release, string $path): string {
    return $this->fileUrlGenerator->generateString($release['uri'] . '/' . $path);
  }

  /**
   * Reads a file of the live release.
   */
  public function read(array $release, string $path): ?string {
    $text = @file_get_contents($release['uri'] . '/' . $path);
    return $text === FALSE ? NULL : $text;
  }

  public static function cacheTag(string $repository, string $branch): string {
    return 'embedded_exhibit:' . Repository::key($repository, $branch);
  }

}

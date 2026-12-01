<?php

namespace Drupal\embedded_exhibits;

use Drupal\Core\Archiver\ArchiveTar;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Psr\Log\LoggerInterface;

/**
 * Downloads, checks and publishes one build of an exhibit.
 *
 * Each release goes to public://embedded_exhibits/<key>/<commit>/, so the
 * web server serves its files directly and every URL changes with the commit.
 * The switch to a new release is a single state write.
 */
class Deployer {

  /**
   * Placeholder the exhibit template builds asset URLs with.
   */
  const ASSET_BASE_PLACEHOLDER = '/__EXHIBIT_ASSET_BASE__/';

  const ROOT = 'public://embedded_exhibits';

  public function __construct(
    protected GitHubClient $github,
    protected ReleaseStore $releases,
    protected FileSystemInterface $fileSystem,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Publishes the latest commit of a branch, or a given commit.
   *
   * @param string $repository
   *   "owner/name".
   * @param string $branch
   *   The build branch.
   * @param string|null $sha
   *   The commit to publish; NULL for the head of the branch.
   * @param string|null $source_dir
   *   Publish a local build directory instead of downloading (development).
   * @param bool $force
   *   Publish even when the commit is already live.
   *
   * @return string
   *   'deployed' or 'unchanged'.
   */
  public function deploy(string $repository, string $branch, ?string $sha = NULL, ?string $source_dir = NULL, bool $force = FALSE): string {
    $config = $this->configFactory->get('embedded_exhibits.settings');
    if (!Repository::isAllowed($repository, $config->get('allowed_owners') ?? [])) {
      throw new DeployException("$repository is not from a GitHub account allowed in the Embedded exhibits settings.");
    }
    $branch = $branch === '' ? Repository::DEFAULT_BRANCH : $branch;
    if ($source_dir === NULL) {
      $sha ??= $this->github->branchHead($repository, $branch);
    }
    else {
      $sha ??= 'local-' . date('YmdHis');
    }
    if (!preg_match('/^[a-z0-9-]{1,64}$/', $sha)) {
      throw new DeployException('Invalid commit id.');
    }
    $current = $this->releases->current($repository, $branch);
    if (!$force && $current && $current['sha'] === $sha && is_dir($current['uri'])) {
      return 'unchanged';
    }

    $max_bytes = max(1, (int) $config->get('max_size_mb')) * 1024 * 1024;
    $base_uri = self::ROOT . '/' . Repository::key($repository, $branch);
    $staging_uri = $base_uri . '/.staging-' . bin2hex(random_bytes(4));
    $this->prepare($base_uri);
    $this->prepare($staging_uri);
    $staging = $this->fileSystem->realpath($staging_uri);

    try {
      if ($source_dir !== NULL) {
        $root = $this->copyLocal($source_dir, $staging . '/build');
      }
      else {
        $tarball = $this->fileSystem->realpath($this->fileSystem->tempnam('temporary://', 'exhibit'));
        try {
          $this->github->downloadTarball($repository, $sha, $tarball, $max_bytes);
          $root = $this->unpack($tarball, $staging, $max_bytes);
        }
        finally {
          @unlink($tarball);
        }
      }

      [$files, $errors] = BuildValidator::scan($root);
      $manifest = json_decode((string) @file_get_contents($root . '/' . BuildValidator::MANIFEST), TRUE);
      $errors = array_merge($errors, BuildValidator::validateManifest($manifest, $files));
      if ($errors) {
        throw new DeployException('The build was rejected: ' . implode('; ', array_slice($errors, 0, 10)));
      }

      $release_uri = "$base_uri/$sha";
      $asset_base = rtrim($this->fileUrlGenerator->generateString($release_uri), '/') . '/';
      foreach ($files as $file) {
        if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), BuildValidator::TEXT_EXTENSIONS, TRUE)) {
          $text = file_get_contents("$root/$file");
          if (str_contains($text, self::ASSET_BASE_PLACEHOLDER)) {
            file_put_contents("$root/$file", str_replace(self::ASSET_BASE_PLACEHOLDER, $asset_base, $text));
          }
        }
      }

      if ($this->fileSystem->realpath($release_uri)) {
        $this->fileSystem->deleteRecursive($release_uri);
      }
      if (!rename($root, $this->fileSystem->realpath($base_uri) . '/' . $sha)) {
        throw new DeployException('Could not move the release into place.');
      }
    }
    finally {
      $this->fileSystem->deleteRecursive($staging_uri);
    }

    $this->releases->setCurrent($repository, $branch, [
      'repository' => $repository,
      'branch' => $branch,
      'sha' => $sha,
      'uri' => $release_uri,
      'manifest' => $manifest,
      'deployed' => time(),
    ]);
    $this->prune($base_uri, $sha, max(1, (int) $config->get('keep_releases')));
    $this->logger->notice('Published @repo@@branch at @sha.', ['@repo' => $repository, '@branch' => $branch, '@sha' => substr($sha, 0, 12)]);
    return 'deployed';
  }

  /**
   * The releases kept on disk for an exhibit, newest first.
   *
   * @return array<int, array{sha: string, time: int, live: bool}>
   */
  public function kept(string $repository, string $branch): array {
    $base = $this->fileSystem->realpath(self::ROOT . '/' . Repository::key($repository, $branch));
    $live = $this->releases->current($repository, $branch)['sha'] ?? NULL;
    $kept = [];
    foreach ($base ? (glob($base . '/*', GLOB_ONLYDIR) ?: []) : [] as $dir) {
      $sha = basename($dir);
      if (preg_match('/^[a-z0-9-]{1,64}$/', $sha) && is_file($dir . '/' . BuildValidator::MANIFEST)) {
        $kept[] = ['sha' => $sha, 'time' => (int) filemtime($dir), 'live' => $sha === $live];
      }
    }
    usort($kept, fn($a, $b) => $b['time'] <=> $a['time']);
    return $kept;
  }

  /**
   * Makes a release that is kept on disk the live one.
   *
   * Nothing is downloaded. The next push to the build branch publishes its
   * head again.
   */
  public function activate(string $repository, string $branch, string $sha): void {
    if (!preg_match('/^[a-z0-9-]{1,64}$/', $sha)) {
      throw new DeployException('Invalid commit id.');
    }
    $release_uri = self::ROOT . '/' . Repository::key($repository, $branch) . '/' . $sha;
    $dir = $this->fileSystem->realpath($release_uri);
    if (!$dir || !is_dir($dir)) {
      throw new DeployException("Release $sha of $repository@$branch is not kept on disk.");
    }
    [$files, $errors] = BuildValidator::scan($dir);
    $manifest = json_decode((string) @file_get_contents($dir . '/' . BuildValidator::MANIFEST), TRUE);
    $errors = array_merge($errors, BuildValidator::validateManifest($manifest, $files));
    if ($errors) {
      throw new DeployException('The kept release is not valid: ' . implode('; ', array_slice($errors, 0, 10)));
    }
    $this->releases->setCurrent($repository, $branch, [
      'repository' => $repository,
      'branch' => $branch,
      'sha' => $sha,
      'uri' => $release_uri,
      'manifest' => $manifest,
      'deployed' => time(),
    ]);
    $this->logger->notice('Switched @repo@@branch to the kept release @sha.', ['@repo' => $repository, '@branch' => $branch, '@sha' => substr($sha, 0, 12)]);
  }

  /**
   * Goes back to the kept release before the live one, or to a given one.
   *
   * @return string
   *   The commit that is now live.
   */
  public function rollback(string $repository, string $branch, ?string $sha = NULL): string {
    if ($sha === NULL) {
      $kept = $this->kept($repository, $branch);
      $live = array_search(TRUE, array_column($kept, 'live'), TRUE);
      $previous = $live === FALSE ? NULL : ($kept[$live + 1] ?? NULL);
      if (!$previous) {
        throw new DeployException("No older release of $repository@$branch is kept on disk.");
      }
      $sha = $previous['sha'];
    }
    $this->activate($repository, $branch, $sha);
    return $sha;
  }

  /**
   * Deletes every kept release of an exhibit and forgets it.
   */
  public function purge(string $repository, string $branch): void {
    $base_uri = self::ROOT . '/' . Repository::key($repository, $branch);
    if ($this->fileSystem->realpath($base_uri)) {
      $this->fileSystem->deleteRecursive($base_uri);
    }
    $this->releases->forget($repository, $branch);
    $this->logger->notice('Deleted the releases of @repo@@branch.', ['@repo' => $repository, '@branch' => $branch]);
  }

  /**
   * Unpacks a GitHub tarball and returns the directory holding the build.
   */
  protected function unpack(string $tarball, string $staging, int $max_bytes): string {
    $tar = new ArchiveTar($tarball, 'gz');
    $entries = $tar->listContent();
    if (!is_array($entries) || !$entries) {
      throw new DeployException('The download is not a readable tar.gz archive.');
    }
    // Refuse links and special files before anything is written: a link
    // extracted first could redirect a later entry outside the directory.
    $total = 0;
    foreach ($entries as $entry) {
      $type = (string) ($entry['typeflag'] ?? '');
      if (!in_array($type, ['', '0', "\0", '5', 'g'], TRUE)) {
        throw new DeployException('The build contains links or special files.');
      }
      $name = (string) ($entry['filename'] ?? '');
      if ($name === '' || str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name)) {
        throw new DeployException('The build contains an unsafe path.');
      }
      $total += (int) ($entry['size'] ?? 0);
    }
    if ($total > $max_bytes) {
      throw new DeployException('The unpacked build is larger than the configured limit.');
    }
    if (!$tar->extract($staging)) {
      throw new DeployException('Could not unpack the build.');
    }
    // GitHub wraps the files in one directory named owner-repo-sha.
    $dirs = glob($staging . '/*', GLOB_ONLYDIR) ?: [];
    if (count($dirs) !== 1) {
      throw new DeployException('Unexpected archive layout.');
    }
    return $dirs[0];
  }

  /**
   * Copies a local build directory (development only).
   */
  protected function copyLocal(string $source, string $target): string {
    $source = realpath($source);
    if ($source === FALSE || !is_dir($source)) {
      throw new DeployException('The source directory does not exist.');
    }
    mkdir($target, 0775, TRUE);
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $path => $info) {
      $dest = $target . substr($path, strlen($source));
      if ($info->isLink()) {
        throw new DeployException('The build contains links.');
      }
      $info->isDir() ? mkdir($dest, 0775, TRUE) : copy($path, $dest);
    }
    return $target;
  }

  /**
   * Deletes old releases, keeping the live one and the newest others.
   */
  protected function prune(string $base_uri, string $current, int $keep): void {
    $base = $this->fileSystem->realpath($base_uri);
    $dirs = [];
    foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
      $name = basename($dir);
      if ($name !== $current) {
        $dirs[$name] = filemtime($dir);
      }
    }
    arsort($dirs);
    foreach (array_slice(array_keys($dirs), $keep - 1) as $name) {
      $this->fileSystem->deleteRecursive("$base_uri/$name");
    }
  }

  protected function prepare(string $uri): void {
    if (!$this->fileSystem->prepareDirectory($uri, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new DeployException("Cannot write to $uri.");
    }
  }

}

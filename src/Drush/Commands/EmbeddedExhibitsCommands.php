<?php

namespace Drupal\embedded_exhibits\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\embedded_exhibits\Deployer;
use Drupal\embedded_exhibits\EventSubscriber\QueueRunner;
use Drupal\embedded_exhibits\ExhibitUsage;
use Drupal\embedded_exhibits\Provisioner;
use Drupal\embedded_exhibits\ReleaseStore;
use Drupal\embedded_exhibits\Repository;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands for Embedded Exhibits.
 */
final class EmbeddedExhibitsCommands extends DrushCommands {

  public function __construct(
    protected Deployer $deployer,
    protected Provisioner $provisioner,
    protected ReleaseStore $releases,
    protected ExhibitUsage $usage,
    protected QueueRunner $queueRunner,
  ) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('embedded_exhibits.deployer'),
      $container->get('embedded_exhibits.provisioner'),
      $container->get('embedded_exhibits.releases'),
      $container->get('embedded_exhibits.usage'),
      $container->get('embedded_exhibits.queue_runner'),
    );
  }

  /**
   * Publish the latest build of an exhibit repository.
   */
  #[CLI\Command(name: 'embedded-exhibits:deploy', aliases: ['exd'])]
  #[CLI\Argument(name: 'repository', description: 'owner/name or GitHub URL.')]
  #[CLI\Option(name: 'branch', description: 'Build branch.')]
  #[CLI\Option(name: 'sha', description: 'A specific commit instead of the head of the branch.')]
  #[CLI\Option(name: 'from', description: 'Publish a local build directory instead (development).')]
  #[CLI\Option(name: 'force', description: 'Publish even if the commit is already live.')]
  #[CLI\Usage(name: 'drush exd my-org/my-exhibit', description: 'Publish the head of the build branch.')]
  public function deploy(string $repository, array $options = ['branch' => Repository::DEFAULT_BRANCH, 'sha' => NULL, 'from' => NULL, 'force' => FALSE]): void {
    $repository = $this->repository($repository);
    $result = $this->deployer->deploy($repository, $options['branch'], $options['sha'] ?: NULL, $options['from'] ?: NULL, (bool) $options['force']);
    $release = $this->releases->current($repository, $options['branch']);
    $this->releases->setStatus($repository, $options['branch'], 'deploy', TRUE, $result . ' ' . substr($release['sha'] ?? '', 0, 12));
    $this->logger()->success(dt('@result: @repo@@branch is at @sha.', ['@result' => ucfirst($result), '@repo' => $repository, '@branch' => $options['branch'], '@sha' => $release['sha'] ?? '?']));
  }

  /**
   * Create or update the webhook on GitHub.
   */
  #[CLI\Command(name: 'embedded-exhibits:provision', aliases: ['exp'])]
  #[CLI\Argument(name: 'repository', description: 'owner/name or GitHub URL.')]
  #[CLI\Option(name: 'branch', description: 'Build branch.')]
  public function provision(string $repository, array $options = ['branch' => Repository::DEFAULT_BRANCH]): void {
    $repository = $this->repository($repository);
    $done = $this->provisioner->provision($repository, $options['branch']);
    $this->releases->setStatus($repository, $options['branch'], 'provision', TRUE, implode(', ', $done));
    $this->logger()->success(dt('@repo: @done.', ['@repo' => $repository, '@done' => implode(', ', $done)]));
  }

  /**
   * List the releases of an exhibit that are kept on disk.
   */
  #[CLI\Command(name: 'embedded-exhibits:releases', aliases: ['exr'])]
  #[CLI\Argument(name: 'repository', description: 'owner/name or GitHub URL.')]
  #[CLI\Option(name: 'branch', description: 'Build branch.')]
  #[CLI\FieldLabels(labels: ['sha' => 'Commit', 'kept' => 'Kept since', 'live' => 'Live'])]
  public function releasesList(string $repository, array $options = ['branch' => Repository::DEFAULT_BRANCH, 'format' => 'table']): RowsOfFields {
    $rows = [];
    foreach ($this->deployer->kept($this->repository($repository), $options['branch']) as $release) {
      $rows[] = ['sha' => $release['sha'], 'kept' => date('Y-m-d H:i', $release['time']), 'live' => $release['live'] ? 'yes' : ''];
    }
    return new RowsOfFields($rows);
  }

  /**
   * Show an older release that is kept on disk.
   */
  #[CLI\Command(name: 'embedded-exhibits:rollback', aliases: ['exrb'])]
  #[CLI\Argument(name: 'repository', description: 'owner/name or GitHub URL.')]
  #[CLI\Option(name: 'branch', description: 'Build branch.')]
  #[CLI\Option(name: 'to', description: 'The commit to show; default: the release before the live one.')]
  #[CLI\Usage(name: 'drush exrb my-org/my-exhibit', description: 'Go back one release.')]
  public function rollback(string $repository, array $options = ['branch' => Repository::DEFAULT_BRANCH, 'to' => NULL]): void {
    $repository = $this->repository($repository);
    $sha = $this->deployer->rollback($repository, $options['branch'], $options['to'] ?: NULL);
    $this->releases->setStatus($repository, $options['branch'], 'deploy', TRUE, 'switched to kept release ' . substr($sha, 0, 12));
    $this->logger()->success(dt('@repo@@branch now shows @sha. The next push to the build branch publishes the newest build again.', ['@repo' => $repository, '@branch' => $options['branch'], '@sha' => $sha]));
  }

  /**
   * Delete the kept releases of an exhibit no content uses any more.
   */
  #[CLI\Command(name: 'embedded-exhibits:purge')]
  #[CLI\Argument(name: 'repository', description: 'owner/name or GitHub URL.')]
  #[CLI\Option(name: 'branch', description: 'Build branch.')]
  public function purge(string $repository, array $options = ['branch' => Repository::DEFAULT_BRANCH]): void {
    $repository = $this->repository($repository);
    if ($this->usage->isUsed($repository, $options['branch'])) {
      throw new \RuntimeException("$repository@{$options['branch']} is still shown on the site. Remove it from the content first.");
    }
    $this->deployer->purge($repository, $options['branch']);
    $this->logger()->success(dt('Deleted the releases of @repo@@branch.', ['@repo' => $repository, '@branch' => $options['branch']]));
  }

  /**
   * Run queued deploys now.
   */
  #[CLI\Command(name: 'embedded-exhibits:run-queue')]
  public function runQueue(): void {
    $this->logger()->success(dt('Processed @n item(s).', ['@n' => $this->queueRunner->run(600)]));
  }

  /**
   * List the exhibits in use and what is live.
   */
  #[CLI\Command(name: 'embedded-exhibits:status', aliases: ['exs'])]
  #[CLI\FieldLabels(labels: ['repository' => 'Repository', 'shown_on' => 'Shown on', 'live' => 'Live', 'deploy' => 'Last deploy', 'provision' => 'Last setup'])]
  public function status(array $options = ['format' => 'table']): RowsOfFields {
    $rows = [];
    foreach ($this->usage->tracked() as $tracked) {
      $release = $this->releases->current($tracked['repository'], $tracked['branch']);
      $status = $this->releases->status($tracked['repository'], $tracked['branch']);
      $rows[] = [
        'repository' => $tracked['repository'] . '@' . $tracked['branch'],
        'shown_on' => implode(', ', array_map(fn($e) => $e->toUrl()->toString(), $tracked['entities'])),
        'live' => $release ? substr($release['sha'], 0, 12) : '-',
        'deploy' => isset($status['deploy']) ? ($status['deploy']['ok'] ? 'ok: ' : 'FAILED: ') . $status['deploy']['message'] : '',
        'provision' => isset($status['provision']) ? ($status['provision']['ok'] ? 'ok: ' : 'FAILED: ') . $status['provision']['message'] : '',
      ];
    }
    foreach (array_diff_key($this->releases->known(), $this->usage->tracked()) as $item) {
      $release = $this->releases->current($item['repository'], $item['branch']);
      $status = $this->releases->status($item['repository'], $item['branch']);
      $rows[] = [
        'repository' => $item['repository'] . '@' . $item['branch'],
        'shown_on' => '(unlinked)',
        'live' => $release ? substr($release['sha'], 0, 12) : '-',
        'deploy' => '',
        'provision' => isset($status['unlink']) ? ($status['unlink']['ok'] ? 'ok: ' : 'FAILED: ') . $status['unlink']['message'] : '',
      ];
    }
    return new RowsOfFields($rows);
  }

  protected function repository(string $input): string {
    $repository = Repository::normalize($input);
    if ($repository === NULL) {
      throw new \InvalidArgumentException("Not a GitHub repository: $input");
    }
    return $repository;
  }

}

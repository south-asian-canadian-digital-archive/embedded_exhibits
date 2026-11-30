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
   * Create or update the webhook and branch ruleset on GitHub.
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

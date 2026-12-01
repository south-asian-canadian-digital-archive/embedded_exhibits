<?php

namespace Drupal\embedded_exhibits\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\embedded_exhibits\Deployer;
use Drupal\embedded_exhibits\ExhibitUsage;
use Drupal\embedded_exhibits\Provisioner;
use Drupal\embedded_exhibits\ReleaseStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Deploys exhibits and sets up their repositories.
 *
 * Errors are recorded for the settings page, not thrown: a broken build must
 * not keep coming back on every cron run.
 */
#[QueueWorker(
  id: 'embedded_exhibits',
  title: new TranslatableMarkup('Embedded exhibits deploys'),
  cron: ['time' => 120],
)]
class ExhibitQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected Deployer $deployer,
    protected Provisioner $provisioner,
    protected ReleaseStore $releases,
    protected LoggerInterface $logger,
    protected ExhibitUsage $usage,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('embedded_exhibits.deployer'),
      $container->get('embedded_exhibits.provisioner'),
      $container->get('embedded_exhibits.releases'),
      $container->get('logger.channel.embedded_exhibits'),
      $container->get('embedded_exhibits.usage'),
    );
  }

  public function processItem($data) {
    $repository = (string) ($data['repository'] ?? '');
    $branch = (string) ($data['branch'] ?? '');
    $op = (string) ($data['op'] ?? 'deploy');
    try {
      if ($op === 'provision') {
        $message = implode(', ', $this->provisioner->provision($repository, $branch));
      }
      elseif ($op === 'unlink') {
        // Content may point at it again by the time this runs.
        if ($this->usage->isUsed($repository, $branch)) {
          return;
        }
        // The releases stay on disk so the exhibit can be linked again or
        // rolled back; "Delete releases" on the settings page removes them.
        $message = $this->usage->isRepositoryUsed($repository)
          ? 'unlinked; webhook kept for the other branch in use'
          : 'unlinked; ' . implode(', ', $this->provisioner->unprovision($repository));
      }
      else {
        // Always the head of the branch, so out-of-order pushes cannot roll
        // the exhibit back.
        $result = $this->deployer->deploy($repository, $branch);
        $release = $this->releases->current($repository, $branch);
        $message = $result . ' ' . substr($release['sha'] ?? '', 0, 12);
      }
      $this->releases->setStatus($repository, $branch, $op, TRUE, $message);
    }
    catch (\Throwable $e) {
      $this->releases->setStatus($repository, $branch, $op, FALSE, $e->getMessage());
      $this->logger->error('@op of @repo@@branch failed: @message', [
        '@op' => $op,
        '@repo' => $repository,
        '@branch' => $branch,
        '@message' => $e->getMessage(),
      ]);
    }
  }

}

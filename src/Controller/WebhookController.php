<?php

namespace Drupal\embedded_exhibits\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\embedded_exhibits\EventSubscriber\QueueRunner;
use Drupal\embedded_exhibits\ExhibitUsage;
use Drupal\embedded_exhibits\Repository;
use Drupal\embedded_exhibits\Secrets;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Receives GitHub push events and queues a deploy.
 */
class WebhookController implements ContainerInjectionInterface {

  const MAX_BODY = 5 * 1024 * 1024;

  public function __construct(
    protected Secrets $secrets,
    protected ExhibitUsage $usage,
    protected QueueFactory $queueFactory,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('embedded_exhibits.secrets'),
      $container->get('embedded_exhibits.usage'),
      $container->get('queue'),
      $container->get('config.factory'),
    );
  }

  /**
   * Whether a body was signed with the secret (X-Hub-Signature-256).
   */
  public static function isValidSignature(string $body, string $header, string $secret): bool {
    return $secret !== '' && hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $header);
  }

  public function receive(Request $request): JsonResponse {
    $secret = $this->secrets->webhookSecret();
    if ($secret === NULL) {
      return new JsonResponse(['error' => 'Webhook secret not configured.'], 503);
    }
    $body = $request->getContent();
    if (strlen($body) > self::MAX_BODY) {
      return new JsonResponse(['error' => 'Payload too large.'], 413);
    }
    if (!self::isValidSignature($body, (string) $request->headers->get('X-Hub-Signature-256', ''), $secret)) {
      return new JsonResponse(['error' => 'Bad signature.'], 403);
    }

    $event = (string) $request->headers->get('X-GitHub-Event', '');
    if ($event === 'ping') {
      return new JsonResponse(['ok' => TRUE, 'message' => 'pong']);
    }
    if ($event !== 'push') {
      return new JsonResponse(['ok' => TRUE, 'message' => "Ignored $event event."], 202);
    }

    $payload = json_decode($body, TRUE);
    $repository = Repository::normalize((string) ($payload['repository']['full_name'] ?? ''));
    $ref = (string) ($payload['ref'] ?? '');
    if (!$repository || !str_starts_with($ref, 'refs/heads/')) {
      return new JsonResponse(['ok' => TRUE, 'message' => 'Not a branch push.'], 202);
    }
    $branch = substr($ref, strlen('refs/heads/'));
    if (!empty($payload['deleted'])) {
      return new JsonResponse(['ok' => TRUE, 'message' => 'Branch deleted; nothing to deploy.'], 202);
    }
    if (!Repository::isAllowed($repository, $this->configFactory->get('embedded_exhibits.settings')->get('allowed_owners') ?? [])) {
      return new JsonResponse(['error' => 'Repository not allowed.'], 403);
    }
    if (!$this->usage->isUsed($repository, $branch)) {
      return new JsonResponse(['ok' => TRUE, 'message' => "No exhibit uses $repository@$branch."], 202);
    }

    $this->queueFactory->get(QueueRunner::QUEUE)->createItem(['op' => 'deploy', 'repository' => $repository, 'branch' => $branch]);
    QueueRunner::requestRun();
    return new JsonResponse(['ok' => TRUE, 'message' => "Deploy of $repository@$branch queued."], 202);
  }

}

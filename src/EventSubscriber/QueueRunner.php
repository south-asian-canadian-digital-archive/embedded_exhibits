<?php

namespace Drupal\embedded_exhibits\EventSubscriber;

use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Runs queued deploys after the response is sent, instead of waiting for cron.
 */
class QueueRunner implements EventSubscriberInterface {

  const QUEUE = 'embedded_exhibits';

  protected static bool $requested = FALSE;

  public function __construct(
    protected QueueFactory $queueFactory,
    protected QueueWorkerManagerInterface $workerManager,
    protected LoggerInterface $logger,
    protected LockBackendInterface $lock,
  ) {}

  /**
   * Asks for the queue to be run when this request ends.
   */
  public static function requestRun(): void {
    static::$requested = TRUE;
  }

  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', -100]];
  }

  public function onTerminate(): void {
    if (static::$requested) {
      static::$requested = FALSE;
      $this->run(240);
    }
  }

  /**
   * Processes queued items for up to $seconds. One runner at a time.
   *
   * @return int
   *   Items processed.
   */
  public function run(int $seconds): int {
    if (!$this->lock->acquire('embedded_exhibits_queue', $seconds + 60)) {
      return 0;
    }
    @set_time_limit($seconds + 60);
    $queue = $this->queueFactory->get(self::QUEUE);
    $worker = $this->workerManager->createInstance(self::QUEUE);
    $end = time() + $seconds;
    $count = 0;
    try {
      while (time() < $end && ($item = $queue->claimItem($seconds + 60))) {
        try {
          $worker->processItem($item->data);
        }
        catch (\Throwable $e) {
          $this->logger->error('Queue item failed: @message', ['@message' => $e->getMessage()]);
        }
        $queue->deleteItem($item);
        $count++;
      }
    }
    finally {
      $this->lock->release('embedded_exhibits_queue');
    }
    return $count;
  }

}

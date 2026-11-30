<?php

namespace Drupal\embedded_exhibits\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\embedded_exhibits\BuildValidator;
use Drupal\embedded_exhibits\ExhibitUsage;
use Drupal\embedded_exhibits\ReleaseStore;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pages after the first one of a node's exhibit.
 *
 * Renders the node as usual; the field formatter picks the page from the
 * route.
 */
class ExhibitPageController extends ControllerBase {

  public function __construct(protected ReleaseStore $releases) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('embedded_exhibits.releases'));
  }

  public function view(NodeInterface $node, string $page): array {
    $this->page($node, $page);
    return $this->entityTypeManager()->getViewBuilder('node')->view($node, 'full');
  }

  public function title(NodeInterface $node, string $page): string {
    $found = $this->page($node, $page);
    return (string) ($found['title'] ?? $node->label());
  }

  /**
   * The manifest entry for a page, or a 404.
   */
  protected function page(NodeInterface $node, string $page): array {
    $item = ExhibitUsage::firstItem($node);
    $release = $item ? $this->releases->current($item['repository'], $item['branch']) : NULL;
    $found = $release ? BuildValidator::page($release['manifest'], $page) : NULL;
    if (!$found || $page === '') {
      throw new NotFoundHttpException();
    }
    return $found;
  }

}

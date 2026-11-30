<?php

namespace Drupal\embedded_exhibits\PathProcessor;

use Drupal\Core\PathProcessor\InboundPathProcessorInterface;
use Drupal\Core\PathProcessor\OutboundPathProcessorInterface;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\embedded_exhibits\ExhibitUsage;
use Drupal\path_alias\AliasManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Maps <node alias>/<page> to /node/{nid}/exhibit/{page} and back.
 *
 * So an exhibit at /exhibits/my-exhibit has its second page at
 * /exhibits/my-exhibit/chapter-1, and Drupal generates that URL too (which
 * keeps modules that redirect to the canonical URL from bouncing visitors to
 * /node/{nid}/exhibit/{page}).
 */
class ExhibitPathProcessor implements InboundPathProcessorInterface, OutboundPathProcessorInterface {

  public function __construct(
    protected ExhibitUsage $usage,
    protected AliasManagerInterface $aliasManager,
  ) {}

  public function processInbound($path, Request $request) {
    if ($path === '/' || str_starts_with($path, '/node/') || str_starts_with($path, '/admin/')) {
      return $path;
    }
    $map = $this->usage->basePaths();
    if (!$map) {
      return $path;
    }
    $segments = explode('/', trim($path, '/'));
    for ($i = count($segments) - 1; $i >= 1; $i--) {
      $prefix = strtolower('/' . implode('/', array_slice($segments, 0, $i)));
      if (isset($map[$prefix])) {
        return '/node/' . $map[$prefix] . '/exhibit/' . implode('/', array_slice($segments, $i));
      }
    }
    return $path;
  }

  public function processOutbound($path, &$options = [], ?Request $request = NULL, ?BubbleableMetadata $bubbleable_metadata = NULL) {
    if (empty($options['alias']) && preg_match('#^/node/(\d+)/exhibit/(.+)$#', $path, $m)) {
      $langcode = isset($options['language']) ? $options['language']->getId() : NULL;
      $alias = $this->aliasManager->getAliasByPath('/node/' . $m[1], $langcode);
      if ($alias !== '/node/' . $m[1]) {
        $bubbleable_metadata?->addCacheTags(['node:' . $m[1]]);
        return rtrim($alias, '/') . '/' . $m[2];
      }
    }
    return $path;
  }

}

<?php

namespace Drupal\embedded_exhibits;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\path_alias\AliasManagerInterface;

/**
 * Finds the entities that show an exhibit.
 */
class ExhibitUsage {

  const CACHE_ID = 'embedded_exhibits:base_paths';

  /**
   * Per-request copy of the base path map.
   */
  protected ?array $basePaths = NULL;

  public function __construct(
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AliasManagerInterface $aliasManager,
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Exhibit fields per entity type.
   *
   * @return array<string, string[]>
   */
  public function fields(): array {
    $fields = [];
    foreach ($this->entityFieldManager->getFieldMapByFieldType('embedded_exhibit') as $entity_type => $map) {
      $fields[$entity_type] = array_keys($map);
    }
    return $fields;
  }

  /**
   * Whether any entity shows this repository and branch.
   */
  public function isUsed(string $repository, string $branch): bool {
    foreach ($this->fields() as $entity_type => $names) {
      foreach ($names as $name) {
        $ids = $this->entityTypeManager->getStorage($entity_type)->getQuery()
          ->accessCheck(FALSE)
          ->condition("$name.repository", $repository)
          ->condition("$name.branch", $branch)
          ->range(0, 1)
          ->execute();
        if ($ids) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Whether any entity shows this repository, on any branch.
   */
  public function isRepositoryUsed(string $repository): bool {
    foreach ($this->fields() as $entity_type => $names) {
      foreach ($names as $name) {
        $ids = $this->entityTypeManager->getStorage($entity_type)->getQuery()
          ->accessCheck(FALSE)
          ->condition("$name.repository", $repository)
          ->range(0, 1)
          ->execute();
        if ($ids) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Every repository and branch in use, with the entities showing it.
   *
   * @return array<string, array{repository: string, branch: string, entities: \Drupal\Core\Entity\EntityInterface[]}>
   */
  public function tracked(): array {
    $tracked = [];
    foreach ($this->fields() as $entity_type => $names) {
      $storage = $this->entityTypeManager->getStorage($entity_type);
      foreach ($names as $name) {
        $ids = $storage->getQuery()->accessCheck(FALSE)->exists("$name.repository")->execute();
        foreach ($storage->loadMultiple($ids) as $entity) {
          foreach ($entity->get($name) as $item) {
            $key = Repository::key((string) $item->repository, (string) $item->branch);
            $tracked[$key] ??= ['repository' => (string) $item->repository, 'branch' => (string) $item->branch, 'entities' => []];
            $tracked[$key]['entities'][] = $entity;
          }
        }
      }
    }
    return $tracked;
  }

  /**
   * The first exhibit an entity shows, or NULL.
   *
   * @return array{repository: string, branch: string}|null
   */
  public static function firstItem(FieldableEntityInterface $entity): ?array {
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() === 'embedded_exhibit' && !$entity->get($name)->isEmpty()) {
        $item = $entity->get($name)->first();
        return ['repository' => (string) $item->repository, 'branch' => (string) $item->branch];
      }
    }
    return NULL;
  }

  /**
   * URL aliases of nodes that show an exhibit, mapped to their node IDs.
   *
   * @return array<string, int>
   */
  public function basePaths(): array {
    if ($this->basePaths !== NULL) {
      return $this->basePaths;
    }
    if ($cached = $this->cache->get(self::CACHE_ID)) {
      return $this->basePaths = $cached->data;
    }
    $map = [];
    foreach ($this->fields()['node'] ?? [] as $name) {
      $ids = $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(FALSE)->exists("$name.repository")->execute();
      foreach ($ids as $id) {
        $alias = $this->aliasManager->getAliasByPath("/node/$id");
        if ($alias !== "/node/$id") {
          $map[strtolower(rtrim($alias, '/'))] = (int) $id;
        }
      }
    }
    $this->cache->set(self::CACHE_ID, $map, CacheBackendInterface::CACHE_PERMANENT, ['node_list', 'path_alias_list']);
    return $this->basePaths = $map;
  }

  public function resetCache(): void {
    $this->basePaths = NULL;
    $this->cache->delete(self::CACHE_ID);
  }

}

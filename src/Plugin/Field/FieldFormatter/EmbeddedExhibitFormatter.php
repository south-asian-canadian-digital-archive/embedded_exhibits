<?php

namespace Drupal\embedded_exhibits\Plugin\Field\FieldFormatter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\embedded_exhibits\BuildValidator;
use Drupal\embedded_exhibits\ReleaseStore;
use Drupal\file\FileInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\media\MediaInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the exhibit page into a declarative shadow root.
 *
 * The page's HTML is in the response, so it is visible without JavaScript;
 * the exhibit's script then hydrates it.
 */
#[FieldFormatter(
  id: 'embedded_exhibit_default',
  label: new TranslatableMarkup('Embedded exhibit'),
  field_types: ['embedded_exhibit'],
)]
class EmbeddedExhibitFormatter extends FormatterBase {

  const PAGE_BASE_PLACEHOLDER = '__EXHIBIT_PAGE_BASE__';

  protected ReleaseStore $releases;

  protected RouteMatchInterface $routeMatch;

  protected FileUrlGeneratorInterface $fileUrlGenerator;

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $formatter = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $formatter->releases = $container->get('embedded_exhibits.releases');
    $formatter->routeMatch = $container->get('current_route_match');
    $formatter->fileUrlGenerator = $container->get('file_url_generator');
    return $formatter;
  }

  public static function defaultSettings() {
    return ['description_meta' => TRUE, 'share_meta' => TRUE, 'share_image_field' => '', 'share_image_style' => ''] + parent::defaultSettings();
  }

  public function settingsForm(array $form, FormStateInterface $form_state) {
    $image_fields = ['' => $this->t('- None -')];
    $entity_type = $this->fieldDefinition->getTargetEntityTypeId();
    $bundle = $this->fieldDefinition->getTargetBundle();
    foreach (\Drupal::service('entity_field.manager')->getFieldDefinitions($entity_type, $bundle) as $name => $definition) {
      $type = $definition->getType();
      if ($type === 'image' || ($type === 'entity_reference' && $definition->getSetting('target_type') === 'media')) {
        $image_fields[$name] = $definition->getLabel() . " ($name)";
      }
    }
    return [
      'description_meta' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Add the page description as a meta description tag'),
        '#default_value' => $this->getSetting('description_meta'),
      ],
      'share_meta' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Add link preview tags (Open Graph and Twitter card)'),
        '#default_value' => $this->getSetting('share_meta'),
      ],
      'share_image_field' => [
        '#type' => 'select',
        '#title' => $this->t('Preview image field'),
        '#description' => $this->t('An image field, or a reference to image media, on the same content. Its image is shown when the page is shared.'),
        '#options' => $image_fields,
        '#default_value' => $this->getSetting('share_image_field'),
      ],
      'share_image_style' => [
        '#type' => 'select',
        '#title' => $this->t('Preview image style'),
        '#options' => ['' => $this->t('Original image')] + image_style_options(FALSE),
        '#default_value' => $this->getSetting('share_image_style'),
      ],
    ];
  }

  public function settingsSummary() {
    $summary = [$this->getSetting('description_meta') ? $this->t('Adds a meta description') : $this->t('No meta description')];
    if ($this->getSetting('share_meta')) {
      $summary[] = $this->getSetting('share_image_field')
        ? $this->t('Link previews with the image from @field', ['@field' => $this->getSetting('share_image_field')])
        : $this->t('Link previews without an image');
    }
    return $summary;
  }

  /**
   * The absolute URL and alt text of the entity's preview image, or NULL.
   *
   * @return array{url: string, alt: string}|null
   */
  protected function shareImage(FieldableEntityInterface $entity, CacheableMetadata $cache): ?array {
    $field = (string) $this->getSetting('share_image_field');
    if ($field === '' || !$entity->hasField($field) || $entity->get($field)->isEmpty()) {
      return NULL;
    }
    $item = $entity->get($field)->first();
    $target = $item->entity;
    $alt = (string) ($item->alt ?? '');
    if ($target instanceof MediaInterface) {
      $cache->addCacheableDependency($target);
      $source_field = $target->getSource()->getConfiguration()['source_field'] ?? NULL;
      if (!$source_field || !$target->hasField($source_field) || $target->get($source_field)->isEmpty()) {
        return NULL;
      }
      $source = $target->get($source_field)->first();
      $alt = (string) ($source->alt ?? '') ?: $target->label();
      $target = $source->entity;
    }
    if (!$target instanceof FileInterface || !str_starts_with((string) $target->getMimeType(), 'image/')) {
      return NULL;
    }
    $cache->addCacheableDependency($target);
    $style = (string) $this->getSetting('share_image_style');
    $style = $style !== '' ? ImageStyle::load($style) : NULL;
    if ($style) {
      $cache->addCacheableDependency($style);
      $url = $style->buildUrl($target->getFileUri());
    }
    else {
      $url = $this->fileUrlGenerator->generateAbsoluteString($target->getFileUri());
    }
    return ['url' => $url, 'alt' => $alt];
  }

  /**
   * Open Graph and Twitter card tags for the page.
   */
  protected function shareTags(FieldableEntityInterface $entity, array $page, CacheableMetadata $cache): array {
    $title = (string) ($page['title'] ?? '') ?: $entity->label();
    $description = (string) ($page['description'] ?? '');
    $url = $entity->toUrl()->setAbsolute()->toString(TRUE)->getGeneratedUrl();
    if ($page['path'] !== '') {
      $url = rtrim($url, '/') . '/' . $page['path'];
    }
    $image = $this->shareImage($entity, $cache);
    $tags = [
      'og:type' => 'website',
      'og:title' => $title,
      'og:url' => $url,
      'og:site_name' => (string) \Drupal::config('system.site')->get('name'),
      'og:description' => $description,
      'og:image' => $image['url'] ?? '',
      'og:image:alt' => $image['alt'] ?? '',
      'twitter:card' => $image ? 'summary_large_image' : 'summary',
      'twitter:title' => $title,
      'twitter:description' => $description,
      'twitter:image' => $image['url'] ?? '',
      'twitter:image:alt' => $image['alt'] ?? '',
    ];
    $head = [];
    foreach (array_filter($tags, fn($value) => $value !== '') as $name => $content) {
      $attribute = str_starts_with($name, 'og:') ? 'property' : 'name';
      $head[] = [[
        '#tag' => 'meta',
        '#attributes' => [$attribute => $name, 'content' => $content],
      ], 'embedded_exhibit_' . str_replace(':', '_', $name)];
    }
    return $head;
  }

  public function viewElements(FieldItemListInterface $items, $langcode) {
    $elements = [];
    $entity = $items->getEntity();
    $page = '';
    $route_node = $this->routeMatch->getParameter('node');
    if ($this->routeMatch->getRouteName() === 'embedded_exhibits.page' && $route_node && $entity->getEntityTypeId() === 'node' && $route_node->id() == $entity->id()) {
      $page = (string) $this->routeMatch->getRawParameter('page');
    }

    foreach ($items as $delta => $item) {
      $repository = (string) $item->repository;
      $branch = (string) $item->branch;
      $cache = ['tags' => [ReleaseStore::cacheTag($repository, $branch)], 'contexts' => ['route']];
      $release = $this->releases->current($repository, $branch);
      if (!$release) {
        $elements[$delta] = ['#markup' => $this->t('This exhibit has not been published yet.'), '#cache' => $cache];
        continue;
      }
      $manifest = $release['manifest'];
      $current = BuildValidator::page($manifest, $page) ?? BuildValidator::page($manifest, '');
      $fragment = $this->releases->read($release, $current['file']) ?? '';
      $base = rtrim($entity->toUrl()->toString(TRUE)->getGeneratedUrl(), '/');
      $fragment = str_replace(self::PAGE_BASE_PLACEHOLDER, Html::escape($base), $fragment);
      $tag = $manifest['tag'];

      $head = [
        [[
          '#tag' => 'script',
          '#value' => '',
          '#attributes' => ['type' => 'module', 'src' => $this->releases->url($release, $manifest['entry'])],
        ], 'embedded_exhibit_entry_' . $delta],
      ];
      if (!empty($manifest['globalCss'])) {
        $head[] = [[
          '#tag' => 'link',
          '#attributes' => ['rel' => 'stylesheet', 'href' => $this->releases->url($release, $manifest['globalCss'])],
        ], 'embedded_exhibit_global_css_' . $delta];
      }
      if ($delta === 0 && $this->getSetting('description_meta') && !empty($current['description'])) {
        $head[] = [[
          '#tag' => 'meta',
          '#attributes' => ['name' => 'description', 'content' => $current['description']],
        ], 'embedded_exhibit_description'];
      }

      $share_cache = new CacheableMetadata();
      if ($delta === 0 && $this->getSetting('share_meta') && $entity instanceof FieldableEntityInterface) {
        $head = array_merge($head, $this->shareTags($entity, $current, $share_cache));
      }

      $elements[$delta] = [
        // The fragment is the exhibit's own build output, accepted only from
        // allowed repositories and checked on deploy. It cannot go through
        // the XSS filter: that would strip the exhibit's markup.
        '#markup' => Markup::create(sprintf(
          '<%1$s page="%2$s" page-base="%3$s"><template shadowrootmode="open">%4$s</template></%1$s>',
          $tag,
          Html::escape($current['path']),
          Html::escape($base),
          $fragment,
        )),
        '#attached' => ['html_head' => $head],
        '#cache' => $cache,
      ];
      $share_cache->addCacheableDependency(CacheableMetadata::createFromRenderArray($elements[$delta]))->applyTo($elements[$delta]);
    }
    return $elements;
  }

}

<?php

namespace Drupal\embedded_exhibits\Plugin\Field\FieldFormatter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\embedded_exhibits\BuildValidator;
use Drupal\embedded_exhibits\ReleaseStore;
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

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $formatter = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $formatter->releases = $container->get('embedded_exhibits.releases');
    $formatter->routeMatch = $container->get('current_route_match');
    return $formatter;
  }

  public static function defaultSettings() {
    return ['description_meta' => TRUE] + parent::defaultSettings();
  }

  public function settingsForm(array $form, FormStateInterface $form_state) {
    return [
      'description_meta' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Add the page description as a meta description tag'),
        '#default_value' => $this->getSetting('description_meta'),
      ],
    ];
  }

  public function settingsSummary() {
    return [$this->getSetting('description_meta') ? $this->t('Adds a meta description') : $this->t('No meta description')];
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
    }
    return $elements;
  }

}

<?php

namespace Drupal\embedded_exhibits\Plugin\Field\FieldWidget;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\embedded_exhibits\ReleaseStore;
use Drupal\embedded_exhibits\Repository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Repository and branch fields, with what is live now.
 */
#[FieldWidget(
  id: 'embedded_exhibit_default',
  label: new TranslatableMarkup('GitHub repository'),
  field_types: ['embedded_exhibit'],
)]
class EmbeddedExhibitWidget extends WidgetBase {

  protected ReleaseStore $releases;

  protected DateFormatterInterface $dateFormatter;

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $widget = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $widget->releases = $container->get('embedded_exhibits.releases');
    $widget->dateFormatter = $container->get('date.formatter');
    return $widget;
  }

  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $repository = (string) ($items[$delta]->repository ?? '');
    $branch = (string) ($items[$delta]->branch ?? '') ?: Repository::DEFAULT_BRANCH;
    $status = '';
    if ($repository !== '') {
      $release = $this->releases->current($repository, $branch);
      $status = $release
        ? $this->t('Live: commit %sha, published @date.', ['%sha' => substr($release['sha'], 0, 7), '@date' => $this->dateFormatter->format($release['deployed'], 'short')])
        : $this->t('Not published yet.');
    }
    $element += ['#type' => 'details', '#open' => TRUE];
    $element['repository'] = [
      '#type' => 'textfield',
      '#title' => $this->t('GitHub repository'),
      '#description' => $this->t('owner/name or the repository URL. On save the site adds a webhook to the repository and publishes its latest build.') . ($status ? ' ' . $status : ''),
      '#default_value' => $repository,
      '#maxlength' => 255,
      '#required' => $element['#required'],
    ];
    $element['branch'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Build branch'),
      '#description' => $this->t('The branch CI commits the build to.'),
      '#default_value' => $branch,
      '#maxlength' => 100,
      '#size' => 20,
    ];
    return $element;
  }

  public function massageFormValues(array $values, array $form, FormStateInterface $form_state) {
    foreach ($values as &$value) {
      $value['repository'] = Repository::normalize((string) $value['repository']) ?? trim((string) $value['repository']);
      $value['branch'] = trim((string) $value['branch']) ?: Repository::DEFAULT_BRANCH;
    }
    return $values;
  }

}

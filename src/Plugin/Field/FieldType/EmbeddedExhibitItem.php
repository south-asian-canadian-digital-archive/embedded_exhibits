<?php

namespace Drupal\embedded_exhibits\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\embedded_exhibits\Repository;

/**
 * A GitHub repository and branch holding an exhibit build.
 *
 * @property string $repository
 * @property string $branch
 */
#[FieldType(
  id: 'embedded_exhibit',
  label: new TranslatableMarkup('Embedded exhibit'),
  description: new TranslatableMarkup('An exhibit built in a GitHub repository, shown in the page.'),
  default_widget: 'embedded_exhibit_default',
  default_formatter: 'embedded_exhibit_default',
  cardinality: 1,
)]
class EmbeddedExhibitItem extends FieldItemBase {

  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition) {
    $properties['repository'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Repository'))
      ->setRequired(TRUE);
    $properties['branch'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Build branch'));
    return $properties;
  }

  public static function mainPropertyName() {
    return 'repository';
  }

  public static function schema(FieldStorageDefinitionInterface $field_definition) {
    return [
      'columns' => [
        'repository' => ['type' => 'varchar', 'length' => 140],
        'branch' => ['type' => 'varchar', 'length' => 100],
      ],
      'indexes' => ['repository' => ['repository']],
    ];
  }

  public function isEmpty() {
    return trim((string) $this->get('repository')->getValue()) === '';
  }

  public function getConstraints() {
    $constraints = parent::getConstraints();
    $constraints[] = $this->getTypedDataManager()->getValidationConstraintManager()->create('EmbeddedExhibitRepository', []);
    return $constraints;
  }

  public function preSave() {
    parent::preSave();
    $this->repository = Repository::normalize((string) $this->repository) ?? trim((string) $this->repository);
    $branch = trim((string) $this->branch);
    $this->branch = $branch === '' ? Repository::DEFAULT_BRANCH : $branch;
  }

  public static function generateSampleValue(FieldDefinitionInterface $field_definition) {
    return ['repository' => 'example/exhibit', 'branch' => Repository::DEFAULT_BRANCH];
  }

}

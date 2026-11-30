<?php

namespace Drupal\embedded_exhibits\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * The repository must be valid and owned by an allowed GitHub account.
 */
#[Constraint(
  id: 'EmbeddedExhibitRepository',
  label: new TranslatableMarkup('Allowed exhibit repository', [], ['context' => 'Validation']),
)]
class AllowedRepositoryConstraint extends SymfonyConstraint {

  public string $invalid = 'Enter a GitHub repository as owner/name or as its URL.';

  public string $notAllowed = 'Repositories of %owner cannot be used. An administrator can allow this account in the Embedded exhibits settings.';

  public string $badBranch = 'The branch name is not valid.';

}

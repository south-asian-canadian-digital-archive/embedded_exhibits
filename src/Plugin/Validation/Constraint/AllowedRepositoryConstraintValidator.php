<?php

namespace Drupal\embedded_exhibits\Plugin\Validation\Constraint;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\embedded_exhibits\Repository;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates AllowedRepositoryConstraint.
 */
class AllowedRepositoryConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(protected ConfigFactoryInterface $configFactory) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('config.factory'));
  }

  public function validate(mixed $item, Constraint $constraint): void {
    if ($item->isEmpty()) {
      return;
    }
    $repository = Repository::normalize((string) $item->repository);
    if ($repository === NULL) {
      $this->context->buildViolation($constraint->invalid)->atPath('repository')->addViolation();
      return;
    }
    $allowed = $this->configFactory->get('embedded_exhibits.settings')->get('allowed_owners') ?? [];
    if (!Repository::isAllowed($repository, $allowed)) {
      $this->context->buildViolation($constraint->notAllowed, ['%owner' => Repository::owner($repository)])->atPath('repository')->addViolation();
    }
    $branch = trim((string) $item->branch);
    if ($branch !== '' && (!preg_match(Repository::BRANCH_PATTERN, $branch) || str_contains($branch, '..'))) {
      $this->context->buildViolation($constraint->badBranch)->atPath('branch')->addViolation();
    }
  }

}

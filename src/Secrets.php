<?php

namespace Drupal\embedded_exhibits;

use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;

/**
 * The GitHub token and webhook secret.
 *
 * Neither is config, so neither reaches a config export. settings.php wins:
 * @code
 * $settings['embedded_exhibits']['github_token'] = getenv('EXHIBITS_GITHUB_TOKEN');
 * $settings['embedded_exhibits']['webhook_secret'] = getenv('EXHIBITS_WEBHOOK_SECRET');
 * @endcode
 */
class Secrets {

  public function __construct(protected StateInterface $state) {}

  public function githubToken(): ?string {
    return $this->get('github_token');
  }

  public function webhookSecret(): ?string {
    return $this->get('webhook_secret');
  }

  /**
   * Whether settings.php sets the value, so the form cannot change it.
   */
  public function isOverridden(string $name): bool {
    return (string) (Settings::get('embedded_exhibits', [])[$name] ?? '') !== '';
  }

  public function set(string $name, ?string $value): void {
    if ($value === NULL || $value === '') {
      $this->state->delete('embedded_exhibits.' . $name);
    }
    else {
      $this->state->set('embedded_exhibits.' . $name, $value);
    }
  }

  protected function get(string $name): ?string {
    $value = (string) (Settings::get('embedded_exhibits', [])[$name] ?? '');
    if ($value === '') {
      $value = (string) $this->state->get('embedded_exhibits.' . $name, '');
    }
    return $value === '' ? NULL : $value;
  }

}

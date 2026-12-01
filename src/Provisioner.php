<?php

namespace Drupal\embedded_exhibits;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;

/**
 * Sets up a repository on GitHub: the push webhook.
 */
class Provisioner {

  public function __construct(
    protected GitHubClient $github,
    protected Secrets $secrets,
    protected ReleaseStore $releases,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Creates or updates the webhook.
   *
   * @return string[]
   *   What was done.
   */
  public function provision(string $repository, string $branch): array {
    $config = $this->configFactory->get('embedded_exhibits.settings');
    if (!Repository::isAllowed($repository, $config->get('allowed_owners') ?? [])) {
      throw new DeployException("$repository is not from an allowed GitHub account.");
    }
    if (!$this->github->hasToken()) {
      throw new GitHubException('No GitHub token is set, so the webhook was not created. Add a token in the Embedded exhibits settings, or add the webhook by hand.');
    }
    $secret = $this->secrets->webhookSecret();
    if ($secret === NULL) {
      throw new GitHubException('No webhook secret is set.');
    }
    $done = [];

    $url = $this->webhookUrl();
    $hook_config = ['url' => $url, 'content_type' => 'json', 'secret' => $secret, 'insecure_ssl' => '0'];
    $existing = NULL;
    foreach ($this->github->json('GET', "/repos/$repository/hooks?per_page=100") as $hook) {
      if (($hook['config']['url'] ?? NULL) === $url) {
        $existing = $hook['id'];
        break;
      }
    }
    if ($existing) {
      $this->github->json('PATCH', "/repos/$repository/hooks/$existing", ['active' => TRUE, 'events' => ['push'], 'config' => $hook_config]);
      $done[] = 'webhook updated';
    }
    else {
      $this->github->json('POST', "/repos/$repository/hooks", ['name' => 'web', 'active' => TRUE, 'events' => ['push'], 'config' => $hook_config]);
      $done[] = 'webhook created';
    }

    $this->logger->notice('Set up @repo on GitHub: @done.', ['@repo' => $repository, '@done' => implode(', ', $done)]);
    return $done;
  }

  /**
   * Deletes the site's webhook from a repository.
   *
   * @return string[]
   *   What was done.
   */
  public function unprovision(string $repository): array {
    if (!$this->github->hasToken()) {
      throw new GitHubException('No GitHub token is set, so the webhook was not removed. Delete it by hand in the repository settings.');
    }
    $url = $this->webhookUrl();
    $done = [];
    foreach ($this->github->json('GET', "/repos/$repository/hooks?per_page=100") as $hook) {
      if (($hook['config']['url'] ?? NULL) === $url) {
        $this->github->json('DELETE', "/repos/$repository/hooks/{$hook['id']}");
        $done[] = 'webhook removed';
      }
    }
    $this->logger->notice('Removed the site from @repo on GitHub: @done.', ['@repo' => $repository, '@done' => $done ? implode(', ', $done) : 'no webhook found']);
    return $done ?: ['no webhook found'];
  }

  /**
   * The public URL GitHub sends pushes to.
   */
  public function webhookUrl(): string {
    $base = rtrim((string) $this->configFactory->get('embedded_exhibits.settings')->get('webhook_base_url'), '/');
    if ($base !== '') {
      return $base . Url::fromRoute('embedded_exhibits.webhook')->toString(TRUE)->getGeneratedUrl();
    }
    $url = Url::fromRoute('embedded_exhibits.webhook')->setAbsolute()->toString(TRUE)->getGeneratedUrl();
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host || $host === 'default' || $host === 'localhost') {
      throw new GitHubException('The site does not know its public URL here. Set "Public base URL" in the Embedded exhibits settings.');
    }
    return $url;
  }

}

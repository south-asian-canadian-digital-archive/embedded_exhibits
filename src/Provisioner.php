<?php

namespace Drupal\embedded_exhibits;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;

/**
 * Sets up a repository on GitHub: the push webhook and a branch ruleset.
 */
class Provisioner {

  const RULESET_NAME = 'Exhibit build (embedded_exhibits)';

  public function __construct(
    protected GitHubClient $github,
    protected Secrets $secrets,
    protected ReleaseStore $releases,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Creates or updates the webhook and the ruleset.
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

    if ($config->get('protect_branches')) {
      $ruleset = [
        'name' => self::RULESET_NAME,
        'target' => 'branch',
        'enforcement' => 'active',
        'conditions' => ['ref_name' => ['include' => ['~DEFAULT_BRANCH', "refs/heads/$branch"], 'exclude' => []]],
        'rules' => [['type' => 'deletion'], ['type' => 'non_fast_forward']],
      ];
      $id = NULL;
      foreach ($this->github->json('GET', "/repos/$repository/rulesets?includes_parents=false&per_page=100") as $existing_ruleset) {
        if (($existing_ruleset['name'] ?? NULL) === self::RULESET_NAME) {
          $id = $existing_ruleset['id'];
          break;
        }
      }
      if ($id) {
        $this->github->json('PUT', "/repos/$repository/rulesets/$id", $ruleset);
        $done[] = 'ruleset updated';
      }
      else {
        $this->github->json('POST', "/repos/$repository/rulesets", $ruleset);
        $done[] = 'ruleset created';
      }
    }

    $this->logger->notice('Set up @repo on GitHub: @done.', ['@repo' => $repository, '@done' => implode(', ', $done)]);
    return $done;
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

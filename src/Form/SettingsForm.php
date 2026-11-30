<?php

namespace Drupal\embedded_exhibits\Form;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\embedded_exhibits\EventSubscriber\QueueRunner;
use Drupal\embedded_exhibits\ExhibitUsage;
use Drupal\embedded_exhibits\GitHubException;
use Drupal\embedded_exhibits\Provisioner;
use Drupal\embedded_exhibits\ReleaseStore;
use Drupal\embedded_exhibits\Secrets;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings and the status of every exhibit.
 */
class SettingsForm extends ConfigFormBase {

  protected Secrets $secrets;
  protected ExhibitUsage $usage;
  protected ReleaseStore $releases;
  protected Provisioner $provisioner;
  protected QueueFactory $queueFactory;
  protected DateFormatterInterface $dateFormatter;

  public static function create(ContainerInterface $container) {
    $form = parent::create($container);
    $form->secrets = $container->get('embedded_exhibits.secrets');
    $form->usage = $container->get('embedded_exhibits.usage');
    $form->releases = $container->get('embedded_exhibits.releases');
    $form->provisioner = $container->get('embedded_exhibits.provisioner');
    $form->queueFactory = $container->get('queue');
    $form->dateFormatter = $container->get('date.formatter');
    return $form;
  }

  public function getFormId() {
    return 'embedded_exhibits_settings';
  }

  protected function getEditableConfigNames() {
    return ['embedded_exhibits.settings'];
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('embedded_exhibits.settings');

    $form['allowed_owners'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed GitHub accounts'),
      '#description' => $this->t('One GitHub organisation or user per line. Only their repositories can be used as exhibits, and webhooks from any other repository are refused.'),
      '#default_value' => implode("\n", $config->get('allowed_owners') ?? []),
      '#rows' => 3,
    ];

    $form['github'] = ['#type' => 'details', '#title' => $this->t('GitHub access'), '#open' => TRUE];
    $token_set = $this->secrets->githubToken() !== NULL;
    $form['github']['github_token'] = [
      '#type' => 'password',
      '#title' => $this->t('GitHub token'),
      '#description' => $this->secrets->isOverridden('github_token')
        ? $this->t('Set in settings.php; it cannot be changed here.')
        : $this->t('A fine-grained token for the allowed accounts with repository permissions <em>Webhooks: read and write</em>, <em>Administration: read and write</em> (for the branch ruleset) and <em>Contents: read</em>. Used to add the webhook and ruleset when an exhibit is created, and to download private repositories. @status', [
          '@status' => $token_set ? $this->t('A token is set; leave empty to keep it.') : $this->t('No token is set.'),
        ]),
      '#disabled' => $this->secrets->isOverridden('github_token'),
    ];
    $form['github']['clear_token'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Remove the stored token'),
      '#access' => $token_set && !$this->secrets->isOverridden('github_token'),
    ];
    $form['github']['protect_branches'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Protect branches'),
      '#description' => $this->t('Add a ruleset to each repository that blocks force pushes to, and deletion of, the default branch and the build branch.'),
      '#default_value' => $config->get('protect_branches'),
    ];

    try {
      $webhook_url = $this->provisioner->webhookUrl();
    }
    catch (GitHubException $e) {
      $webhook_url = $e->getMessage();
    }
    $form['webhook'] = ['#type' => 'details', '#title' => $this->t('Webhook'), '#open' => FALSE];
    $form['webhook']['webhook_base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Public base URL'),
      '#description' => $this->t('Only needed when the site cannot tell its public address, for example behind a proxy. Webhook URL now: %url', ['%url' => $webhook_url]),
      '#default_value' => $config->get('webhook_base_url'),
    ];
    $form['webhook']['regenerate_secret'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Generate a new webhook secret and update every repository'),
      '#access' => !$this->secrets->isOverridden('webhook_secret'),
    ];

    $form['limits'] = ['#type' => 'details', '#title' => $this->t('Limits'), '#open' => FALSE];
    $form['limits']['max_size_mb'] = [
      '#type' => 'number',
      '#title' => $this->t('Largest build, in MB'),
      '#min' => 1,
      '#default_value' => $config->get('max_size_mb'),
    ];
    $form['limits']['keep_releases'] = [
      '#type' => 'number',
      '#title' => $this->t('Releases kept on disk per exhibit'),
      '#min' => 1,
      '#default_value' => $config->get('keep_releases'),
    ];

    $rows = [];
    foreach ($this->usage->tracked() as $tracked) {
      $release = $this->releases->current($tracked['repository'], $tracked['branch']);
      $status = $this->releases->status($tracked['repository'], $tracked['branch']);
      $links = [];
      foreach ($tracked['entities'] as $entity) {
        $links[] = $entity->toLink()->toString();
      }
      $rows[] = [
        $tracked['repository'] . '@' . $tracked['branch'],
        ['data' => ['#markup' => implode(', ', $links)]],
        $release ? substr($release['sha'], 0, 7) . ' (' . $this->dateFormatter->format($release['deployed'], 'short') . ')' : $this->t('Not published'),
        $this->statusText($status['deploy'] ?? NULL),
        $this->statusText($status['provision'] ?? NULL),
      ];
    }
    $form['exhibits'] = [
      '#type' => 'table',
      '#caption' => $this->t('Exhibits'),
      '#header' => [$this->t('Repository'), $this->t('Shown on'), $this->t('Live release'), $this->t('Last deploy'), $this->t('Last GitHub setup')],
      '#rows' => $rows,
      '#empty' => $this->t('No content uses an embedded exhibit field yet.'),
    ];

    $form = parent::buildForm($form, $form_state);
    $form['actions']['redeploy'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save, set up GitHub and redeploy all'),
      '#submit' => ['::submitForm', '::redeployAll'],
    ];
    return $form;
  }

  protected function statusText(?array $status): string {
    if (!$status) {
      return '';
    }
    return ($status['ok'] ? '✓ ' : '✗ ') . $status['message'] . ' (' . $this->dateFormatter->format($status['time'], 'short') . ')';
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $owners = array_values(array_unique(array_filter(array_map(
      fn($line) => strtolower(trim($line)),
      preg_split('/[\r\n,]+/', (string) $form_state->getValue('allowed_owners')),
    ))));
    $this->config('embedded_exhibits.settings')
      ->set('allowed_owners', $owners)
      ->set('protect_branches', (bool) $form_state->getValue('protect_branches'))
      ->set('webhook_base_url', trim((string) $form_state->getValue('webhook_base_url')))
      ->set('max_size_mb', max(1, (int) $form_state->getValue('max_size_mb')))
      ->set('keep_releases', max(1, (int) $form_state->getValue('keep_releases')))
      ->save();

    if (!$this->secrets->isOverridden('github_token')) {
      if ($form_state->getValue('clear_token')) {
        $this->secrets->set('github_token', NULL);
      }
      elseif (($token = trim((string) $form_state->getValue('github_token'))) !== '') {
        $this->secrets->set('github_token', $token);
      }
    }
    if ($form_state->getValue('regenerate_secret')) {
      $this->secrets->set('webhook_secret', Crypt::randomBytesBase64(32));
      $this->queueAll(FALSE);
      $this->messenger()->addStatus($this->t('New webhook secret generated; every repository is being updated.'));
    }
    parent::submitForm($form, $form_state);
  }

  public function redeployAll(array &$form, FormStateInterface $form_state) {
    $count = $this->queueAll(TRUE);
    $this->messenger()->addStatus($this->formatPlural($count, 'One exhibit is being set up and redeployed. Reload this page in a minute to see the result.', '@count exhibits are being set up and redeployed. Reload this page in a minute to see the result.'));
  }

  protected function queueAll(bool $deploy): int {
    $queue = $this->queueFactory->get(QueueRunner::QUEUE);
    $tracked = $this->usage->tracked();
    foreach ($tracked as $item) {
      $queue->createItem(['op' => 'provision', 'repository' => $item['repository'], 'branch' => $item['branch']]);
      if ($deploy) {
        $queue->createItem(['op' => 'deploy', 'repository' => $item['repository'], 'branch' => $item['branch']]);
      }
    }
    QueueRunner::requestRun();
    return count($tracked);
  }

}

<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\spamtroll\Service\ActionMap;
use Drupal\spamtroll\Service\Scanner;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configuration form for Spamtroll.
 */
final class SettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    private readonly Scanner $scanner,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('spamtroll.scanner'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'spamtroll_settings_form';
  }

  /**
   * {@inheritdoc}
   *
   * @return array<int, string>
   *   Names of the config objects this form edits.
   */
  protected function getEditableConfigNames(): array {
    return ['spamtroll.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array<string, mixed>
   *   The built form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('spamtroll.settings');

    // Quota-skipped notice. Only shown when at least one scan was
    // skipped because of HTTP 402 in the trailing 7 days, so a
    // healthy account never sees it.
    $stats = $this->scanner->getQuotaSkippedStats(7);
    if ($stats['total'] > 0) {
      $usage = $stats['last_usage'];
      $current = isset($usage['current']) && is_numeric($usage['current']) ? (int) $usage['current'] : 0;
      $limit = isset($usage['limit']) && is_numeric($usage['limit']) ? (int) $usage['limit'] : 0;
      $plan = isset($usage['plan']) && is_string($usage['plan']) ? $usage['plan'] : 'free';
      $form['quota_skipped'] = [
        '#type' => 'item',
        '#markup' => '<div class="messages messages--warning">'
        . '<strong>' . $this->t('@n messages were not scanned in the last 7 days.', ['@n' => $stats['total']]) . '</strong><br />'
        . $this->t('Your daily Spamtroll quota was reached, so the plugin let those messages through unscanned (fail-open). Last reading: @cur/@lim on the @plan plan.', [
          '@cur' => $current,
          '@lim' => $limit,
          '@plan' => $plan,
        ])
        . ' <a href="https://spamtroll.io/dashboard/billing" target="_blank" rel="noopener">' . $this->t('Upgrade your plan →') . '</a>'
        . '</div>',
      ];
    }

    $form['credentials'] = [
      '#type' => 'details',
      '#title' => $this->t('API credentials'),
      '#open' => TRUE,
    ];
    $form['credentials']['api_key'] = [
      '#type' => 'password',
      '#title' => $this->t('API key'),
      '#default_value' => (string) $config->get('api_key'),
      '#description' => $this->t('Get one at <a href=":url" target="_blank" rel="noopener">spamtroll.io</a>. Leave blank to disable scanning.', [
        ':url' => 'https://spamtroll.io',
      ]),
      '#size' => 60,
    ];
    $form['credentials']['api_url'] = [
      '#type' => 'url',
      '#title' => $this->t('API base URL'),
      '#default_value' => (string) $config->get('api_url'),
      '#required' => TRUE,
    ];
    $form['credentials']['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('HTTP timeout (seconds)'),
      '#default_value' => (int) $config->get('timeout'),
      '#min' => 1,
      '#max' => 10,
      '#description' => $this->t('This is the whole budget for the visitor request. The scan runs while their registration or comment is being saved, so this is time they spend waiting. Once it is exceeded the content goes through unscanned.'),
      '#required' => TRUE,
    ];

    $form['scope'] = [
      '#type' => 'details',
      '#title' => $this->t('Scope'),
      '#open' => TRUE,
    ];
    $form['scope']['check_user_register'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Scan new user registrations'),
      '#default_value' => (bool) $config->get('check_user_register'),
    ];
    $form['scope']['check_comments'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Scan new comments'),
      '#default_value' => (bool) $config->get('check_comments'),
    ];

    $form['actions_taken'] = [
      '#type' => 'details',
      '#title' => $this->t('Actions'),
      '#open' => TRUE,
    ];
    $form['actions_taken']['action_blocked'] = [
      '#type' => 'select',
      '#title' => $this->t('When the API classifies content as spam'),
      '#options' => $this->actionOptions(),
      '#default_value' => (string) $config->get('action_blocked'),
    ];
    $form['actions_taken']['action_suspicious'] = [
      '#type' => 'select',
      '#title' => $this->t('When the API classifies content as suspicious'),
      '#options' => $this->actionOptions(),
      '#default_value' => (string) $config->get('action_suspicious'),
    ];

    $form['retention'] = [
      '#type' => 'details',
      '#title' => $this->t('Logging'),
      '#open' => TRUE,
    ];
    $form['retention']['log_retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Log retention (days)'),
      '#default_value' => (int) $config->get('log_retention_days'),
      '#min' => 0,
      '#max' => 3650,
      '#description' => $this->t('Older log rows are pruned by cron. Set to 0 to keep them forever.'),
    ];

    $form['test_connection'] = [
      '#type' => 'submit',
      '#value' => $this->t('Test connection'),
      '#submit' => ['::submitTestConnection'],
      '#limit_validation_errors' => [],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('spamtroll.settings');

    $api_key = (string) $form_state->getValue('api_key');
    if ($api_key !== '') {
      $config->set('api_key', $api_key);
    }

    $config
      ->set('api_url', (string) $form_state->getValue('api_url'))
      ->set('timeout', (int) $form_state->getValue('timeout'))
      ->set('check_user_register', (bool) $form_state->getValue('check_user_register'))
      ->set('check_comments', (bool) $form_state->getValue('check_comments'))
      ->set('action_blocked', (string) $form_state->getValue('action_blocked'))
      ->set('action_suspicious', (string) $form_state->getValue('action_suspicious'))
      ->set('log_retention_days', (int) $form_state->getValue('log_retention_days'))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * The actions an operator may choose, straight from ActionMap.
   *
   * Built by walking ActionMap::choices() rather than by listing the same
   * strings again here. The two lists drifting apart is exactly what used to
   * be wrong: the form offered "save as unpublished" for spam, and the
   * mapping had no arm for it, so choosing it published the spam.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Option values to labels.
   */
  private function actionOptions(): array {
    $labels = [
      ActionMap::CHOICE_BLOCK => $this->t('Block — reject the submission'),
      ActionMap::CHOICE_UNPUBLISH => $this->t('Save as unpublished and queue for moderation'),
      ActionMap::CHOICE_ALLOW => $this->t('Allow, and only record it in the log'),
    ];

    $options = [];
    foreach (ActionMap::choices() as $choice) {
      if (isset($labels[$choice])) {
        $options[$choice] = $labels[$choice];
      }
    }

    return $options;
  }

  /**
   * Submit handler for the "Test connection" button.
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitTestConnection(array &$form, FormStateInterface $form_state): void {
    if ($this->scanner->testConnection()) {
      $this->messenger()->addStatus($this->t('Spamtroll API responded successfully.'));
    }
    else {
      $this->messenger()->addError($this->t('Could not reach the Spamtroll API. Check the API key, base URL and network connectivity.'));
    }
  }

}

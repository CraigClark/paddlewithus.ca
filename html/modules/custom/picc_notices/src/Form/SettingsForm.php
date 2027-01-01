<?php

namespace Drupal\picc_notices\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\picc_notices\NoticeStore;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Pause notices and set the sending limits.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * The notice records.
   */
  protected NoticeStore $store;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->store = $container->get('picc_notices.store');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'picc_notices_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['picc_notices.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('picc_notices.settings');
    $store = $this->store;
    $hour = $store->lastHour();
    $form['status'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('In the last hour the site sent @all emails, @notice of them notices. In the last 24 hours it sent @day emails. @pending notices are waiting.', [
        '@all' => $hour['all'],
        '@notice' => $hour['notice'],
        '@day' => $store->lastDay()['all'],
        '@pending' => $store->pendingCount(),
      ]),
    ];
    $form['paused'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Pause notices'),
      '#description' => $this->t('Nothing goes out until you untick this. Use it on registration day, so receipts and waivers have all the room. Waiting emails stay in the queue.'),
      '#default_value' => $config->get('paused'),
    ];
    $form['hourly_ceiling'] = [
      '#type' => 'number',
      '#title' => $this->t('Most emails the whole site sends in an hour'),
      '#description' => $this->t('Notices wait when the site has sent this many emails of any kind in the last hour. Receipts and password resets are never held back.'),
      '#min' => 0,
      '#max' => 100,
      '#default_value' => $config->get('hourly_ceiling'),
      '#required' => TRUE,
    ];
    $form['hourly_notice_cap'] = [
      '#type' => 'number',
      '#title' => $this->t('Most notices in an hour'),
      '#min' => 0,
      '#max' => 100,
      '#default_value' => $config->get('hourly_notice_cap'),
      '#required' => TRUE,
    ];
    $form['daily_ceiling'] = [
      '#type' => 'number',
      '#title' => $this->t('Most emails the whole site sends in 24 hours'),
      '#description' => $this->t('Notices wait when the site has sent this many emails of any kind in the last 24 hours. The club can send 2,000 a day in total, and that includes email people send from their club accounts. Going over can block email for up to a day. 1,500 leaves 500 for receipts, password resets and those accounts.'),
      '#min' => 0,
      '#max' => 2000,
      '#default_value' => $config->get('daily_ceiling'),
      '#required' => TRUE,
    ];
    $form['per_run'] = [
      '#type' => 'number',
      '#title' => $this->t('Most notices each time the sender runs'),
      '#description' => $this->t('The sender runs every 15 minutes, so 10 spreads 40 an hour evenly.'),
      '#min' => 1,
      '#max' => 100,
      '#default_value' => $config->get('per_run'),
      '#required' => TRUE,
    ];
    $form['retention_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days to keep messages and send records'),
      '#min' => 30,
      '#default_value' => $config->get('retention_days'),
      '#required' => TRUE,
    ];
    $form['default_days'] = [
      '#type' => 'number',
      '#title' => $this->t('Days before the start, for a new welcome email'),
      '#min' => 1,
      '#max' => 30,
      '#default_value' => $config->get('default_days'),
      '#required' => TRUE,
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('picc_notices.settings');
    foreach (['hourly_ceiling', 'hourly_notice_cap', 'daily_ceiling', 'per_run', 'retention_days', 'default_days'] as $key) {
      $config->set($key, (int) $form_state->getValue($key));
    }
    $config->set('paused', (bool) $form_state->getValue('paused'))->save();
    parent::submitForm($form, $form_state);
  }

}

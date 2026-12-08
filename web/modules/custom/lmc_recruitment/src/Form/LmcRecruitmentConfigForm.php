<?php

declare(strict_types=1);

namespace Drupal\lmc_recruitment\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Settings of the job offer import.
 */
final class LmcRecruitmentConfigForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'lmc_recruitment_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['lmc_recruitment.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('lmc_recruitment.settings');

    $form['xml_uri'] = [
      '#type' => 'url',
      '#title' => $this->t('Beetween XML feed URL'),
      '#default_value' => $config->get('xml_uri'),
      '#required' => TRUE,
      '#maxlength' => 2048,
      '#description' => $this->t('Can be overridden per environment in settings.php with <code>$config[\'lmc_recruitment.settings\'][\'xml_uri\']</code>.'),
    ];
    $form['ignore_date'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore the "last_modification_date" from Beetween'),
      '#description' => $this->t('When unchecked, an offer changed on the site after its last change in Beetween is no longer updated from the feed.'),
      '#default_value' => $config->get('ignore_date'),
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('lmc_recruitment.settings')
      ->set('xml_uri', $form_state->getValue('xml_uri'))
      ->set('ignore_date', (bool) $form_state->getValue('ignore_date'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}

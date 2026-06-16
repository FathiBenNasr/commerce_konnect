<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\PluginForm;

use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm as BasePaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Provides the offsite form for Konnect payment.
 */
class KonnectOffsiteForm extends BasePaymentOffsiteForm {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);

    /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
    $payment = $this->entity;
    $order = $payment->getOrder();

    /** @var \Drupal\commerce_konnect\Service\KonnectApiClient $api_client */
    $api_client = \Drupal::service('commerce_konnect.api_client');

    try {
      $result = $api_client->initPayment($order);

      // Redirect to Konnect gateway.
      return $this->buildRedirectForm(
        $form,
        $form_state,
        $result['payUrl'],
        [],
        'post'
      );
    }
    catch (\Exception $e) {
      \Drupal::logger('commerce_konnect')->error('Payment init failed: @msg', [
        '@msg' => $e->getMessage(),
      ]);

      \Drupal::messenger()->addError($this->t('Payment initialization failed. Please try again.'));

      $form['error'] = [
        '#markup' => $this->t('Unable to initialize payment. Please contact support.'),
      ];

      return $form;
    }
  }

}

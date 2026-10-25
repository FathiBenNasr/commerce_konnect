<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides the Konnect payment gateway.
 *
 * @CommercePaymentGateway(
 *   id = "konnect",
 *   label = @Translation("Konnect"),
 *   display_label = @Translation("Konnect (Wallet, Cards, e-DINAR)"),
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_konnect\PluginForm\KonnectOffsiteForm",
 *   },
 *   payment_method_types = {"credit_card"},
 *   modes = {
 *     "test" = @Translation("Test (Sandbox)"),
 *     "live" = @Translation("Live (Production)"),
 *   },
 *   requires_billing_information = TRUE,
 * )
 */
class Konnect extends OffsitePaymentGatewayBase {

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'wallet_id' => '',
      'site_base_url' => '',
      'accepted_methods' => ['wallet', 'bank_card', 'e-DINAR'],
      'add_fees' => TRUE,
      'lifespan' => 60,
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['wallet_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Wallet ID'),
      '#description' => $this->t('Your Konnect API wallet ID'),
      '#default_value' => $this->configuration['wallet_id'],
      '#required' => TRUE,
    ];

    $form['site_base_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Public site URL'),
      '#description' => $this->t('HTTPS base URL of this site (for example https://shop.example.tn). The webhook, return and cancel URLs sent to Konnect are built from it, never from the request.'),
      '#default_value' => $this->configuration['site_base_url'],
      '#required' => TRUE,
    ];

    $form['accepted_methods'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Accepted payment methods'),
      '#options' => [
        'wallet' => $this->t('Konnect Wallet'),
        'bank_card' => $this->t('Credit/Debit Cards'),
        'e-DINAR' => $this->t('e-DINAR Card'),
      ],
      '#default_value' => $this->configuration['accepted_methods'],
    ];

    $form['add_fees'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Add payment fees to amount'),
      '#description' => $this->t('If checked, fees added to customer total. Otherwise deducted from merchant.'),
      '#default_value' => $this->configuration['add_fees'],
    ];

    $form['lifespan'] = [
      '#type' => 'number',
      '#title' => $this->t('Payment lifespan (minutes)'),
      '#default_value' => $this->configuration['lifespan'],
      '#min' => 10,
      '#max' => 1440,
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::validateConfigurationForm($form, $form_state);

    $values = $form_state->getValue($form['#parents']);
    // WHY: Konnect sends the customer back and posts the webhook to this URL;
    // clear text would expose both.
    if (!str_starts_with((string) ($values['site_base_url'] ?? ''), 'https://')) {
      $form_state->setError($form['site_base_url'], $this->t('The public site URL must start with https://.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::submitConfigurationForm($form, $form_state);

    if (!$form_state->getErrors()) {
      $values = $form_state->getValue($form['#parents']);
      $this->configuration['wallet_id'] = $values['wallet_id'];
      $this->configuration['site_base_url'] = rtrim($values['site_base_url'], '/');
      $this->configuration['accepted_methods'] = array_values(array_filter($values['accepted_methods']));
      $this->configuration['add_fees'] = $values['add_fees'];
      $this->configuration['lifespan'] = $values['lifespan'];
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onReturn(OrderInterface $order, Request $request): void {
    $payment_ref = $request->query->get('payment_ref');
    if (!$payment_ref) {
      \Drupal::messenger()->addError($this->t('Payment reference missing'));
      return;
    }

    /** @var \Drupal\commerce_konnect\Service\SecurityValidator $validator */
    $validator = \Drupal::service('commerce_konnect.security_validator');

    $webhook_data = ['paymentRef' => $payment_ref];
    if (!$validator->validateWebhook($webhook_data, $order)) {
      \Drupal::messenger()->addError($this->t('Payment validation failed'));
      return;
    }

    /** @var \Drupal\commerce_konnect\Service\KonnectApiClient $api_client */
    $api_client = \Drupal::service('commerce_konnect.api_client');
    $payment_details = $api_client->getPaymentDetails($payment_ref);

    if ($payment_details['status'] === 'completed') {
      $payment_storage = $this->entityTypeManager->getStorage('commerce_payment');
      $payments = $payment_storage->loadByProperties([
        'order_id' => $order->id(),
        'remote_id' => $payment_ref,
      ]);

      if (empty($payments)) {
        $payment = $payment_storage->create([
          'state' => 'completed',
          'amount' => $order->getTotalPrice(),
          'payment_gateway' => $this->entityId,
          'order_id' => $order->id(),
          'remote_id' => $payment_ref,
          'remote_state' => $payment_details['status'],
        ]);
        $payment->save();
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onNotify(Request $request): void {
    // Webhook handled by KonnectWebhookController.
  }

}

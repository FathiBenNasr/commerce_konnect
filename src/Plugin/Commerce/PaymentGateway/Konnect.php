<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\Plugin\Commerce\PaymentGateway;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\commerce_konnect\Exception\KonnectApiException;
use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_konnect\Service\Narrow;
use Drupal\commerce_konnect\Service\PaymentRecorder;
use Drupal\commerce_konnect\Service\SecurityValidator;
use Drupal\commerce_konnect\Service\TypedService;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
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
   * Konnect API client.
   */
  protected KonnectApiClient $apiClient;

  /**
   * Binds a Konnect payment to an order.
   */
  protected SecurityValidator $securityValidator;

  /**
   * Records a verified payment once (per-order lock).
   */
  protected PaymentRecorder $paymentRecorder;

  /**
   * Request time source.
   */
  protected TimeInterface $requestTime;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->apiClient = TypedService::get($container, 'commerce_konnect.api_client', KonnectApiClient::class);
    $instance->securityValidator = TypedService::get($container, 'commerce_konnect.security_validator', SecurityValidator::class);
    $instance->paymentRecorder = TypedService::get($container, 'commerce_konnect.payment_recorder', PaymentRecorder::class);
    $instance->requestTime = TypedService::get($container, 'datetime.time', TimeInterface::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [
      'wallet_id' => '',
      'site_base_url' => '',
      'accepted_methods' => ['wallet', 'bank_card', 'e-DINAR'],
      'add_fees' => TRUE,
      'lifespan' => 60,
    ] + Narrow::map(parent::defaultConfiguration());
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<mixed>
   *   The form with the gateway settings.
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
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::validateConfigurationForm($form, $form_state);

    $values = Narrow::map($form_state->getValue(self::parents($form)));
    // WHY: Konnect sends the customer back and posts the webhook to this URL;
    // clear text would expose both.
    if (!str_starts_with(Narrow::str($values['site_base_url'] ?? NULL), 'https://')) {
      $element = Narrow::map($form['site_base_url'] ?? []);
      $form_state->setError($element, $this->t('The public site URL must start with https://.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::submitConfigurationForm($form, $form_state);

    if (!$form_state->getErrors()) {
      $values = Narrow::map($form_state->getValue(self::parents($form)));
      $methods = $values['accepted_methods'] ?? [];
      $lifespan = Narrow::int($values['lifespan'] ?? NULL);
      $this->configuration['wallet_id'] = trim(Narrow::str($values['wallet_id'] ?? NULL));
      $this->configuration['site_base_url'] = rtrim(Narrow::str($values['site_base_url'] ?? NULL), '/');
      $this->configuration['accepted_methods'] = array_values(array_intersect(
        is_array($methods) ? array_filter($methods, 'is_string') : [],
        ['wallet', 'bank_card', 'e-DINAR'],
      ));
      $this->configuration['add_fees'] = !empty($values['add_fees']);
      $this->configuration['lifespan'] = max(10, min(1440, $lifespan ?: 60));
    }
  }

  /**
   * The form's #parents, as getValue() expects them.
   *
   * @param array<mixed> $form
   *   The configuration form.
   *
   * @return array<int|string, mixed>
   *   The parents array, or [] when absent.
   */
  private static function parents(array $form): array {
    return is_array($form['#parents'] ?? NULL) ? $form['#parents'] : [];
  }

  /**
   * {@inheritdoc}
   *
   * WHY: Commerce moves the checkout to its next step — the order is placed —
   * whenever this method returns. Every failure therefore throws: returning
   * after a mere message placed an unpaid order (missing reference, pending,
   * failed or foreign payment).
   */
  public function onReturn(OrderInterface $order, Request $request): void {
    $payment_ref = Narrow::str($request->query->get('payment_ref'));
    if ($payment_ref === '') {
      throw new PaymentGatewayException('Konnect payment reference missing.');
    }

    // The payment Konnect reports is the one this order asked for: order
    // number, amount, currency and our wallet.
    if (!$this->securityValidator->validateWebhook(['paymentRef' => $payment_ref], $order)) {
      throw new PaymentGatewayException('Konnect payment validation failed.');
    }

    try {
      $payment_details = $this->apiClient->getPaymentDetails($payment_ref);
    }
    catch (KonnectApiException $e) {
      throw new PaymentGatewayException('Konnect could not confirm the payment.');
    }
    if (Narrow::str($payment_details['status'] ?? NULL) !== 'completed') {
      throw new PaymentGatewayException('Konnect did not confirm the payment.');
    }

    // K1 (2026-12-14): the same locked step as the return route and the
    // webhook.
    try {
      $this->paymentRecorder->recordCompleted($order, $payment_ref, (string) $this->parentEntity->id(), $this->requestTime->getRequestTime());
    }
    catch (\RuntimeException $e) {
      // The webhook is recording this payment right now: the customer retries.
      throw new PaymentGatewayException('The payment is being confirmed, please reload this page.');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onNotify(Request $request) {
    // Webhook handled by KonnectWebhookController.
    return NULL;
  }

}

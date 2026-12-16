<?php

declare(strict_types=1);

namespace Drupal\commerce_konnect\PluginForm;

use Drupal\commerce_konnect\Service\KonnectApiClient;
use Drupal\commerce_konnect\Service\TypedService;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm as BasePaymentOffsiteForm;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the offsite form for Konnect payment.
 */
final class KonnectOffsiteForm extends BasePaymentOffsiteForm implements ContainerInjectionInterface {

  /**
   * Constructs the form.
   */
  public function __construct(
    protected KonnectApiClient $apiClient,
    protected LoggerInterface $logger,
    protected MessengerInterface $messenger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      TypedService::get($container, 'commerce_konnect.api_client', KonnectApiClient::class),
      TypedService::get($container, 'logger.factory', LoggerChannelFactoryInterface::class)->get('commerce_konnect'),
      TypedService::get($container, 'messenger', MessengerInterface::class),
    );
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
   *   The redirect form, or an error message.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildConfigurationForm($form, $form_state);

    $payment = $this->entity;
    $order = $payment instanceof PaymentInterface ? $payment->getOrder() : NULL;

    try {
      if ($order === NULL) {
        throw new \InvalidArgumentException('Payment without order.');
      }
      $result = $this->apiClient->initPayment($order);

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
      $this->logger->error('Payment init failed: @msg', [
        '@msg' => $e->getMessage(),
      ]);

      $this->messenger->addError($this->t('Payment initialization failed. Please try again.'));

      $form['error'] = [
        '#markup' => $this->t('Unable to initialize payment. Please contact support.'),
      ];

      return $form;
    }
  }

}

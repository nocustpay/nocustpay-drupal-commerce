<?php

declare(strict_types=1);

namespace Drupal\commerce_nocustpay\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_nocustpay\GatewaySettings;
use Drupal\commerce_nocustpay\OrderConfirmer;
use Drupal\commerce_nocustpay\PluginForm\RedirectForm;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderStorageInterface;
use Drupal\commerce_payment\Attribute\CommercePaymentGateway;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Data\CreateCheckoutSessionData;
use NoCustPay\Exception\InsufficientBalance;
use NoCustPay\Exception\InvalidSignature;
use NoCustPay\Exception\ValidationError;
use NoCustPay\Payment;
use NoCustPay\Site;
use NoCustPay\Webhook;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CommercePaymentGateway(
  id: 'nocustpay',
  label: new TranslatableMarkup('NoCustPay Crypto'),
  display_label: new TranslatableMarkup('Crypto (USDT, USDC, ETH, BTC)'),
  modes: ['live' => new TranslatableMarkup('Live')],
  forms: ['offsite-payment' => RedirectForm::class],
  payment_method_types: ['credit_card'],
  requires_billing_information: FALSE,
)]
class NoCustPay extends OffsitePaymentGatewayBase {

  public const PLATFORM = 'drupal_commerce';

  private const PLUGIN_VERSION = '1.0.0';

  private const LOW_BALANCE_MESSAGE = 'Your NoCustPay balance is too low; top up to keep accepting crypto.';

  private const CLOCK_SKEW_SECONDS = 300;

  protected LoggerInterface $logger;

  protected OrderConfirmer $orderConfirmer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->logger = $container->get('logger.channel.commerce_nocustpay');
    $instance->orderConfirmer = $container->get('commerce_nocustpay.order_confirmer');

    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return [
      'api_key' => '',
      'webhook_secret' => '',
      'sandbox' => FALSE,
      'debug' => FALSE,
    ] + parent::defaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    $form['api_key'] = $this->secretElement(
      $this->t('API key'),
      'api_key',
      $this->t('Needs the payments:write and payments:read permissions. Leave blank to keep the saved key.'),
    );
    $form['webhook_secret'] = $this->secretElement(
      $this->t('Webhook signing secret'),
      'webhook_secret',
      $this->t('From the Webhooks page of your NoCustPay dashboard. Leave blank to keep the saved secret.'),
    );
    $form['sandbox'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Sandbox mode'),
      '#description' => $this->t('Use your NoCustPay sandbox API key and webhook secret. Payments are simulated and no real money moves.'),
      '#default_value' => $this->configuration['sandbox'],
    ];
    $form['webhook_url'] = [
      '#type' => 'item',
      '#title' => $this->t('Webhook URL'),
      '#plain_text' => $this->parentEntity?->id() ? $this->getNotifyUrl()->toString() : $this->t('Available after the gateway is saved.'),
      '#description' => $this->t('Sent to NoCustPay with every payment. Nothing to configure.'),
    ];
    $form['debug'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Debug log'),
      '#description' => $this->t('Log payment statuses to the commerce_nocustpay channel. API failures are always logged.'),
      '#default_value' => $this->configuration['debug'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state) {
    parent::validateConfigurationForm($form, $form_state);

    $values = $form_state->getValue($form['#parents']);
    foreach (['api_key', 'webhook_secret'] as $key) {
      if (trim($values[$key]) === '' && $this->configuration[$key] === '') {
        $form_state->setError($form[$key], $this->t('@title is required.', ['@title' => $form[$key]['#title']]));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state) {
    $saved = $this->configuration;
    parent::submitConfigurationForm($form, $form_state);
    if ($form_state->getErrors()) {
      return;
    }

    $values = $form_state->getValue($form['#parents']);
    $this->configuration['api_key'] = trim($values['api_key']) ?: $saved['api_key'];
    $this->configuration['webhook_secret'] = trim($values['webhook_secret']) ?: $saved['webhook_secret'];
    $this->configuration['sandbox'] = !empty($values['sandbox']);
    $this->configuration['debug'] = !empty($values['debug']);
  }

  public function createCheckoutUrl(PaymentInterface $payment, string $returnUrl, string $cancelUrl): string {
    $order = $payment->getOrder();
    assert($order instanceof OrderInterface);

    try {
      $session = $this->openSessionFor($order, $payment, $this->sessionDataFor($order, $payment, $returnUrl, $cancelUrl));

      return $session->isPending()
        ? $session->url()
        : $returnUrl . (str_contains($returnUrl, '?') ? '&' : '?') . 'session_id=' . rawurlencode($session->id());
    }
    catch (\Throwable $exception) {
      $this->logger->error('Creating a NoCustPay payment for order @order failed: @message', [
        '@order' => $order->id(),
        '@message' => $exception instanceof InsufficientBalance ? self::LOW_BALANCE_MESSAGE : $exception->getMessage(),
      ]);
      $this->messenger()->addError($exception instanceof ValidationError ? $exception->getMessage() : $this->t('Crypto payment is unavailable right now, please choose another method.'));

      throw PaymentGatewayException::createForPayment($payment, $exception->getMessage(), 0, $exception);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function onNotify(Request $request) {
    try {
      $event = Webhook::verify($request->getContent(), $request->headers->get('X-Webhook-Signature'), $this->settings()->webhookSecret);
    }
    catch (InvalidSignature) {
      return new Response('Invalid signature', 401);
    }

    try {
      $payment = $event->payment();
      $orderId = $payment->orderReference(self::PLATFORM, 'order_id', $this->siteFingerprint());
      if ($orderId === NULL) {
        return new Response('Ignored', 200);
      }

      $orderStorage = $this->entityTypeManager->getStorage('commerce_order');
      assert($orderStorage instanceof OrderStorageInterface);
      $order = $orderStorage->loadForUpdate((int) $orderId);
      if (!$order instanceof OrderInterface) {
        return new Response('Order not found', 404);
      }

      try {
        $this->confirm($order, $payment, 'IPN');
      }
      finally {
        $orderStorage->releaseLock((int) $orderId);
      }
    }
    catch (EntityStorageException $exception) {
      $this->logger->warning('NoCustPay notification could not lock the order: @message', ['@message' => $exception->getMessage()]);

      return new Response('Busy', 503);
    }
    catch (\Throwable $exception) {
      $this->logger->error('NoCustPay notification failed: @message', ['@message' => $exception->getMessage()]);

      return new Response('Error', 500);
    }

    return new Response('OK', 200);
  }

  /**
   * {@inheritdoc}
   */
  public function onReturn(OrderInterface $order, Request $request) {
    $session = $this->returnedSession($order, $request);
    if ($session === NULL) {
      return;
    }

    try {
      $this->confirm($order, $session, 'Return');
    }
    catch (\Throwable $exception) {
      $this->logger->error('NoCustPay return for order @order could not be applied: @message', [
        '@order' => $order->id(),
        '@message' => $exception->getMessage(),
      ]);
    }

    if ($session->isExpired() || $session->isCancelled()) {
      throw new PaymentGatewayException(sprintf('NoCustPay payment %s is %s.', $session->id(), $session->status()));
    }

    if ($session->isPending()) {
      $this->messenger()->addStatus($this->t('We are waiting for your crypto payment to be confirmed. Your order is updated as soon as it is.'));
    }
  }

  private function settings(): GatewaySettings {
    return GatewaySettings::fromConfiguration($this->configuration);
  }

  private function siteFingerprint(): string {
    return Site::fingerprint(Url::fromUri('base:/', ['absolute' => TRUE])->toString());
  }

  private function returnedSession(OrderInterface $order, Request $request): ?CheckoutSession {
    $sessionId = $request->query->getString('session_id');
    if ($sessionId === '') {
      throw new PaymentGatewayException(sprintf('NoCustPay return for order %s has no session id.', $order->id()));
    }

    try {
      $session = $this->settings()->client()->checkoutSessions->retrieve($sessionId);
    }
    catch (\Throwable $exception) {
      $this->logger->error('NoCustPay return for order @order failed: @message', [
        '@order' => $order->id(),
        '@message' => $exception->getMessage(),
      ]);

      return NULL;
    }

    if (!$this->isOwnOrder($session->metadata(), (string) $order->id())) {
      throw new PaymentGatewayException(sprintf('NoCustPay payment %s does not belong to order %s.', $sessionId, $order->id()));
    }

    return $session;
  }

  /**
   * @param array<string, mixed> $metadata
   */
  private function isOwnOrder(array $metadata, string $orderId): bool {
    return ($metadata['platform'] ?? NULL) === self::PLATFORM
      && ($metadata['site'] ?? NULL) === $this->siteFingerprint()
      && ($metadata['order_id'] ?? NULL) === $orderId;
  }

  private function confirm(OrderInterface $order, CheckoutSession|Payment $payment, string $source): void {
    if ($this->settings()->debug) {
      $this->logger->debug('@source for order @order, NoCustPay payment @payment: @status', [
        '@source' => $source,
        '@order' => $order->id(),
        '@payment' => $payment->id(),
        '@status' => $payment->status(),
      ]);
    }

    $this->orderConfirmer->confirm($order, $this->parentEntity->id(), $payment);
  }

  /**
   * @return array<string, mixed>
   */
  private function secretElement(TranslatableMarkup $title, string $key, TranslatableMarkup $description): array {
    return [
      '#type' => 'password',
      '#title' => $title,
      '#description' => $description,
      '#attributes' => [
        'autocomplete' => 'new-password',
        'placeholder' => $this->configuration[$key] === '' ? '' : '********',
      ],
    ];
  }

  private function openSessionFor(OrderInterface $order, PaymentInterface $payment, CreateCheckoutSessionData $data): CheckoutSession {
    $client = $this->settings()->client();
    $amount = $payment->getAmount();
    $externalId = implode('-', [
      self::PLATFORM,
      $this->siteFingerprint(),
      $order->id(),
      Amount::format($amount->getNumber(), $amount->getCurrencyCode()),
      strtoupper($amount->getCurrencyCode()),
    ]);
    $session = $client->checkoutSessions->create($data->withExternalId($externalId));

    if ($session->isExpired() || $session->isCancelled() || $this->predates($session, $order)) {
      return $client->checkoutSessions->create($data->withExternalId($externalId . '-' . time()));
    }

    return $session;
  }

  private function predates(CheckoutSession $session, OrderInterface $order): bool {
    $sessionCreated = strtotime((string) $session->createdAt());

    return $sessionCreated !== FALSE && $sessionCreated < $order->getCreatedTime() - self::CLOCK_SKEW_SECONDS;
  }

  private function sessionDataFor(OrderInterface $order, PaymentInterface $payment, string $returnUrl, string $cancelUrl): CreateCheckoutSessionData {
    $email = (string) $order->getEmail();
    $address = $order->getBillingProfile()?->get('address')->first();
    $name = trim($address?->getGivenName() . ' ' . $address?->getFamilyName());
    $amount = $payment->getAmount();

    return CreateCheckoutSessionData::make($name !== '' ? $name : $email, $email, $amount->getNumber(), $amount->getCurrencyCode())
      ->withDescription(sprintf('Order #%s – %s', $order->id(), $order->getStore()->label()))
      ->withSuccessUrl($returnUrl)
      ->withCancelUrl($cancelUrl)
      ->withWebhookUrl($this->getNotifyUrl()->toString())
      ->withMetadata([
        'platform' => self::PLATFORM,
        'order_id' => (string) $order->id(),
        'plugin_version' => self::PLUGIN_VERSION,
        'site' => $this->siteFingerprint(),
      ]);
  }

}

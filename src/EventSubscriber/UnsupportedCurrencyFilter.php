<?php

declare(strict_types=1);

namespace Drupal\commerce_nocustpay\EventSubscriber;

use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Event\FilterPaymentGatewaysEvent;
use Drupal\commerce_payment\Event\PaymentEvents;
use NoCustPay\Currency;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class UnsupportedCurrencyFilter implements EventSubscriberInterface {

  private const PLUGIN_ID = 'nocustpay';

  /**
   * @return array<string, string>
   */
  public static function getSubscribedEvents(): array {
    return [PaymentEvents::FILTER_PAYMENT_GATEWAYS => 'hideForUnsupportedCurrency'];
  }

  public function hideForUnsupportedCurrency(FilterPaymentGatewaysEvent $event): void {
    $currency = $event->getOrder()->getTotalPrice()?->getCurrencyCode();
    if ($currency !== NULL && Currency::isSupported($currency)) {
      return;
    }

    $event->setPaymentGateways(array_filter(
      $event->getPaymentGateways(),
      static fn (PaymentGatewayInterface $gateway): bool => $gateway->getPluginId() !== self::PLUGIN_ID,
    ));
  }

}

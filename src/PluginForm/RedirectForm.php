<?php

declare(strict_types=1);

namespace Drupal\commerce_nocustpay\PluginForm;

use Drupal\commerce_nocustpay\Plugin\Commerce\PaymentGateway\NoCustPay;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;

class RedirectForm extends PaymentOffsiteForm {

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);

    $payment = $this->entity;
    assert($payment instanceof PaymentInterface);
    $gateway = $payment->getPaymentGateway()?->getPlugin();
    assert($gateway instanceof NoCustPay);

    $checkoutUrl = $gateway->createCheckoutUrl($payment, $form['#return_url'], $form['#cancel_url']);

    return $this->buildRedirectForm($form, $form_state, $checkoutUrl, [], self::REDIRECT_GET);
  }

}

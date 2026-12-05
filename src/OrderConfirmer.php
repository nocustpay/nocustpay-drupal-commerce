<?php

declare(strict_types=1);

namespace Drupal\commerce_nocustpay;

use Drupal\commerce_log\LogStorageInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\PaymentStorageInterface;
use Drupal\commerce_price\Price;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use NoCustPay\Amount;
use NoCustPay\CheckoutSession;
use NoCustPay\Payment;
use Psr\Log\LoggerInterface;

final readonly class OrderConfirmer {

  private const CANCELED_ORDER_STATE = 'canceled';

  private const DRAFT_ORDER_STATE = 'draft';

  private const CANCEL_TRANSITION = 'cancel';

  private const HELD_PAYMENT_STATE = 'authorization';

  private const COMPLETED_PAYMENT_STATE = 'completed';

  public function __construct(private EntityTypeManagerInterface $entityTypeManager, private LoggerInterface $logger) {
  }

  public function confirm(OrderInterface $order, string $gatewayId, CheckoutSession|Payment $payment): void {
    $stored = $this->paymentStorage()->loadByRemoteId($payment->id());
    if ($payment->isPending() || $stored?->getState()->getId() === self::COMPLETED_PAYMENT_STATE) {
      return;
    }

    $note = $this->noteFor($payment);

    if ($payment->isPaid() || $payment->isOverpaid()) {
      $this->settle($order, $gatewayId, $payment, $note, $stored);
      return;
    }

    if ($payment->isUnderpaid()) {
      $this->hold($order, $gatewayId, $payment, $note, $stored);
      return;
    }

    $this->close($order, $note, $stored);
  }

  private function settle(OrderInterface $order, string $gatewayId, CheckoutSession|Payment $payment, string $note, ?PaymentInterface $held): void {
    if ($order->isPaid()) {
      $this->addNote($order, $note . ' The order is already paid.');
      return;
    }

    $due = $this->dueFor($order);
    if ($due === NULL || strcasecmp($payment->currency(), $due->getCurrencyCode()) !== 0 || !Amount::equals($payment->amount(), Amount::format($due->getNumber(), $due->getCurrencyCode()), $due->getCurrencyCode())) {
      $this->addNote($order, sprintf(
        'NoCustPay payment %s: %s %s does not match the order total %s %s, not applied.',
        $payment->id(),
        $payment->amount(),
        $payment->currency(),
        $due?->getNumber() ?? '0',
        $due?->getCurrencyCode() ?? '',
      ));
      return;
    }

    try {
      if ($held === NULL) {
        $this->newPayment($order, $gatewayId, $payment, $due, self::COMPLETED_PAYMENT_STATE)->save();
      }
      else {
        $held->setState(self::COMPLETED_PAYMENT_STATE)->setRemoteState($payment->status())->save();
      }
    }
    catch (\Throwable $exception) {
      $this->logger->error('NoCustPay payment @payment could not be applied to order @order: @message', [
        '@payment' => $payment->id(),
        '@order' => $order->id(),
        '@message' => $exception->getMessage(),
      ]);
      $this->addNote($order, sprintf('NoCustPay payment %s could not be applied in status %s; review it.', $payment->id(), $payment->status()));
      return;
    }

    if ($payment->isOverpaid()) {
      $note .= ' The customer paid more than the order total.';
    }

    if ($order->getState()->getId() === self::CANCELED_ORDER_STATE) {
      $note .= ' The order is canceled; check stock before fulfilling.';
    }

    $this->addNote($order, $note);
  }

  private function hold(OrderInterface $order, string $gatewayId, CheckoutSession|Payment $payment, string $note, ?PaymentInterface $held): void {
    if ($held !== NULL) {
      return;
    }

    $due = $this->dueFor($order);
    if (!$order->isPaid() && $due !== NULL) {
      $this->newPayment($order, $gatewayId, $payment, $due, self::HELD_PAYMENT_STATE)->save();
    }

    $this->addNote($order, $note);
  }

  private function close(OrderInterface $order, string $note, ?PaymentInterface $held): void {
    $state = $order->getState();
    if ($state->getId() === self::CANCELED_ORDER_STATE) {
      return;
    }

    $isPendingPlacedOrder = $held === NULL && !$order->isPaid() && $state->getId() !== self::DRAFT_ORDER_STATE;
    if ($isPendingPlacedOrder && $state->isTransitionAllowed(self::CANCEL_TRANSITION)) {
      $state->applyTransitionById(self::CANCEL_TRANSITION);
      $order->save();
    }

    $this->addNote($order, $note);
  }

  private function dueFor(OrderInterface $order): ?Price {
    return $order->getBalance() ?? $order->getTotalPrice();
  }

  private function newPayment(OrderInterface $order, string $gatewayId, CheckoutSession|Payment $payment, Price $due, string $state): PaymentInterface {
    $newPayment = $this->paymentStorage()->create([
      'state' => $state,
      'amount' => $due,
      'payment_gateway' => $gatewayId,
      'order_id' => $order->id(),
      'remote_id' => $payment->id(),
      'remote_state' => $payment->status(),
    ]);
    assert($newPayment instanceof PaymentInterface);

    return $newPayment;
  }

  private function noteFor(CheckoutSession|Payment $payment): string {
    $summary = sprintf('NoCustPay payment %s: %s.', $payment->id(), $payment->status());
    if (!$payment instanceof Payment) {
      return $summary;
    }

    $parts = [$summary];

    $received = $this->joined([$payment->receivedAmount(), $payment->coin()]);
    if ($received !== '') {
      $parts[] = 'Received ' . $received . ($payment->network() !== NULL ? ' on ' . $payment->network() : '') . '.';
    }

    $transaction = $this->joined([$payment->txHash(), $payment->explorerUrl()]);
    if ($transaction !== '') {
      $parts[] = 'Tx ' . $transaction;
    }

    return implode(' ', $parts);
  }

  /**
   * @param list<string|null> $values
   */
  private function joined(array $values): string {
    return implode(' ', array_filter($values, static fn (?string $value): bool => $value !== NULL && $value !== ''));
  }

  private function addNote(OrderInterface $order, string $note): void {
    $logStorage = $this->entityTypeManager->getStorage('commerce_log');
    assert($logStorage instanceof LogStorageInterface);
    $logStorage->generate($order, 'nocustpay_note', ['message' => $note])->save();
  }

  private function paymentStorage(): PaymentStorageInterface {
    $storage = $this->entityTypeManager->getStorage('commerce_payment');
    assert($storage instanceof PaymentStorageInterface);

    return $storage;
  }

}

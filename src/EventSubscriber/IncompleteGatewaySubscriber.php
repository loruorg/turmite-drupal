<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite\EventSubscriber;

use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Event\FilterPaymentGatewaysEvent;
use Drupal\commerce_payment\Event\PaymentEvents;
use Drupal\commerce_turmite\Plugin\Commerce\PaymentGateway\Turmite;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Hides a Turmite gateway without its URL, key or secret at checkout.
 */
final class IncompleteGatewaySubscriber implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [PaymentEvents::FILTER_PAYMENT_GATEWAYS => 'removeIncompleteGateways'];
  }

  /**
   * Removes the gateways that cannot create an invoice.
   */
  public function removeIncompleteGateways(FilterPaymentGatewaysEvent $event): void {
    $event->setPaymentGateways(array_filter($event->getPaymentGateways(), static function (PaymentGatewayInterface $gateway): bool {
      $plugin = $gateway->getPlugin();
      return !$plugin instanceof Turmite || $plugin->isConfigured();
    }));
  }

}

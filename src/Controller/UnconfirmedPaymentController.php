<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite\Controller;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_turmite\OrderInvoices;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * The page for a customer who is back before the payment is confirmed.
 */
final class UnconfirmedPaymentController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  private const RELOAD_SECONDS = '10';

  public function __construct(private readonly OrderInvoices $invoices) {}

  /**
   * Shows the page, or the end of the checkout when the order is placed.
   */
  public function page(OrderInterface $commerce_order): array|RedirectResponse {
    if ($commerce_order->getState()->getId() !== 'draft') {
      return new RedirectResponse(Url::fromRoute('commerce_checkout.form', [
        'commerce_order' => $commerce_order->id(),
        'step' => 'complete',
      ])->toString());
    }

    $page = [
      'message' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The payment is not confirmed yet. We place your order when the network confirms the payment. You can close this page.'),
      ],
      '#attached' => ['http_header' => [['Refresh', self::RELOAD_SECONDS]]],
      '#cache' => ['max-age' => 0],
    ];
    $url = $this->invoices->lastUrl($commerce_order);
    if ($url) {
      $page['invoice'] = [
        '#type' => 'link',
        '#title' => $this->t('Show the payment'),
        '#url' => Url::fromUri($url),
      ];
    }
    return $page;
  }

}

<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite\Hook;

use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_turmite\Plugin\Commerce\PaymentGateway\Turmite;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * The hooks of the module.
 */
final class CommerceTurmiteHooks {

  use StringTranslationTrait;

  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name): ?array {
    if ($route_name !== 'help.page.commerce_turmite') {
      return NULL;
    }
    return [
      '#markup' => $this->t('<p>Customers pay with cryptocurrency on the checkout of your own <a href=":turmite">Turmite</a> server. To connect it, add a payment gateway in <em>Commerce > Configuration > Payment > Payment gateways</em>. See the <a href=":docs">documentation</a>.</p>', [
        ':turmite' => 'https://turmite.com',
        ':docs' => 'https://turmite.com/docs/drupal-commerce/',
      ]),
    ];
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for commerce_checkout_flow.
   */
  #[Hook('form_commerce_checkout_flow_alter')]
  public function checkoutFormAlter(array &$form): void {
    $pane = &$form['payment_information'];
    if (!isset($pane['#payment_options'], $pane['payment_method'])) {
      return;
    }
    $has_choice = $pane['payment_method']['#access'] ?? TRUE;
    foreach ($pane['#payment_options'] as $id => $option) {
      $gateway = $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($option->getPaymentGatewayId());
      $plugin = $gateway instanceof PaymentGatewayInterface ? $gateway->getPlugin() : NULL;
      if (!$plugin instanceof Turmite) {
        continue;
      }
      $description = $plugin->getConfiguration()['description'];
      if ($has_choice) {
        $pane['payment_method'][$id]['#description'] = ['#plain_text' => $description];
      }
      else {
        // Commerce shows no payment method when there is only one.
        $pane['commerce_turmite_description'] = [
          '#type' => 'item',
          '#title' => $plugin->getDisplayLabel(),
          '#plain_text' => $description,
          '#weight' => -10,
        ];
      }
    }
  }

}

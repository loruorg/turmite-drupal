<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite\Plugin\Commerce\PaymentType;

use Drupal\commerce_payment\Attribute\CommercePaymentType;
use Drupal\commerce_payment\Plugin\Commerce\PaymentType\PaymentTypeBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\BundleFieldDefinition;

/**
 * A payment that waits for confirmations before it is complete.
 */
#[CommercePaymentType(
  id: 'commerce_turmite',
  label: new TranslatableMarkup('Turmite'),
  workflow: 'commerce_turmite_payment',
)]
class TurmitePayment extends PaymentTypeBase {

  /**
   * {@inheritdoc}
   */
  public function buildFieldDefinitions() {
    return [
      'turmite_updated_at' => BundleFieldDefinition::create('string')
        ->setLabel($this->t('Updated in Turmite'))
        ->setDescription($this->t('The time of the last change in Turmite.')),
    ];
  }

}

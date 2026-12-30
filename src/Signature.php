<?php

declare(strict_types=1);

namespace Drupal\commerce_turmite;

/**
 * Checks the signature of an IPN.
 */
final class Signature {

  private const TOLERANCE_SECONDS = 300;

  /**
   * Checks x-turmite-signature: HMAC-SHA256(secret, "{timestamp}." + body).
   *
   * @param string $body
   *   The raw request body.
   * @param string $timestamp
   *   The value of x-turmite-timestamp.
   * @param string $header
   *   The value of x-turmite-signature: "v1=" and the hex HMAC. It can hold
   *   more than one value, separated by commas. One match is sufficient.
   * @param string $secret
   *   The IPN secret of the Turmite project.
   * @param int $now
   *   The current time.
   *
   * @return bool
   *   TRUE when a signature is correct and not older than five minutes.
   */
  public static function isValid(string $body, string $timestamp, string $header, string $secret, int $now): bool {
    $timestamp = trim($timestamp);
    if ($secret === '' || !preg_match('/^\d{1,12}$/D', $timestamp) || abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
      return FALSE;
    }

    $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    $is_valid = FALSE;
    foreach (explode(',', $header) as $value) {
      $value = trim($value);
      if (str_starts_with($value, 'v1=') && hash_equals($expected, strtolower(substr($value, 3)))) {
        $is_valid = TRUE;
      }
    }
    return $is_valid;
  }

}

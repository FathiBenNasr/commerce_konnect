<?php

namespace Drupal\commerce_konnect\Service;

/**
 * Narrows untyped values (JSON answers, order data, form values) to scalars.
 *
 * Anything that is not plainly a string or a number becomes the empty value,
 * which every check of this module refuses: an unexpected shape fails closed
 * instead of being cast into something that might match.
 */
final class Narrow {

  /**
   * A string, or '' for arrays, objects, booleans, NULL and non-finite floats.
   */
  public static function str(mixed $value): string {
    if (is_string($value)) {
      return $value;
    }
    if (is_int($value) || (is_float($value) && is_finite($value))) {
      return (string) $value;
    }
    return '';
  }

  /**
   * An integer from an int or a string of digits (optionally signed), else 0.
   */
  public static function int(mixed $value): int {
    if (is_int($value)) {
      return $value;
    }
    if (is_string($value) && preg_match('/^-?\d{1,18}$/', $value)) {
      return (int) $value;
    }
    return 0;
  }

  /**
   * The string-keyed entries of an array, or [] for anything else.
   *
   * @return array<string, mixed>
   *   The entries whose key is a string.
   */
  public static function map(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    return array_filter($value, 'is_string', ARRAY_FILTER_USE_KEY);
  }

}

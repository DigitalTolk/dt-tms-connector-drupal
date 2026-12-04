<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

final class CallbackSignature {

  public const MAX_AGE_SECONDS = 300;
  public const MAX_AHEAD_SECONDS = 60;

  public static function verify(string $header, string $body, string $connectionKey, int $now): ?int {
    if ($connectionKey === '') {
      return NULL;
    }
    $timestamp = NULL;
    $signatures = [];
    foreach (explode(',', $header) as $part) {
      [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
      if ($name === 't' && ctype_digit($value)) {
        $timestamp = (int) $value;
      }
      elseif ($name === 'v1' && $value !== '') {
        $signatures[] = strtolower($value);
      }
    }
    if ($timestamp === NULL || $signatures === [] || $now - $timestamp > self::MAX_AGE_SECONDS || $timestamp - $now > self::MAX_AHEAD_SECONDS) {
      return NULL;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $body, hash('sha256', $connectionKey, TRUE));
    foreach ($signatures as $signature) {
      if (hash_equals($expected, $signature)) {
        return $timestamp;
      }
    }
    return NULL;
  }

}

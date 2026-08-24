<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

use Drupal\Core\State\StateInterface;

/**
 * An in-memory StateInterface.
 *
 * A configured mock cannot express "written, then read back", which is the
 * only property of the key-value store the breaker actually depends on.
 * StateInterface is a framework boundary with a small, stable surface, so a
 * real implementation of it is cheap and honest; the class is final, so PHP
 * itself will report the day core adds a method.
 */
final class ArrayState implements StateInterface {

  /**
   * The store.
   *
   * @var array<string, mixed>
   */
  private array $values;

  /**
   * Values as they stood when the request began.
   *
   * @var array<string, mixed>
   */
  private array $original;

  /**
   * Keys written during the request.
   *
   * @var array<string, true>
   */
  private array $written = [];

  /**
   * Constructs an ArrayState.
   *
   * @param array<string, mixed> $values
   *   Initial contents.
   */
  public function __construct(array $values = []) {
    $this->values = $values;
    $this->original = $values;
  }

  /**
   * {@inheritdoc}
   */
  public function get($key, $default = NULL) {
    return $this->values[$key] ?? $default;
  }

  /**
   * {@inheritdoc}
   */
  public function getMultiple(array $keys) {
    $found = [];
    foreach ($keys as $key) {
      if (array_key_exists($key, $this->values)) {
        $found[$key] = $this->values[$key];
      }
    }
    return $found;
  }

  /**
   * {@inheritdoc}
   */
  public function set($key, $value) {
    $this->values[$key] = $value;
    $this->written[$key] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function setMultiple(array $data) {
    foreach ($data as $key => $value) {
      $this->set($key, $value);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete($key) {
    unset($this->values[$key]);
    $this->written[$key] = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function deleteMultiple(array $keys) {
    foreach ($keys as $key) {
      $this->delete($key);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function resetCache() {
    // Nothing is cached.
  }

  /**
   * Drupal 11.4 added this to StateInterface; Drupal 10 has no such method.
   *
   * Implementing it is harmless on 10 and required on 11, which is the
   * cheapest way to keep one double working across both.
   *
   * @param string $key
   *   The key to report on.
   *
   * @return array{value: mixed, original: mixed}|null
   *   The last and initial values, or NULL when the key was not written.
   */
  public function getValuesSetDuringRequest(string $key): ?array {
    if (!isset($this->written[$key])) {
      return NULL;
    }
    return [
      'value' => $this->values[$key] ?? NULL,
      'original' => $this->original[$key] ?? NULL,
    ];
  }

  /**
   * Everything currently stored, for assertions.
   *
   * @return array<string, mixed>
   *   The store.
   */
  public function all(): array {
    return $this->values;
  }

}

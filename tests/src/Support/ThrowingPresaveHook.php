<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

use Drupal\Core\Entity\EntityInterface;

/**
 * Stands in for the presave hook service and always fails.
 *
 * Substituted into the container so that spamtroll_entity_presave() meets a
 * throwable it cannot possibly have anticipated. It does not extend
 * EntityPresaveHook — that class is final, which is exactly the point: the
 * procedural hook must survive whatever the service layer does, including
 * being replaced by something with an entirely different shape.
 */
final class ThrowingPresaveHook {

  /**
   * Constructs the double.
   *
   * @param string $class
   *   Fully-qualified name of the throwable to raise.
   */
  public function __construct(private readonly string $class = \RuntimeException::class) {}

  /**
   * Always throws.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   Ignored.
   */
  public function handle(EntityInterface $entity): void {
    $class = $this->class;
    throw new $class('Spamtroll service exploded while screening ' . $entity->getEntityTypeId());
  }

}

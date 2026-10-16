<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * A configurable stand-in for a Drupal entity.
 *
 * Implements the union of the Drupal 10 and 11 EntityInterface methods —
 * getOriginal() and setOriginal() only exist on 11, and carrying them is
 * harmless on 10 — so the one class loads on both majors. Everything throws
 * except isNew() and getEntityTypeId(), which the knobs below drive;
 * subclasses add the entity-type methods the hook probes with
 * method_exists().
 */
class FakePresaveEntity implements EntityInterface {

  /**
   * Whether the entity counts as new.
   */
  public bool $isNew = TRUE;

  /**
   * The entity type id to report.
   */
  public string $entityTypeId = 'comment';

  /**
   * {@inheritdoc}
   */
  public function isNew() {
    return $this->isNew;
  }

  /**
   * {@inheritdoc}
   */
  public function getEntityTypeId() {
    return $this->entityTypeId;
  }

  /**
   * {@inheritdoc}
   */
  public function access(
    $operation,
    ?AccountInterface $account = NULL,
    $return_as_object = FALSE,
  ) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function addCacheContexts(array $cache_contexts) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function addCacheTags(array $cache_tags) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function addCacheableDependency($other_object) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function bundle() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(array $values = []) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function createDuplicate() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function delete() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function enforceIsNew($value = TRUE) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTagsToInvalidate() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigDependencyKey() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigDependencyName() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigTarget() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getEntityType() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getOriginal(): ?static {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getOriginalId() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function getTypedData() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function hasLinkTemplate($key) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function id() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function label() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function language() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function load($id) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function loadMultiple(?array $ids = NULL) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function mergeCacheMaxAge($max_age) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function postCreate(EntityStorageInterface $storage) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function postDelete(
    EntityStorageInterface $storage,
    array $entities,
  ) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function postLoad(
    EntityStorageInterface $storage,
    array &$entities,
  ) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function preCreate(
    EntityStorageInterface $storage,
    array &$values,
  ) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public static function preDelete(
    EntityStorageInterface $storage,
    array $entities,
  ) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function referencedEntities() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function save() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function setOriginal(?EntityInterface $original): static {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function setOriginalId($id) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function toArray() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function toLink(
    $text = NULL,
    $rel = 'canonical',
    array $options = [],
  ) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function toUrl($rel = NULL, array $options = []) {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function uriRelationships() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * {@inheritdoc}
   */
  public function uuid() {
    throw new \LogicException('Not stubbed: ' . __METHOD__);
  }

  /**
   * An owner double carrying the given address.
   *
   * @param string $email
   *   The address to report.
   *
   * @return object
   *   The owner double.
   */
  protected function ownerWithEmail(string $email): object {
    return new class($email) {

      /**
       * Constructs an owner double.
       */
      public function __construct(private readonly string $mail) {}

      /**
       * The address to report.
       */
      public function getEmail(): string {
        return $this->mail;
      }

    };
  }

  /**
   * A field double carrying the given text.
   *
   * @param string $text
   *   The field text.
   *
   * @return object
   *   The field double.
   */
  protected function fieldWithText(string $text): object {
    return new class($text) {

      /**
       * Constructs a field double.
       */
      public function __construct(private readonly string $text) {}

      /**
       * The field text.
       */
      public function getString(): string {
        return $this->text;
      }

    };
  }

}

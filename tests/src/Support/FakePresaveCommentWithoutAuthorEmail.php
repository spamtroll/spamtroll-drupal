<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

/**
 * A comment double without an author-email method.
 *
 * Covers entities that do not expose the mail field the way current comments
 * do, so the hook's method_exists() guard and owner-email fallback stay
 * pinned.
 */
final class FakePresaveCommentWithoutAuthorEmail extends FakePresaveEntity {

  /**
   * The comment author name.
   */
  public string $authorName = '';

  /**
   * The owning account's address.
   */
  public string $ownerEmail = '';

  /**
   * The comment body text.
   */
  public string $body = 'Buy cheap pills now';

  /**
   * Whether the comment was held for review.
   */
  public bool $unpublished = FALSE;

  /**
   * Constructs a comment double.
   */
  public function __construct() {
    $this->entityTypeId = 'comment';
  }

  /**
   * The comment author name.
   *
   * @return string
   *   The author name.
   */
  public function getAuthorName(): string {
    return $this->authorName;
  }

  /**
   * The owning account.
   *
   * @return object
   *   The owner double.
   */
  public function getOwner(): object {
    return $this->ownerWithEmail($this->ownerEmail);
  }

  /**
   * Whether the named field exists.
   *
   * @param string $name
   *   The field name.
   *
   * @return bool
   *   TRUE for the body field only.
   */
  public function hasField(string $name): bool {
    return $name === 'comment_body';
  }

  /**
   * Returns the named field.
   *
   * @param string $name
   *   The field name.
   *
   * @return object
   *   The field double.
   */
  public function get(string $name): object {
    return $this->fieldWithText($this->body);
  }

  /**
   * Holds the comment for review.
   */
  public function setUnpublished(): void {
    $this->unpublished = TRUE;
  }

}

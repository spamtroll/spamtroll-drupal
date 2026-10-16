<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Support;

/**
 * A user double for presave-hook tests.
 */
final class FakePresaveUser extends FakePresaveEntity {

  /**
   * The account name.
   */
  public string $accountName = '';

  /**
   * The account address.
   */
  public string $email = '';

  /**
   * Whether the account was blocked.
   */
  public bool $blocked = FALSE;

  /**
   * Constructs a user double.
   */
  public function __construct() {
    $this->entityTypeId = 'user';
  }

  /**
   * The account name.
   *
   * @return string
   *   The account name.
   */
  public function getAccountName(): string {
    return $this->accountName;
  }

  /**
   * The account address.
   *
   * @return string
   *   The account email.
   */
  public function getEmail(): string {
    return $this->email;
  }

  /**
   * Blocks the account.
   */
  public function block(): void {
    $this->blocked = TRUE;
  }

}

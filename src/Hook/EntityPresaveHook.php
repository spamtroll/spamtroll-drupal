<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\spamtroll\Service\AccessBypass;
use Drupal\spamtroll\Service\Scanner;
use Psr\Log\LoggerInterface;

/**
 * Single entry point for hook_entity_presave().
 *
 * Keeps the actual presave logic in a normal service class so it can be
 * unit-tested without bootstrapping Drupal.
 */
final class EntityPresaveHook {

  public function __construct(
    private readonly Scanner $scanner,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    private readonly AccessBypass $accessBypass,
  ) {}

  /**
   * Dispatches the entity to the right handler.
   */
  public function handle(EntityInterface $entity): void {
    if (!$entity->isNew()) {
      return;
    }

    $type = $entity->getEntityTypeId();

    if ($this->accessBypass->applies($type)) {
      return;
    }
    if ($type === 'user') {
      $this->handleUser($entity);
      return;
    }
    if ($type === 'comment') {
      $this->handleComment($entity);
    }
  }

  /**
   * Scans a brand-new user account.
   */
  private function handleUser(EntityInterface $entity): void {
    if (!$this->configFactory->get('spamtroll.settings')->get('check_user_register')) {
      return;
    }

    $username = (string) (\method_exists($entity, 'getAccountName') ? $entity->getAccountName() : '');
    $email = '';
    if (\method_exists($entity, 'getEmail')) {
      $email = (string) ($entity->getEmail() ?? '');
    }
    if ($username === '' && $email === '') {
      return;
    }

    $verdict = $this->scanner->checkUserRegistration($username, $email);

    if ($verdict->isBlocked() || $verdict->isModerated()) {
      if (\method_exists($entity, 'block')) {
        $entity->block();
      }
      $this->logger->notice('Held @kind registration for @name (@mail).', [
        '@kind' => $verdict->isBlocked() ? 'spam' : 'suspicious',
        '@name' => $username,
        '@mail' => $email,
      ]);
    }
  }

  /**
   * Scans a brand-new comment.
   */
  private function handleComment(EntityInterface $entity): void {
    if (!$this->configFactory->get('spamtroll.settings')->get('check_comments')) {
      return;
    }

    $body = $this->extractBody($entity);
    $author = (string) (\method_exists($entity, 'getAuthorName') ? $entity->getAuthorName() : '');
    $email = '';
    if (\method_exists($entity, 'getOwner')) {
      $owner = $entity->getOwner();
      if ($owner !== NULL && \method_exists($owner, 'getEmail')) {
        $email = (string) ($owner->getEmail() ?? '');
      }
    }

    $verdict = $this->scanner->checkComment($body, $author, $email);

    if (($verdict->isBlocked() || $verdict->isModerated()) && \method_exists($entity, 'setUnpublished')) {
      $entity->setUnpublished();
      $this->logger->notice('Held @kind comment by @name for review.', [
        '@kind' => $verdict->isBlocked() ? 'spam' : 'suspicious',
        '@name' => $author,
      ]);
    }
  }

  /**
   * Extracts a textual body from a comment entity.
   */
  private function extractBody(EntityInterface $entity): string {
    if (!\method_exists($entity, 'hasField') || !\method_exists($entity, 'get')) {
      return '';
    }

    $parts = [];
    foreach (['comment_body', 'subject', 'field_comment'] as $field_name) {
      if ($entity->hasField($field_name)) {
        $field = $entity->get($field_name);
        if (\method_exists($field, 'getString')) {
          $value = (string) $field->getString();
          if ($value !== '') {
            $parts[] = $value;
          }
        }
      }
    }

    return trim(implode("\n", $parts));
  }

}

<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseException;
use Psr\Log\LoggerInterface;

/**
 * Persists scan results into the spamtroll_log table.
 */
class Logger {

  private const TABLE = 'spamtroll_log';

  public function __construct(
    private readonly Connection $database,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Inserts a single log row. Failures are swallowed (fail-open).
   */
  public function log(LogEntry $entry): void {
    try {
      $this->database->insert(self::TABLE)
        ->fields([
          'created' => $entry->created ?? \time(),
          'source' => $entry->source,
          'status' => $entry->status,
          'action' => $entry->action,
          'score' => $entry->score,
          'content_hash' => $entry->contentHash,
          'ip' => $entry->ip,
          'email' => $entry->email,
          'username' => $entry->username,
          'symbols' => implode(',', $entry->symbols),
        ])
        ->execute();
    }
    catch (DatabaseException $e) {
      $this->logger->warning('Could not record Spamtroll log entry: @msg', ['@msg' => $e->getMessage()]);
    }
  }

  /**
   * Removes log rows older than $days.
   *
   * @return int
   *   Number of rows deleted.
   */
  public function cleanup(int $days): int {
    if ($days <= 0) {
      return 0;
    }

    $cutoff = \time() - ($days * 86400);

    try {
      return (int) $this->database->delete(self::TABLE)
        ->condition('created', $cutoff, '<')
        ->execute();
    }
    catch (DatabaseException $e) {
      $this->logger->warning('Could not prune Spamtroll log: @msg', ['@msg' => $e->getMessage()]);
      return 0;
    }
  }

  /**
   * Returns the most recent log rows for the admin overview page.
   *
   * @return array<int, array<string, mixed>>
   *   Rows keyed by column name.
   */
  public function recent(int $limit = 100): array {
    try {
      // fetchAll() is called without a mode on purpose: Drupal 11.2 deprecated
      // the integer \PDO::FETCH_* constants in favour of the FetchAs enum,
      // which does not exist on Drupal 10. The default mode returns stdClass
      // rows on both, so casting here is the only version-agnostic spelling.
      $rows = $this->database->select(self::TABLE, 'l')
        ->fields('l')
        ->orderBy('created', 'DESC')
        ->range(0, $limit)
        ->execute()
        ->fetchAll();
      return array_values(array_map(
        static fn ($row): array => (array) $row,
        is_array($rows) ? $rows : [],
      ));
    }
    catch (DatabaseException $e) {
      $this->logger->warning('Could not read Spamtroll log: @msg', ['@msg' => $e->getMessage()]);
      return [];
    }
  }

}

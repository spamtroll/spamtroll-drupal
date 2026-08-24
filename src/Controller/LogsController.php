<?php

declare(strict_types=1);

namespace Drupal\spamtroll\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\spamtroll\Service\Logger;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders the Spamtroll activity log.
 */
final class LogsController extends ControllerBase {

  public function __construct(
    private readonly Logger $scanLogger,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('spamtroll.logger'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Builds the log overview render array.
   *
   * @return array<string, mixed>
   *   Render array for the overview page.
   */
  public function overview(): array {
    $rows = [];
    foreach ($this->scanLogger->recent(100) as $row) {
      $rows[] = [
        $this->dateFormatter->format((int) ($row['created'] ?? 0), 'short'),
        (string) ($row['source'] ?? ''),
        (string) ($row['status'] ?? ''),
        (string) ($row['action'] ?? ''),
        sprintf('%.2f', (float) ($row['score'] ?? 0)),
        (string) ($row['ip'] ?? ''),
        (string) ($row['username'] ?? ''),
        (string) ($row['email'] ?? ''),
        (string) ($row['symbols'] ?? ''),
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        $this->t('When'),
        $this->t('Source'),
        $this->t('Status'),
        $this->t('Action'),
        $this->t('Score'),
        $this->t('IP'),
        $this->t('Username'),
        $this->t('Email'),
        $this->t('Symbols'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No Spamtroll activity has been recorded yet.'),
      '#attributes' => ['class' => ['spamtroll-log']],
    ];
  }

}

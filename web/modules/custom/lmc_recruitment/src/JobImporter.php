<?php

declare(strict_types=1);

namespace Drupal\lmc_recruitment;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Drupal\migrate\MigrateExecutable;
use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Plugin\MigrationPluginManagerInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Imports the job offers from Beetween and unpublishes the removed ones.
 */
final class JobImporter {

  /**
   * The migration that imports the offers.
   */
  public const MIGRATION_ID = 'recruitment_job';

  /**
   * After this delay, a migration left "busy" is considered as crashed.
   */
  private const STALE_AFTER = 3600;

  /**
   * State key: since when the migration has been seen busy.
   */
  private const STATE_BUSY_SINCE = 'lmc_recruitment.busy_since';

  public function __construct(
    private readonly MigrationPluginManagerInterface $migrationPluginManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StateInterface $state,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Runs the import, then unpublishes the offers no longer in the feed.
   */
  public function import(): void {
    if (empty($this->configFactory->get('lmc_recruitment.settings')->get('xml_uri'))) {
      $this->logger->error('No Beetween feed URL is configured: job offers were not imported.');
      return;
    }

    if (!$this->lock->acquire(self::MIGRATION_ID, self::STALE_AFTER)) {
      $this->logger->notice('Job offer import skipped: another import is running.');
      return;
    }

    try {
      /** @var \Drupal\migrate\Plugin\MigrationInterface $migration */
      $migration = $this->migrationPluginManager->createInstance(self::MIGRATION_ID);
      if (!$this->ensureIdle($migration)) {
        return;
      }

      // Mark every known offer as "needs update": the import sets the ones
      // still in the feed back to "imported" or "ignored", so the ones left
      // are the offers removed from Beetween.
      $migration->getIdMap()->prepareUpdate();
      $result = (new MigrateExecutable($migration))->import();

      if ($result === MigrationInterface::RESULT_COMPLETED) {
        $this->unpublishRemovedOffers($migration);
      }
      else {
        $this->logger->warning('Job offer import did not complete (result @result): removed offers were not unpublished.', ['@result' => $result]);
      }
    }
    finally {
      $this->lock->release(self::MIGRATION_ID);
    }
  }

  /**
   * Checks the migration is idle, and resets it if it was left busy.
   *
   * A migration stays busy when a run crashed, but also while another run
   * (drush migrate:import, for example) is in progress. It is only reset once
   * it has been busy for longer than self::STALE_AFTER.
   *
   * @return bool
   *   TRUE if the import can run.
   */
  private function ensureIdle(MigrationInterface $migration): bool {
    if ($migration->getStatus() === MigrationInterface::STATUS_IDLE) {
      $this->state->delete(self::STATE_BUSY_SINCE);
      return TRUE;
    }

    $now = $this->time->getRequestTime();
    $busy_since = $this->state->get(self::STATE_BUSY_SINCE);
    if ($busy_since === NULL) {
      $this->state->set(self::STATE_BUSY_SINCE, $now);
      $this->logger->notice('Job offer import skipped: the migration is busy (@status).', ['@status' => $migration->getStatusLabel()]);
      return FALSE;
    }
    if ($now - $busy_since < self::STALE_AFTER) {
      $this->logger->notice('Job offer import skipped: the migration is busy (@status).', ['@status' => $migration->getStatusLabel()]);
      return FALSE;
    }

    $this->logger->warning('Migration @id was busy (@status) for more than an hour: reset to Idle.', [
      '@id' => $migration->id(),
      '@status' => $migration->getStatusLabel(),
    ]);
    $migration->setStatus(MigrationInterface::STATUS_IDLE);
    $this->state->delete(self::STATE_BUSY_SINCE);
    return TRUE;
  }

  /**
   * Unpublishes the offers that the last import did not find in the feed.
   */
  private function unpublishRemovedOffers(MigrationInterface $migration): void {
    $id_map = $migration->getIdMap();

    $removed = [];
    foreach ($id_map->getRowsNeedingUpdate($id_map->updateCount()) as $map_row) {
      if (!empty($map_row->destid1)) {
        $removed[] = $map_row->destid1;
      }
    }

    // An empty feed most likely means a Beetween problem: keep the offers.
    if ($id_map->processedCount() === $id_map->updateCount()) {
      if ($removed) {
        $this->logger->warning('The Beetween feed returned no offer: no offer was unpublished.');
      }
      return;
    }
    if (!$removed) {
      return;
    }

    $unpublished = [];
    $storage = $this->entityTypeManager->getStorage('node');
    foreach ($storage->loadMultiple($removed) as $node) {
      if (!$node instanceof NodeInterface || !$node->isPublished()) {
        continue;
      }
      // Offers marked "unsync" are managed by hand.
      if ($node->hasField('field_job_unsync') && (bool) $node->get('field_job_unsync')->value) {
        continue;
      }
      $node->setNewRevision(TRUE);
      $node->setRevisionTranslationAffected(TRUE);
      $node->setRevisionLogMessage('Offre retirée du flux Beetween.');
      $node->setUnpublished();
      $node->set('moderation_state', 'draft');
      $node->save();
      $unpublished[] = $node->id();
    }

    if ($unpublished) {
      $this->logger->notice('Unpublished @count job offers removed from the Beetween feed: @ids', [
        '@count' => count($unpublished),
        '@ids' => implode(', ', $unpublished),
      ]);
    }
  }

}

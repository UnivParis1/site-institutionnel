<?php

declare(strict_types=1);

namespace Drupal\lmc_recruitment\Plugin\migrate\source;

use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Row;
use Drupal\migrate_plus\Plugin\migrate\source\Url;
use Drupal\node\NodeInterface;

/**
 * Job offers from the Beetween XML feed.
 *
 * The feed URL is read from the "xml_uri" key of lmc_recruitment.settings, set
 * on /admin/config/system/lmc-recruitment. It can be overridden per
 * environment in settings.php:
 * @code
 * $config['lmc_recruitment.settings']['xml_uri'] = 'https://...';
 * @endcode
 *
 * @MigrateSource(
 *   id = "recruitment_job",
 *   source_module = "lmc_recruitment",
 * )
 */
final class RecruitmentJob extends Url {

  /**
   * Coordinates of the Paris 1 sites, used instead of the feed's ones.
   */
  private const SITE_COORDINATES = [
    'Centre Panthéon' => ['48.847024300712896', '2.344046699999996'],
    'Centre Sorbonne' => ['48.84885679243756', '2.3432904982108083'],
    'Centre Saint-Charles' => ['48.842034', '2.2804506'],
    'Centre Soufflot' => ['48.8469194', '2.3421448'],
    'Centre Lhomond' => ['48.842366', '2.347564'],
    'Centre Sainte-Barbe' => ['48.847416514360475', '2.3466646533224416'],
    'Publication de la Sorbonne' => ['48.845358398059936', '2.3425018936385644'],
    'Centre Pierre-Mendès-France' => ['48.8269527', '2.3648285'],
    'Campus Royal' => ['48.837303', '2.3455667'],
    'Campus Condorcet' => ['48.908212', '2.364712'],
    'Centre Broca' => ['48.8383965', '2.3485557'],
    'Maison de la philosophie Marin-Mersenne' => ['48.8527955', '2.3352474'],
    "Maison des Sciences de l'Homme Mondes" => ['48.903179361491425', '2.2119106096799173'],
    'Centre Ulm' => ['48.8453307', '2.3458013'],
    'Centre Michelet' => ['48.8424675', '2.3360459'],
    'Centre de Bourg-la-Reine' => ['48.7785429', '2.3182475'],
    'Centre de Nogent-sur-Marne' => ['48.83445567847155', '2.4658287962548275'],
    'Carré Colbert (INHA)' => ['48.8665021', '2.3388301'],
    'Institut de Géographie' => ['48.8448147305746', '2.342448253005949'],
    'Maison des sciences économiques' => ['48.835458488823384', '2.3581823854389317'],
    'Maison internationale' => ['48.8351006', '2.3441017'],
    'Maison des Sciences de la Communication' => ['48.8354425', '2.3502799'],
    'Centre Malher' => ['48.855951', '2.3611887'],
    'Centre Censier' => ['48.8399787', '2.3542965'],
    'Campus La Chapelle' => ['48.899215742826016', '2.359420794844716'],
    'Centre Cujas' => ['48.84739925097855', '2.3454546999999875'],
  ];

  /**
   * Labels of the salary units (salary/unit).
   */
  private const SALARY_UNITS = [
    'YEAR' => 'an(s)',
    'MONTH' => 'mois',
    'WEEK' => 'semaine',
    'DAY' => 'jour',
    'HOUR' => 'heure',
  ];

  /**
   * Labels of the contract duration units (contract/durationUnit).
   */
  private const DURATION_UNITS = [
    'YEAR' => 'an',
    'MONTH' => 'mois',
    'WEEK' => 'semaine(s)',
    'DAY' => 'jour(s)',
  ];

  /**
   * Values of cf_nature_de_l_emploi, normalized.
   */
  private const JOB_TYPES = [
    'emploi ouvert aux fonctionnaires' => 'Emploi ouvert aux fonctionnaires',
    'emploi uniquement ouvert aux fonctionnaires' => 'Emploi ouvert aux fonctionnaires',
    'emploi ouvert aux contractuels' => 'Emploi ouvert aux contractuels',
    'emploi uniquement ouvert aux contractuels' => 'Emploi ouvert aux contractuels',
    'emploi ouvert aux fonctionnaires et/ou aux contractuels' => 'Emploi ouvert aux fonctionnaires et/ou aux contractuels',
  ];

  /**
   * The entity type manager.
   */
  private EntityTypeManagerInterface $entityTypeManager;

  /**
   * The module settings.
   */
  private ImmutableConfig $settings;

  /**
   * {@inheritdoc}
   */
  public static function create($container, array $configuration, $plugin_id, $plugin_definition, ?MigrationInterface $migration = NULL) {
    $settings = $container->get('config.factory')->get('lmc_recruitment.settings');
    $xml_uri = $settings->get('xml_uri');
    $configuration['urls'] = $xml_uri ? [$xml_uri] : [];

    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition, $migration);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->settings = $settings;
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function prepareRow(Row $row) {
    if ($this->isManagedLocally($row)) {
      // Record the row as "ignored" (its node is kept in the map), so that it
      // is not taken for an offer removed from the feed.
      $this->idMap->saveIdMapping($row, [], MigrateIdMapInterface::STATUS_IGNORED);
      return FALSE;
    }

    $row->setSourceProperty('_salary_range', $this->salaryRange($row));

    $experience = $row->getSourceProperty('experience');
    $row->setSourceProperty('_experience', is_numeric($experience) && (float) $experience > 0
      ? round((float) $experience) . ' an(s)'
      : NULL);

    $duration = $row->getSourceProperty('contract');
    if (is_numeric($duration) && (float) $duration > 0) {
      $unit = $row->getSourceProperty('contractUnit');
      $row->setSourceProperty('_contract_duration', $duration . ' ' . (self::DURATION_UNITS[(string) $unit] ?? 'an'));
    }
    else {
      $row->setSourceProperty('_contract_duration', NULL);
    }

    $job_type = $row->getSourceProperty('cf_nature_de_l_emploi');
    $row->setSourceProperty('cf_nature_de_l_emploi', is_string($job_type)
      ? (self::JOB_TYPES[mb_strtolower(trim($job_type))] ?? '')
      : '');

    $service = $row->getSourceProperty('service');
    if (is_array($service)) {
      $row->setSourceProperty('service', implode(' / ', $service));
    }

    // Do not rely on the coordinates of the feed for the known sites.
    $site = $row->getSourceProperty('cf_sites');
    if (is_string($site) && isset(self::SITE_COORDINATES[$site])) {
      [$latitude, $longitude] = self::SITE_COORDINATES[$site];
      $row->setSourceProperty('latitude', $latitude);
      $row->setSourceProperty('longitude', $longitude);
    }

    return parent::prepareRow($row);
  }

  /**
   * Tells whether the offer must not be updated from the feed.
   *
   * That is when it is marked "unsync", or, unless the "ignore_date" setting
   * is on, when it was changed on the site after its last change in Beetween.
   */
  private function isManagedLocally(Row $row): bool {
    $nid = $row->getIdMap()['destid1'] ?? NULL;
    if (empty($nid)) {
      return FALSE;
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $vid = $storage->getLatestRevisionId($nid);
    $node = $vid ? $storage->loadRevision($vid) : NULL;
    if (!$node instanceof NodeInterface) {
      return FALSE;
    }

    if ($node->hasField('field_job_unsync') && (bool) $node->get('field_job_unsync')->value) {
      return TRUE;
    }

    if (!$this->settings->get('ignore_date')) {
      $beetween_time = strtotime((string) $row->getSourceProperty('last_modification_date'));
      if ($beetween_time !== FALSE && $beetween_time < $node->getChangedTime()) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Builds the salary text, or NULL when the feed has no salary.
   */
  private function salaryRange(Row $row): ?string {
    $min = round((float) $row->getSourceProperty('rangeMinValue'));
    $max = round((float) $row->getSourceProperty('rangeMaxValue'));
    $unit = self::SALARY_UNITS[(string) $row->getSourceProperty('salary_unit')] ?? 'an(s)';

    if ($min > 0 && $max > 0) {
      $range = $min == $max ? $min : $min . ' à ' . $max;
    }
    elseif ($min > 0) {
      $range = 'À partir de ' . $min;
    }
    elseif ($max > 0) {
      $range = "Jusqu'à " . $max;
    }
    else {
      return NULL;
    }
    return $range . '€ brut / ' . $unit;
  }

}

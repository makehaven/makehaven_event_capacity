<?php

namespace Drupal\makehaven_event_capacity;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Component\Datetime\TimeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Provides helpers for recalculating event capacity stats.
 */
class EventCapacityUpdater {

  /**
   * Logger channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The CiviCRM service.
   *
   * @var mixed
   */
  protected $civicrm;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The mail manager.
   *
   * @var \Drupal\Core\Mail\MailManagerInterface
   */
  protected $mailManager;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * Track active updates to prevent recursion.
   *
   * @var array
   */
  protected $activeUpdates = [];

  /**
   * Constructs the updater.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param mixed $civicrm
   *   The CiviCRM service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Mail\MailManagerInterface $mail_manager
   *   The mail manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack, used to guarantee a request context when rendering
   *   the notification email from a request-less trigger (CiviCRM cron,
   *   shutdown functions, queue workers).
   */
  public function __construct(
    LoggerChannelFactoryInterface $logger_factory,
    EntityTypeManagerInterface $entity_type_manager,
    $civicrm,
    ConfigFactoryInterface $config_factory,
    MailManagerInterface $mail_manager,
    TimeInterface $time,
    RequestStack $request_stack,
  ) {
    $this->logger = $logger_factory->get('makehaven_event_capacity');
    $this->entityTypeManager = $entity_type_manager;
    $this->civicrm = $civicrm;
    $this->configFactory = $config_factory;
    $this->mailManager = $mail_manager;
    $this->time = $time;
    $this->requestStack = $request_stack;
  }

  /**
   * Check if an event is currently being updated.
   *
   * @param int $event_id
   *   The event ID.
   *
   * @return bool
   *   TRUE if updating, FALSE otherwise.
   */
  public function isEventUpdating($event_id) {
    return !empty($this->activeUpdates[$event_id]);
  }

  /**
   * Get all CiviCRM event IDs.
   *
   * @return int[]
   *   A list of event IDs.
   */
  public function getEventIds(): array {
    $this->civicrm->initialize();
    try {
      $result = civicrm_api3('Event', 'get', [
        'return' => ['id'],
        'options' => ['limit' => 0],
      ]);
    }
    catch (\Exception $e) {
      $this->logger->error('Unable to load CiviCRM events: @message', ['@message' => $e->getMessage()]);
      return [];
    }

    if (empty($result['values'])) {
      return [];
    }

    return array_map('intval', array_column($result['values'], 'id'));
  }

  /**
   * Recalculate capacity stats for the provided events.
   *
   * @param int[] $event_ids
   *   IDs to process.
   * @param callable|null $progress_callback
   *   Optional callback receiving the processed count and total.
   *
   * @return int
   *   Number of events processed.
   */
  public function updateEvents(array $event_ids, ?callable $progress_callback = NULL): int {
    $count = 0;
    $total = count($event_ids);

    foreach ($event_ids as $event_id) {
      $this->updateEvent($event_id);
      $count++;
      if ($progress_callback) {
        $progress_callback($count, $total);
      }
    }

    return $count;
  }

  /**
   * Helper function to calculate and update event capacity stats.
   *
   * @param int $event_id
   *   The CiviCRM Event ID.
   */
  public function updateEvent($event_id) {
    if (!$event_id) {
      return;
    }

    if ($this->isEventUpdating($event_id)) {
      return;
    }

    $this->activeUpdates[$event_id] = TRUE;

    // Loading/saving the civicrm_event entity runs access-controlled entity
    // queries whose cacheability check dereferences the current request. This
    // updater is frequently triggered from request-less contexts (CiviCRM cron,
    // shutdown functions registered from hook_civicrm_post), so guarantee a
    // request for the whole operation to avoid a fatal on a NULL request.
    $pushed_request = $this->pushRequestIfMissing();

    $this->civicrm->initialize();

    try {
      // 1. Get Event Details (Capacity).
      $event = civicrm_api3('Event', 'getsingle', ['id' => $event_id]);

      // If online registration is disabled, treat capacity as null (unlimited/hidden).
      if (empty($event['is_online_registration'])) {
        $max_participants = NULL;
      }
      else {
        $max_participants = isset($event['max_participants']) ? (int) $event['max_participants'] : NULL;
      }

      // 2. Get Participant Count (Registered/Counted).
      // Get statuses that count as "registered".
      $counted_statuses = \CRM_Event_PseudoConstant::participantStatus(NULL, "is_counted = 1");
      $status_ids = array_keys($counted_statuses);

      $count_params = [
        'event_id' => $event_id,
        'status_id' => ['IN' => $status_ids],
        'is_test' => 0,
      ];
      $registered_count = civicrm_api3('Participant', 'getcount', $count_params);

      // 3. Calculate Stats.
      $remaining = NULL;
      $percent = NULL;

      if ($max_participants !== NULL) {
        $remaining = $max_participants - $registered_count;

        if ($max_participants > 0) {
          $percent = ($registered_count / $max_participants) * 100;
        }
        else {
          $percent = 100;
        }
      }

      // 4. Update Drupal Entity.
      $storage = $this->entityTypeManager->getStorage('civicrm_event');
      $storage->resetCache([$event_id]);
      $entity = $storage->load($event_id);

      if ($entity) {
        $entity->set('field_civi_event_capacity', $max_participants);
        $entity->set('field_civi_event_registered', $registered_count);
        $entity->set('field_civi_event_remaining', $remaining);
        $entity->set('field_civi_event_full_pct', $percent);

        // Also update marketing status since we have the entity loaded and stats calculated.
        $this->updateMarketingStatus($entity);

        $this->saveEntityWithRetry($entity, (int) $event_id);
      }

    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to update stats for event @id: @message', [
        '@id' => $event_id,
        '@message' => $e->getMessage(),
      ]);
    }
    finally {
      if ($pushed_request) {
        $this->requestStack->pop();
      }
      unset($this->activeUpdates[$event_id]);
    }
  }

  /**
   * Update marketing status for multiple events.
   *
   * @param array $event_ids
   *   Array of entity IDs (not civi IDs, though they are usually same).
   */
  public function updateMarketingStatusMultiple(array $event_ids) {
    if (empty($event_ids)) {
      return;
    }

    // See updateEvent(): guarantee a request context for the entity
    // load/save so a request-less trigger cannot fatal on cacheability checks.
    $pushed_request = $this->pushRequestIfMissing();
    try {
      $storage = $this->entityTypeManager->getStorage('civicrm_event');
      $entities = $storage->loadMultiple($event_ids);

      foreach ($entities as $entity) {
        $this->updateMarketingStatus($entity);
        $this->saveEntityWithRetry($entity, (int) $entity->id());
      }
    }
    finally {
      if ($pushed_request) {
        $this->requestStack->pop();
      }
    }
  }

  /**
   * Stops a stats refresh from overwriting the rest of a repeating series.
   *
   * CiviCRM links repeating events through civicrm_recurring_entity. Its
   * postUpdate listener (CRM_Core_BAO_RecurringEntity::triggerUpdate) copies
   * every column except the dates - title, summary, description - from the
   * saved event onto all of its siblings whenever the saved row's mode is
   * MODE_NEXT_ALL_ENTITY (2) or MODE_ALL_ENTITY_IN_SERIES (3).
   *
   * Saving a civicrm_event entity always issues an Event.create
   * (CiviEntityStorage::doSave()), even when only the derived stat fields
   * below changed, so a purely mechanical refresh is enough to fire that
   * cascade. Cron refreshes every upcoming event, so one mode 2/3 row
   * silently flattens hand-written per-occurrence listings on the next cron
   * run - this wiped the Second Sundays listings twice in 2026. Staff here
   * write each occurrence separately, so pin the row to this-event-only
   * before we save.
   *
   * @param int $event_id
   *   The CiviCRM event ID about to be saved.
   */
  protected function preventRecurringCascade(int $event_id): void {
    if (!$event_id) {
      return;
    }

    try {
      $this->civicrm->initialize();

      $params = [
        1 => [\CRM_Core_BAO_RecurringEntity::MODE_THIS_ENTITY_ONLY, 'Integer'],
        2 => [$event_id, 'Integer'],
        3 => ['civicrm_event', 'String'],
      ];

      $mode = \CRM_Core_DAO::singleValueQuery(
        'SELECT mode FROM civicrm_recurring_entity WHERE entity_table = %3 AND entity_id = %2',
        $params
      );

      // Not part of a series, or already safe.
      if ($mode === NULL || (int) $mode === \CRM_Core_BAO_RecurringEntity::MODE_THIS_ENTITY_ONLY) {
        return;
      }

      \CRM_Core_DAO::executeQuery(
        'UPDATE civicrm_recurring_entity SET mode = %1 WHERE entity_table = %3 AND entity_id = %2',
        $params
      );

      $this->logger->warning(
        'Event @id was set to cascade edits across its repeating series (mode @mode). Pinned it to this-event-only so refreshing its stats cannot overwrite the sibling listings.',
        ['@id' => $event_id, '@mode' => $mode]
      );
    }
    catch (\Throwable $e) {
      // The guard must never block the refresh it protects.
      $this->logger->error('Could not check the repeating-series mode for event @id: @message', [
        '@id' => $event_id,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Save an entity with retries for transient database lock conflicts.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to save.
   * @param int $event_id
   *   Event ID for logging context.
   * @param int $max_attempts
   *   Maximum save attempts.
   */
  protected function saveEntityWithRetry(EntityInterface $entity, int $event_id, int $max_attempts = 3): void {
    $this->preventRecurringCascade($event_id);

    for ($attempt = 1; $attempt <= $max_attempts; $attempt++) {
      try {
        $entity->save();
        return;
      }
      catch (\Throwable $e) {
        if (!$this->isRetryableDatabaseError($e) || $attempt >= $max_attempts) {
          throw $e;
        }

        $this->logger->warning(
          'Transient DB lock while saving event @id (attempt @attempt/@max). Retrying. Error: @message',
          [
            '@id' => $event_id,
            '@attempt' => $attempt,
            '@max' => $max_attempts,
            '@message' => $e->getMessage(),
          ]
        );

        // Brief linear backoff gives the conflicting transaction time to finish.
        usleep(200000 * $attempt);
      }
    }
  }

  /**
   * Determine if an exception looks like a transient DB lock conflict.
   */
  protected function isRetryableDatabaseError(\Throwable $e): bool {
    $message = $e->getMessage();
    return strpos($message, 'SQLSTATE[40001]') !== FALSE
      || strpos($message, 'Deadlock found when trying to get lock') !== FALSE
      || strpos($message, 'Lock wait timeout exceeded') !== FALSE;
  }

  /**
   * Update the marketing status fields on the entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The civicrm_event entity.
   */
  public function updateMarketingStatus(EntityInterface $entity) {
    // Ensure we have necessary fields.
    if (!$entity->hasField('field_me_marketing_status') || !$entity->hasField('field_civi_event_full_pct') || !$entity->hasField('start_date')) {
      return;
    }

    $config = $this->configFactory->get('makehaven_event_capacity.settings');

    // Get Stats. A NULL percent means the event has no capacity limit (or no
    // online registration), so there is nothing to be "under" - see
    // shouldSendLowCapacityWarning().
    $pct_full = $entity->get('field_civi_event_full_pct')->value;
    $capacity = $entity->hasField('field_civi_event_capacity') ? $entity->get('field_civi_event_capacity')->value : NULL;

    // Get Start Date.
    $start_date_str = $entity->get('start_date')->value;
    if (empty($start_date_str)) {
      return;
    }
    $start_timestamp = strtotime($start_date_str);
    $now = $this->time->getRequestTime();
    $seconds_until_start = $start_timestamp - $now;
    $days_until_start = $seconds_until_start / 86400;
    $hours_until_start = $seconds_until_start / 3600;

    // Seat-fill rules (2026-09-29): an in-scope class under the run threshold
    // inside the help-it-run window is "at risk" and says so; nothing else
    // gets a public marketing banner. The old Early Bird (10%) and Flash Sale
    // (25%) statuses promised discounts that no price set or code ever gave,
    // and Flash Sale fired on exactly the classes that should not be
    // discounted. The real discount is the opt-in member deal
    // (SeatFillService), which is emailed, not shown on the page.
    $status = \Drupal::service('makehaven_event_capacity.seat_fill')->marketingStatus(
      (int) $entity->id(),
      (int) ($entity->get('event_type_id')->target_id ?? $entity->get('event_type_id')->value ?? 0),
      (string) $entity->label(),
      $entity->hasField('field_civi_event_capacity') ? (int) $entity->get('field_civi_event_capacity')->value : NULL,
      $start_timestamp
    );
    $discount = 0;
    $notif_hours = $config->get('marketing_notification_hours') ?? 48;

    $entity->set('field_me_marketing_status', $status);
    $entity->set('field_me_marketing_discount', $discount);

    // Notifications Check: a capped event under 50% full that starts within
    // the notification window, warned once per event.
    $already_notified = $entity->hasField('field_me_low_cap_notified') && (bool) $entity->get('field_me_low_cap_notified')->value;
    if (static::shouldSendLowCapacityWarning($capacity, $pct_full, $hours_until_start, (float) $notif_hours, $already_notified)) {
      // A notification failure must never abort the capacity-stat save that
      // follows in updateEvent(); isolate it and continue. It is still an
      // error: the warning to education staff did not go out.
      try {
        $this->checkLowCapacityWarning($entity, (float) $pct_full, $start_date_str);
      }
      catch (\Throwable $e) {
        $this->logger->error('Low-capacity warning failed for event @id: @message', [
          '@id' => $entity->id(),
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Decides whether an event should trigger the low-enrolment warning.
   *
   * Only capped events can be "under 50% full". Unlimited events - meetups,
   * open houses, community nights, and events without online registration -
   * store a NULL capacity and NULL percent. They used to be treated as 0%
   * full, so every one of them hit the warning inside the window and then
   * fatalled rendering a NULL capacity into the email (343 failures on live,
   * 2026-09-23 to 10-11, retried on every refresh because the flag was never
   * set).
   *
   * @param int|string|null $capacity
   *   Max participants, or NULL when unlimited.
   * @param float|string|null $pct_full
   *   Percent full, or NULL when unlimited.
   * @param float $hours_until_start
   *   Hours until the event starts (negative once it has started).
   * @param float $window_hours
   *   The notification window, in hours.
   * @param bool $already_notified
   *   Whether this event has already been warned about.
   *
   * @return bool
   *   TRUE when the warning should be sent now.
   */
  public static function shouldSendLowCapacityWarning($capacity, $pct_full, float $hours_until_start, float $window_hours, bool $already_notified): bool {
    if ($already_notified) {
      return FALSE;
    }
    if ($capacity === NULL || $capacity === '' || (int) $capacity <= 0 || $pct_full === NULL || $pct_full === '') {
      return FALSE;
    }
    if ($hours_until_start <= 0 || $hours_until_start > $window_hours) {
      return FALSE;
    }
    return (float) $pct_full < 50;
  }

  /**
   * Send low capacity warning if not already sent.
   */
  protected function checkLowCapacityWarning(EntityInterface $entity, $pct_full, $start_date_str) {
    if ($entity->get('field_me_low_cap_notified')->value) {
      return;
    }

    $config = $this->configFactory->get('makehaven_event_capacity.settings');
    $to = $config->get('marketing_notification_email');
    if (empty($to)) {
      return;
    }

    // Build the event link from the configured base URL so it is correct even
    // when generated from a request-less context (the router request context
    // resolves to a placeholder host there). The caller (updateEvent /
    // updateMarketingStatusMultiple) has already guaranteed a request on the
    // stack, so the mail render will not fatal.
    $base_url = rtrim((string) ($config->get('site_base_url') ?: 'https://www.makehaven.org'), '/');
    // Every placeholder value must be a string: FormattableMarkup passes them
    // to Html::escape(), which throws a TypeError on NULL.
    $params = [
      'event_title' => (string) $entity->label(),
      'registered' => (string) (int) $entity->get('field_civi_event_registered')->value,
      'capacity' => (string) (int) $entity->get('field_civi_event_capacity')->value,
      'percent' => (float) $pct_full,
      'hours' => (string) (int) ($config->get('marketing_notification_hours') ?? 48),
      'start_date' => (string) $start_date_str,
      'link' => $base_url . $entity->toUrl('canonical')->toString(),
      'cancel_link' => $base_url . '/admin/makerspace/class-cancel?event=' . (int) $entity->id(),
    ];
    $result = $this->mailManager->mail('makehaven_event_capacity', 'low_capacity_warning', $to, 'en', $params);

    // Mark as notified only after a successful send, so a failed send does not
    // suppress a later retry.
    if (empty($result['result'])) {
      $this->logger->error('Low-capacity warning for event @id was not sent: the mail system reported a failure.', [
        '@id' => $entity->id(),
      ]);
      return;
    }
    $entity->set('field_me_low_cap_notified', TRUE);
    $this->logger->notice('Low-capacity warning sent for event @id (@registered/@capacity).', [
      '@id' => $entity->id(),
      '@registered' => $params['registered'],
      '@capacity' => $params['capacity'],
    ]);
  }

  /**
   * Pushes a synthetic request onto the stack when none is active.
   *
   * Several triggers (CiviCRM cron, shutdown functions registered from
   * hook_civicrm_post, queue workers) invoke the updater with no active
   * request. Access-controlled entity queries and mail rendering then
   * dereference the current request (e.g. $request->isMethodCacheable()) and
   * fatal on NULL. Callers must pop the request when this returns TRUE.
   *
   * @return bool
   *   TRUE if a request was pushed (and must be popped), FALSE if one already
   *   existed.
   */
  protected function pushRequestIfMissing(): bool {
    if ($this->requestStack->getCurrentRequest() !== NULL) {
      return FALSE;
    }

    $base_url = rtrim((string) ($this->configFactory->get('makehaven_event_capacity.settings')->get('site_base_url') ?: 'https://www.makehaven.org'), '/');
    $this->requestStack->push(Request::create($base_url ?: 'https://www.makehaven.org'));
    return TRUE;
  }

}

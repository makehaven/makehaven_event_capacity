<?php

namespace Drupal\makehaven_event_capacity;

use Drupal\civicrm\Civicrm;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\State\StateInterface;

/**
 * Releases the seat of a class registration whose card payment failed.
 *
 * With an on-site processor such as Stripe, CiviCRM saves an online
 * registration as Registered before it charges the card. When the card is
 * declined, the form sends the person back with "Your card was declined" and
 * leaves the Registered row behind. Stripe's charge.failed webhook then marks
 * only the contribution Failed. On 2026-11-24 that held a $104 workshop seat,
 * with an active door code, for someone who had paid nothing. Staff found out
 * only because the person wrote in (Ashley, 2026-11-25).
 *
 * When a contribution turns Failed, each registration it was paying for that
 * is still Registered and has no other payment goes to Cancelled. The seat
 * opens, event_access_unifi revokes the door code on the status change, and
 * the person can register again (a counted registration blocks a second one
 * for the same contact). Cancelled rather than "Pending from incomplete
 * transaction": the hourly Update Participant Statuses job expires pending
 * rows and emails the person an expiry notice.
 *
 * events@ is told an hour later, unless by then the person has registered
 * again.
 */
class FailedPaymentRegistration {

  /**
   * State key: notices waiting to go to staff, keyed by contribution id.
   */
  public const STATE_KEY = 'makehaven_event_capacity.failed_payment_notices';

  /**
   * Recipient when failed_payment_notification_email is not set.
   */
  public const DEFAULT_TO = 'events@makehaven.org';

  /**
   * Seconds to wait before telling staff, so a retry that works is not news.
   */
  public const NOTICE_DELAY = 3600;

  /**
   * A notice that still cannot be sent after this long is dropped and logged.
   */
  public const NOTICE_GIVE_UP = 86400;

  /**
   * Contribution statuses meaning money was taken for the registration.
   */
  public const PAID_STATUSES = ['Completed', 'Partially paid', 'Refunded', 'Pending refund'];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected MailManagerInterface $mailManager,
    protected TimeInterface $time,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected Civicrm $civicrm,
  ) {}

  /**
   * Whether a registration should lose its seat.
   *
   * @param string $participant_status
   *   Participant status name.
   * @param bool $is_test
   *   Whether the registration is a test.
   * @param string[] $payment_statuses
   *   Status names of every contribution linked to the registration (for an
   *   additional participant, those of the person who registered them).
   */
  public static function shouldRelease(string $participant_status, bool $is_test, array $payment_statuses): bool {
    // Attended, Partially paid, waitlist and pending rows are left alone:
    // staff may have taken payment another way, and none of them came from
    // the declined-card path.
    if ($is_test || $participant_status !== 'Registered') {
      return FALSE;
    }
    if (!in_array('Failed', $payment_statuses, TRUE)) {
      return FALSE;
    }
    return !array_intersect($payment_statuses, self::PAID_STATUSES);
  }

  /**
   * Cancels the registrations a failed contribution leaves holding a seat.
   *
   * @return int[]
   *   Participant ids moved to Cancelled.
   */
  public function handleFailedContribution(int $contribution_id): array {
    $logger = $this->loggerFactory->get('makehaven_event_capacity');
    $this->civicrm->initialize();

    $contribution = civicrm_api4('Contribution', 'get', [
      'select' => ['id', 'contribution_status_id:name', 'total_amount', 'cancel_reason', 'is_test'],
      'where' => [['id', '=', $contribution_id]],
      'checkPermissions' => FALSE,
    ])->first();
    if (!$contribution || $contribution['contribution_status_id:name'] !== 'Failed') {
      return [];
    }

    // ParticipantPayment has no API4 entity (CiviCRM 6.20); API3 has it.
    $primary_ids = array_column(civicrm_api3('ParticipantPayment', 'get', [
      'contribution_id' => $contribution_id,
      'return' => ['participant_id'],
      'options' => ['limit' => 0],
      'check_permissions' => 0,
    ])['values'] ?? [], 'participant_id');
    $primary_ids = array_values(array_unique(array_map('intval', $primary_ids)));
    if (!$primary_ids) {
      return [];
    }

    // Every payment on each primary registration, not just this one: a
    // second attempt that worked is linked to the same registration when
    // staff record it by hand.
    $links = civicrm_api3('ParticipantPayment', 'get', [
      'participant_id' => ['IN' => $primary_ids],
      'return' => ['participant_id', 'contribution_id'],
      'options' => ['limit' => 0],
      'check_permissions' => 0,
    ])['values'] ?? [];
    $status_by_contribution = [];
    $contribution_ids = array_values(array_unique(array_map('intval', array_column($links, 'contribution_id'))));
    if ($contribution_ids) {
      $rows = civicrm_api4('Contribution', 'get', [
        'select' => ['id', 'contribution_status_id:name'],
        'where' => [['id', 'IN', $contribution_ids]],
        'checkPermissions' => FALSE,
      ]);
      foreach ($rows as $row) {
        $status_by_contribution[(int) $row['id']] = (string) $row['contribution_status_id:name'];
      }
    }
    $payment_statuses = [];
    foreach ($links as $link) {
      $payment_statuses[(int) $link['participant_id']][] = $status_by_contribution[(int) $link['contribution_id']] ?? '';
    }

    $participants = civicrm_api4('Participant', 'get', [
      'select' => [
        'id', 'contact_id', 'event_id', 'registered_by_id', 'is_test', 'status_id:name',
        'contact_id.display_name', 'contact_id.email_primary.email',
        'event_id.title', 'event_id.start_date',
      ],
      'where' => [
        ['OR', [['id', 'IN', $primary_ids], ['registered_by_id', 'IN', $primary_ids]]],
      ],
      'checkPermissions' => FALSE,
    ]);

    $released = [];
    $notice = NULL;
    foreach ($participants as $p) {
      $pid = (int) $p['id'];
      $primary = (int) ($p['registered_by_id'] ?: $pid);
      if (!self::shouldRelease((string) $p['status_id:name'], (bool) $p['is_test'], $payment_statuses[$primary] ?? [])) {
        continue;
      }
      try {
        civicrm_api4('Participant', 'update', [
          'values' => ['status_id:name' => 'Cancelled'],
          'where' => [['id', '=', $pid]],
          'checkPermissions' => FALSE,
        ]);
      }
      catch (\Throwable $e) {
        $logger->error('Failed card payment @c: could not cancel registration @p: @m', [
          '@c' => $contribution_id,
          '@p' => $pid,
          '@m' => $e->getMessage(),
        ]);
        continue;
      }
      $released[] = $pid;
      $logger->notice('Registration cancelled after a failed card payment: @name, "@title" (participant @p, contribution @c, @reason).', [
        '@name' => (string) $p['contact_id.display_name'],
        '@title' => (string) $p['event_id.title'],
        '@p' => $pid,
        '@c' => $contribution_id,
        '@reason' => (string) ($contribution['cancel_reason'] ?: 'no reason given'),
      ]);
      $this->recordActivity($p, $contribution);

      $notice ??= [
        'queued' => $this->time->getRequestTime(),
        'event_id' => (int) $p['event_id'],
        'event_title' => (string) $p['event_id.title'],
        'event_start' => (string) $p['event_id.start_date'],
        'amount' => (float) $contribution['total_amount'],
        'reason' => (string) ($contribution['cancel_reason'] ?? ''),
        'participants' => [],
      ];
      $notice['participants'][$pid] = [
        'contact_id' => (int) $p['contact_id'],
        'name' => (string) $p['contact_id.display_name'],
        'email' => (string) ($p['contact_id.email_primary.email'] ?? ''),
      ];
    }

    if ($notice) {
      $notices = (array) $this->state->get(self::STATE_KEY, []);
      $notices[$contribution_id] = $notice;
      $this->state->set(self::STATE_KEY, $notices);
    }
    return $released;
  }

  /**
   * Notes on the contact why the registration was cancelled.
   */
  protected function recordActivity(array $p, array $contribution): void {
    try {
      civicrm_api4('Activity', 'create', [
        'values' => [
          'activity_type_id:name' => 'Failed Payment',
          'subject' => sprintf('Card declined: registration for %s cancelled', $p['event_id.title']),
          'details' => sprintf('The card payment of $%s was declined (%s). The registration was cancelled automatically, so the seat and door code were released.', number_format((float) $contribution['total_amount'], 2), $contribution['cancel_reason'] ?: 'no reason given'),
          'source_record_id' => (int) $contribution['id'],
          'source_contact_id' => (int) $p['contact_id'],
          'target_contact_id' => [(int) $p['contact_id']],
          'status_id:name' => 'Completed',
        ],
        'checkPermissions' => FALSE,
      ]);
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('makehaven_event_capacity')->warning('Failed card payment @c: activity not recorded: @m', [
        '@c' => (int) $contribution['id'],
        '@m' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Emails events@ about cancellations at least an hour old (from cron).
   *
   * @return int
   *   Emails sent.
   */
  public function sendDueNotices(): int {
    $notices = (array) $this->state->get(self::STATE_KEY, []);
    if (!$notices) {
      return 0;
    }
    $logger = $this->loggerFactory->get('makehaven_event_capacity');
    $now = $this->time->getRequestTime();
    $config = $this->configFactory->get('makehaven_event_capacity.settings');
    $to = trim((string) ($config->get('failed_payment_notification_email') ?: self::DEFAULT_TO));
    $base_url = rtrim((string) ($config->get('site_base_url') ?: 'https://www.makehaven.org'), '/');
    $sent = 0;

    foreach ($notices as $contribution_id => $notice) {
      $age = $now - (int) ($notice['queued'] ?? 0);
      if ($age < self::NOTICE_DELAY) {
        continue;
      }
      $people = [];
      foreach ((array) ($notice['participants'] ?? []) as $pid => $person) {
        if ($this->registeredAgain((int) $notice['event_id'], (int) $pid, (int) $person['contact_id'], (string) $person['email'])) {
          $logger->info('Failed card payment @c: @name registered again for "@title"; staff not emailed.', [
            '@c' => $contribution_id,
            '@name' => $person['name'],
            '@title' => $notice['event_title'],
          ]);
          continue;
        }
        $people[$pid] = $person;
      }
      if (!$people) {
        unset($notices[$contribution_id]);
        continue;
      }

      $params = self::mailParams($notice, $people, $base_url);
      $result = $this->mailManager->mail('makehaven_event_capacity', 'failed_payment_registration', $to, 'en', $params);
      if (!empty($result['result'])) {
        $sent++;
        unset($notices[$contribution_id]);
      }
      elseif ($age > self::NOTICE_GIVE_UP) {
        $logger->error('Failed card payment @c: gave up emailing @to about "@title".', [
          '@c' => $contribution_id,
          '@to' => $to,
          '@title' => $notice['event_title'],
        ]);
        unset($notices[$contribution_id]);
      }
    }
    $this->state->set(self::STATE_KEY, $notices);
    return $sent;
  }

  /**
   * Whether the person now holds a counted registration for the event.
   */
  protected function registeredAgain(int $event_id, int $pid, int $contact_id, string $email): bool {
    $this->civicrm->initialize();
    $who = [['contact_id', '=', $contact_id]];
    if ($email !== '') {
      // A retry often comes in as a new contact (a different spelling or
      // email gets past the duplicate check).
      $who[] = ['contact_id.email_primary.email', '=', $email];
    }
    $count = civicrm_api4('Participant', 'get', [
      'select' => ['row_count'],
      'where' => [
        ['event_id', '=', $event_id],
        ['id', '!=', $pid],
        ['is_test', '=', FALSE],
        ['status_id.is_counted', '=', TRUE],
        ['OR', $who],
      ],
      'checkPermissions' => FALSE,
    ])->countMatched();
    return $count > 0;
  }

  /**
   * Values for the staff email.
   */
  public static function mailParams(array $notice, array $people, string $base_url): array {
    $lines = [];
    foreach ($people as $pid => $person) {
      $lines[] = sprintf('%s%s: %s/civicrm/contact/view/participant?reset=1&action=view&id=%d&cid=%d',
        $person['name'] ?: 'Unnamed contact',
        $person['email'] ? ' (' . $person['email'] . ')' : '',
        $base_url,
        (int) $pid,
        (int) $person['contact_id']
      );
    }
    $first = reset($people);
    $start = strtotime((string) ($notice['event_start'] ?? ''));
    return [
      'name' => (string) ($first['name'] ?? ''),
      'event_title' => (string) ($notice['event_title'] ?? ''),
      'event_date' => $start ? date('D M j, g:ia', $start) : '',
      'amount' => '$' . number_format((float) ($notice['amount'] ?? 0), 2),
      'reason' => (string) (($notice['reason'] ?? '') ?: 'no reason given'),
      'people' => $lines,
      'event_link' => $base_url . '/civicrm/event/search?reset=1&force=1&event=' . (int) ($notice['event_id'] ?? 0),
    ];
  }

}

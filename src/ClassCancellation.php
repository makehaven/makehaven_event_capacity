<?php

namespace Drupal\makehaven_event_capacity;

use Drupal\civicrm\Civicrm;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;

/**
 * Cancels a class MakeHaven calls off and refunds everyone at once.
 *
 * Before this, staff switched the event off and refunded people one at a time
 * from each payment; a 2026-12-01 look-back of 27 cancelled classes found
 * registrations left "Registered" after their money was refunded, and the
 * policy page promised a full refund when we cancel (low enrollment, weather).
 *
 * The refund rules are SelfCancelRefund::decide() with the timing taken out:
 * when we cancel, everyone is owed their money. One payment for a group is
 * refunded whole when the whole group is in this class. Anything not plain is
 * cancelled and listed for events@ to refund by hand.
 */
class ClassCancellation {

  /**
   * Participant status classes that hold or wait for a seat.
   */
  public const ACTIVE_CLASSES = ['Positive', 'Pending', 'Waiting'];

  /**
   * Suggested messages, by reason.
   */
  public const REASONS = [
    'low_enrollment' => ['label' => 'Not enough people signed up', 'message' => 'Not enough people signed up for it to run.'],
    'weather' => ['label' => 'Weather closing', 'message' => 'MakeHaven is closed for weather that day.'],
    'instructor' => ['label' => 'The instructor cannot teach it', 'message' => 'The instructor is no longer able to teach it on that date.'],
    'other' => ['label' => 'Something else', 'message' => ''],
  ];

  public function __construct(
    protected SelfCancelRefund $refunds,
    protected ConfigFactoryInterface $configFactory,
    protected MailManagerInterface $mailManager,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected Civicrm $civicrm,
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The event's title, start and status.
   */
  public function event(int $event_id): ?array {
    $this->civicrm->initialize();
    return civicrm_api4('Event', 'get', [
      'select' => ['id', 'title', 'start_date', 'is_active', 'is_template'],
      'where' => [['id', '=', $event_id]],
      'checkPermissions' => FALSE,
    ])->first();
  }

  /**
   * What cancelling the class would do, one group per payer.
   *
   * @return array[]
   *   Each: payer_id, people (pid => [name, email, status, contact_id]),
   *   decision (from SelfCancelRefund::decide), payment_id, contribution_id.
   */
  public function plan(int $event_id): array {
    $this->civicrm->initialize();
    $rows = civicrm_api4('Participant', 'get', [
      'select' => [
        'id', 'contact_id', 'registered_by_id', 'status_id:label',
        'contact_id.display_name', 'contact_id.first_name', 'contact_id.email_primary.email',
      ],
      'where' => [
        ['event_id', '=', $event_id],
        ['is_test', '=', FALSE],
        ['status_id.class', 'IN', self::ACTIVE_CLASSES],
      ],
      'orderBy' => ['id' => 'ASC'],
      'checkPermissions' => FALSE,
    ]);
    // Group by the contribution that paid: an additional participant goes
    // with the person who registered them, and two registrations linked to
    // one contribution are one refund, not two.
    $payer_of = [];
    foreach ($rows as $row) {
      $payer_of[(int) $row['id']] = (int) ($row['registered_by_id'] ?: $row['id']);
    }
    $contribution_of = [];
    if ($payer_of) {
      $links = civicrm_api3('ParticipantPayment', 'get', [
        'participant_id' => ['IN' => array_values(array_unique($payer_of))],
        'return' => ['participant_id', 'contribution_id'],
        'options' => ['limit' => 0, 'sort' => 'contribution_id ASC'],
        'check_permissions' => 0,
      ])['values'] ?? [];
      foreach ($links as $link) {
        $contribution_of[(int) $link['participant_id']] ??= (int) $link['contribution_id'];
      }
    }
    $groups = [];
    foreach ($rows as $row) {
      $pid = (int) $row['id'];
      $payer = $payer_of[$pid];
      $key = isset($contribution_of[$payer]) ? 'c' . $contribution_of[$payer] : 'p' . $payer;
      // The payer is the lowest-numbered registration the contribution
      // belongs to (the first one created).
      $groups[$key]['payer'] = min($groups[$key]['payer'] ?? PHP_INT_MAX, $payer);
      $groups[$key]['people'][$pid] = [
        'contact_id' => (int) $row['contact_id'],
        'name' => (string) ($row['contact_id.display_name'] ?: 'Unnamed contact'),
        'first_name' => (string) ($row['contact_id.first_name'] ?? ''),
        'email' => (string) ($row['contact_id.email_primary.email'] ?? ''),
        'status' => (string) $row['status_id:label'],
      ];
    }

    $plan = [];
    foreach ($groups as $group) {
      $payer = $group['payer'];
      $facts = $this->refunds->facts($payer) ?? [];
      $plan[] = [
        'payer_id' => $payer,
        'people' => $group['people'],
        'decision' => self::decideForGroup($facts, count($group['people']), isset($group['people'][$payer])),
        'payment_id' => (int) ($facts['payments'][0]['id'] ?? 0),
        'contribution_id' => (int) ($facts['contribution_id'] ?? 0),
      ];
    }
    return $plan;
  }

  /**
   * The refund decision for a group when MakeHaven cancels the class.
   *
   * @param array $facts
   *   SelfCancelRefund::facts() for the payer.
   * @param int $group_size
   *   Active registrations in this class that the payer paid for.
   * @param bool $payer_active
   *   Whether the payer's own registration is among them.
   */
  public static function decideForGroup(array $facts, int $group_size, bool $payer_active): array {
    if (!$facts) {
      return ['outcome' => SelfCancelRefund::NOTHING_PAID, 'reason' => 'no payment found', 'amount' => 0.0];
    }
    // We cancelled, so timing never matters.
    $facts['hours_before_start'] = (float) ($facts['refund_hours'] ?? 0);
    $on_payment = (int) ($facts['participant_count'] ?? 0);
    // A group payment is refunded whole only when everyone it paid for is
    // being cancelled now; if the payer cancelled earlier, part is not ours
    // to refund automatically.
    if ($payer_active && $on_payment > 0 && $group_size === $on_payment) {
      $facts['participant_count'] = 1;
    }
    $decision = SelfCancelRefund::decide($facts);
    if ($decision['outcome'] === SelfCancelRefund::STAFF && !$payer_active) {
      $decision['reason'] = 'the person who paid had already cancelled; part of their payment may be owed';
    }
    return $decision;
  }

  /**
   * Totals for the confirmation page.
   */
  public static function summarize(array $plan): array {
    $sum = ['people' => 0, 'refund_count' => 0, 'refund_total' => 0.0, 'staff_count' => 0, 'staff_total' => 0.0];
    foreach ($plan as $group) {
      $sum['people'] += count($group['people']);
      $d = $group['decision'];
      if ($d['outcome'] === SelfCancelRefund::REFUND) {
        $sum['refund_count']++;
        $sum['refund_total'] += $d['amount'];
      }
      elseif ($d['outcome'] === SelfCancelRefund::STAFF) {
        $sum['staff_count']++;
        $sum['staff_total'] += $d['amount'];
      }
    }
    return $sum;
  }

  /**
   * Cancels the class: refunds, cancels registrations, emails, closes.
   *
   * @param int $event_id
   *   The CiviCRM event.
   * @param string $message
   *   Why, in a sentence, for the people registered.
   * @param bool $email_people
   *   Send each person the cancellation email.
   * @param bool $close_event
   *   Switch the event off so it leaves the website.
   *
   * @return array
   *   Groups as in plan(), each with 'result' (refunded|staff|cancelled|failed).
   */
  public function cancel(int $event_id, string $message, bool $email_people, bool $close_event): array {
    $logger = $this->loggerFactory->get('makehaven_event_capacity');
    $event = $this->event($event_id);
    if (!$event) {
      return [];
    }
    $plan = $this->plan($event_id);
    foreach ($plan as &$group) {
      $pids = array_keys($group['people']);
      $d = $group['decision'];
      $group['result'] = 'cancelled';
      if ($d['outcome'] === SelfCancelRefund::REFUND && $group['payment_id']) {
        try {
          // Refunds through Stripe, records it, and cancels the registrations.
          civicrm_api4('PaymentMJW', 'refund', [
            'paymentID' => $group['payment_id'],
            'refundAmount' => $d['amount'],
            'participantIDs' => $pids,
            'checkPermissions' => FALSE,
          ]);
          $group['result'] = 'refunded';
        }
        catch (\Throwable $e) {
          $logger->error('Class cancellation @e: refund failed for contribution @c: @m', [
            '@e' => $event_id,
            '@c' => $group['contribution_id'],
            '@m' => $e->getMessage(),
          ]);
          $group['decision'] = ['outcome' => SelfCancelRefund::STAFF, 'reason' => 'the automatic refund failed: ' . $e->getMessage(), 'amount' => $d['amount']];
        }
      }
      if ($group['result'] !== 'refunded') {
        try {
          civicrm_api4('Participant', 'update', [
            'values' => ['status_id:name' => 'Cancelled'],
            'where' => [['id', 'IN', $pids]],
            'checkPermissions' => FALSE,
          ]);
          $group['result'] = $group['decision']['outcome'] === SelfCancelRefund::STAFF ? 'staff' : 'cancelled';
        }
        catch (\Throwable $e) {
          $logger->error('Class cancellation @e: could not cancel @p: @m', [
            '@e' => $event_id,
            '@p' => implode(',', $pids),
            '@m' => $e->getMessage(),
          ]);
          $group['result'] = 'failed';
          continue;
        }
      }
      $this->recordActivities($event, $group, $message);
      if ($email_people) {
        $this->emailPeople($event, $group, $message);
      }
    }
    unset($group);

    if ($close_event) {
      $this->closeEvent($event_id);
    }
    $this->emailStaff($event, $plan, $message, $close_event);
    $sum = self::summarize(array_filter($plan, static fn($g) => $g['result'] === 'refunded'));
    $logger->notice('Class cancelled: "@title" (event @e), @n registrations, @r card refunds ($@t).', [
      '@title' => $event['title'],
      '@e' => $event_id,
      '@n' => array_sum(array_map(static fn($g) => count($g['people']), $plan)),
      '@r' => $sum['refund_count'],
      '@t' => number_format($sum['refund_total'], 2),
    ]);
    return $plan;
  }

  /**
   * Switches the event off without an API save.
   *
   * An API save of an event can cascade through a recurring series (the
   * Second Sundays incident, 2026-08), so one column by SQL, then the caches.
   */
  protected function closeEvent(int $event_id): void {
    $this->database->update('civicrm_event')
      ->fields(['is_active' => 0])
      ->condition('id', $event_id)
      ->execute();
    try {
      $this->entityTypeManager->getStorage('civicrm_event')->resetCache([$event_id]);
    }
    catch (\Throwable $e) {
      // The CiviCRM entity type may be absent in some environments.
    }
    \Drupal\Core\Cache\Cache::invalidateTags(['civicrm_event:' . $event_id, 'civicrm_event_list']);
  }

  /**
   * One activity per registration, saying what happened to the money.
   */
  protected function recordActivities(array $event, array $group, string $message): void {
    $amount = number_format((float) $group['decision']['amount'], 2);
    $money = match ($group['result']) {
      'refunded' => "Refunded \${$amount} to the card automatically.",
      'staff' => "Refund of \${$amount} to be sent by staff: {$group['decision']['reason']}.",
      default => 'No payment to refund.',
    };
    foreach ($group['people'] as $pid => $person) {
      try {
        civicrm_api4('Activity', 'create', [
          'values' => [
            'activity_type_id:name' => 'Event Registration',
            'subject' => sprintf('Class cancelled by MakeHaven: %s', $event['title']),
            'details' => trim($message . ' ' . $money),
            'source_record_id' => (int) $pid,
            'source_contact_id' => $person['contact_id'],
            'target_contact_id' => [$person['contact_id']],
            'status_id:name' => 'Completed',
          ],
          'checkPermissions' => FALSE,
        ]);
      }
      catch (\Throwable $e) {
        $this->loggerFactory->get('makehaven_event_capacity')->warning('Class cancellation: activity not recorded for participant @p: @m', ['@p' => $pid, '@m' => $e->getMessage()]);
      }
    }
  }

  /**
   * Tells each person, with what happens to their money.
   */
  protected function emailPeople(array $event, array $group, string $message): void {
    $base_url = $this->baseUrl();
    foreach ($group['people'] as $pid => $person) {
      if ($person['email'] === '') {
        continue;
      }
      // The refund line goes to the person who paid; the rest of a group is
      // told the payer was refunded.
      $is_payer = $pid === $group['payer_id'];
      $params = self::personMailParams($event, $person, $group['result'], (float) $group['decision']['amount'], $is_payer, $message, $base_url);
      $result = $this->mailManager->mail('makehaven_event_capacity', 'class_cancelled', $person['email'], 'en', $params);
      if (empty($result['result'])) {
        $this->loggerFactory->get('makehaven_event_capacity')->error('Class cancellation: email to participant @p failed.', ['@p' => $pid]);
      }
    }
  }

  /**
   * Values for the email to one person.
   */
  public static function personMailParams(array $event, array $person, string $result, float $amount, bool $is_payer, string $message, string $base_url): array {
    $start = strtotime((string) $event['start_date']);
    $money = '';
    $amount_text = '$' . number_format($amount, 2);
    if ($result === 'refunded') {
      $money = $is_payer
        ? "A full refund of {$amount_text} has been sent to the card you paid with. It usually shows up in 5 to 10 business days."
        : 'The person who registered you has been refunded in full.';
    }
    elseif ($result === 'staff') {
      $money = $is_payer
        ? "You will get a full refund of {$amount_text}. Our events team will send it and email you when it is done."
        : 'The person who registered you will get a full refund.';
    }
    return [
      'first_name' => $person['first_name'] ?: 'there',
      'event_title' => (string) $event['title'],
      'event_date' => $start ? date('l, F j \a\t g:ia', $start) : '',
      'message' => trim($message),
      'money' => $money,
      'events_link' => $base_url . '/events',
    ];
  }

  /**
   * Summary for events@: what was refunded and what still needs doing.
   */
  protected function emailStaff(array $event, array $plan, string $message, bool $closed): void {
    $config = $this->configFactory->get('makehaven_event_capacity.settings');
    $to = trim((string) ($config->get('self_cancel_refund_email') ?: SelfCancelRefund::DEFAULT_TO));
    $base_url = $this->baseUrl();
    $lines = ['refunded' => [], 'staff' => [], 'cancelled' => [], 'failed' => []];
    foreach ($plan as $group) {
      $names = implode(', ', array_map(static fn($p) => $p['name'] . ($p['email'] ? " ({$p['email']})" : ''), $group['people']));
      $amount = '$' . number_format((float) $group['decision']['amount'], 2);
      $link = $group['contribution_id']
        ? sprintf('%s/civicrm/contact/view/contribution?reset=1&action=view&id=%d&cid=%d', $base_url, $group['contribution_id'], $group['people'][$group['payer_id']]['contact_id'] ?? reset($group['people'])['contact_id'])
        : sprintf('%s/civicrm/contact/view/participant?reset=1&action=view&id=%d&cid=%d', $base_url, array_key_first($group['people']), reset($group['people'])['contact_id']);
      $lines[$group['result']][] = match ($group['result']) {
        'refunded' => "{$names}: {$amount} refunded to the card.",
        'staff' => "{$names}: {$amount} TO SEND ({$group['decision']['reason']}). {$link}",
        'failed' => "{$names}: NOT CANCELLED, the update failed; please cancel by hand. {$link}",
        default => "{$names}: nothing paid.",
      };
    }
    $start = strtotime((string) $event['start_date']);
    $params = [
      'event_title' => (string) $event['title'],
      'event_date' => $start ? date('D M j, g:ia', $start) : '',
      'message' => $message,
      'closed' => $closed,
      'lines' => $lines,
      'event_link' => $base_url . '/civicrm/event/search?reset=1&force=1&event=' . (int) $event['id'],
    ];
    $result = $this->mailManager->mail('makehaven_event_capacity', 'class_cancelled_staff', $to, 'en', $params);
    if (empty($result['result'])) {
      $this->loggerFactory->get('makehaven_event_capacity')->error('Class cancellation: summary to @to failed for event @e.', ['@to' => $to, '@e' => $event['id']]);
    }
  }

  /**
   * Site URL for links in emails.
   */
  protected function baseUrl(): string {
    return rtrim((string) ($this->configFactory->get('makehaven_event_capacity.settings')->get('site_base_url') ?: 'https://www.makehaven.org'), '/');
  }

}

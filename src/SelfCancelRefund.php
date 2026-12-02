<?php

namespace Drupal\makehaven_event_capacity;

use Drupal\civicrm\Civicrm;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;

/**
 * Refunds a class registration cancelled through the self-service link.
 *
 * The event policy page (node 28436) tells people to cancel with the link in
 * their confirmation email, at least 72 hours before the class, for a full
 * refund, with no need to contact staff. CiviCRM's self-service form only sets
 * the registration to Cancelled; the money stayed put until someone refunded
 * it by hand. A 2026-12-01 look-back found two people who had cancelled in
 * time with the link and were never refunded ($150 in June, $25 in October).
 *
 * The refund goes through mjwshared's PaymentMJW.refund, the same call as the
 * "Refund payment" link staff use on a payment: Stripe refunds the charge and
 * CiviCRM records the refund on the contribution.
 *
 * Only the plain case is automatic: one registration paid by one completed
 * card payment through a processor that can refund. Anything else that is
 * still inside the refund window (pay later, cash, a transfer, a group
 * registration, a part payment, a gift card) goes to events@ to handle.
 * Cancellations through the staff "Cancel or Transfer" screen are left alone:
 * staff refund those with the refund link.
 */
class SelfCancelRefund {

  /**
   * Hours before the class start that a cancellation still gets a refund.
   */
  public const DEFAULT_HOURS = 72;

  /**
   * Who handles refunds that cannot be automatic.
   */
  public const DEFAULT_TO = 'events@makehaven.org';

  /**
   * The public event policy page.
   */
  public const POLICY_PATH = '/event-policies-refunds-inclement-weather-etc';

  /**
   * Outcomes of decide().
   */
  public const REFUND = 'refund';
  public const TOO_LATE = 'too_late';
  public const STAFF = 'staff';
  public const NOTHING_PAID = 'nothing_paid';

  /**
   * Decisions taken when the cancel button was submitted, by participant id.
   *
   * @var array<int, array>
   */
  protected array $pending = [];

  /**
   * What happened to each cancellation in this request, by participant id.
   *
   * @var array<int, array>
   */
  protected array $results = [];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected MailManagerInterface $mailManager,
    protected TimeInterface $time,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected Civicrm $civicrm,
  ) {}

  /**
   * What a self-service cancellation should do with the money.
   *
   * @param array $facts
   *   - hours_before_start (float): hours from now to the class start.
   *   - refund_hours (int): the policy window.
   *   - is_test (bool)
   *   - contribution_status (string|null): status name, NULL when unpaid.
   *   - contribution_total (float)
   *   - participant_count (int): registrations the contribution pays for.
   *   - payments (array): each ['amount' => float, 'trxn_id' => string,
   *     'can_refund' => bool], positive payments only.
   *   - refunded (float): refunds already recorded (as a positive number).
   *   - contribution_count (int, optional): contributions linked to the
   *     registration; more than one goes to staff.
   *
   * @return array
   *   ['outcome' => one of the constants, 'reason' => string,
   *    'amount' => float].
   */
  public static function decide(array $facts): array {
    $total = round((float) ($facts['contribution_total'] ?? 0), 2);
    $status = $facts['contribution_status'] ?? NULL;
    $paid_statuses = ['Completed', 'Partially paid'];
    if (!empty($facts['is_test']) || !in_array($status, $paid_statuses, TRUE) || $total <= 0) {
      return ['outcome' => self::NOTHING_PAID, 'reason' => 'no payment taken', 'amount' => 0.0];
    }
    if ((float) $facts['hours_before_start'] < (int) $facts['refund_hours']) {
      return ['outcome' => self::TOO_LATE, 'reason' => sprintf('less than %d hours before the start', (int) $facts['refund_hours']), 'amount' => 0.0];
    }

    $payments = array_values((array) ($facts['payments'] ?? []));
    $staff = static fn(string $why): array => ['outcome' => self::STAFF, 'reason' => $why, 'amount' => $total];
    if ($status !== 'Completed') {
      return $staff('only part of the fee was paid');
    }
    if ((int) ($facts['contribution_count'] ?? 1) > 1) {
      return $staff('the registration has more than one contribution');
    }
    if ((int) ($facts['participant_count'] ?? 0) !== 1) {
      return $staff('one payment covers more than one registration');
    }
    if (round((float) ($facts['refunded'] ?? 0), 2) > 0) {
      return $staff('part of the payment was already refunded');
    }
    if (count($payments) !== 1) {
      return $staff(count($payments) ? 'paid in more than one payment' : 'no payment record found');
    }
    $payment = $payments[0];
    if (empty($payment['can_refund']) || trim((string) ($payment['trxn_id'] ?? '')) === '') {
      return $staff('not paid by card online (cash, check, transfer or an old processor)');
    }
    if (abs(round((float) $payment['amount'], 2) - $total) > 0.005) {
      return $staff('the card payment does not match the fee (gift card or credit used)');
    }
    return ['outcome' => self::REFUND, 'reason' => 'card payment', 'amount' => $total];
  }

  /**
   * Gathers the facts decide() needs for one registration.
   */
  public function facts(int $participant_id): ?array {
    $this->civicrm->initialize();
    $p = civicrm_api4('Participant', 'get', [
      'select' => [
        'id', 'contact_id', 'event_id', 'registered_by_id', 'is_test', 'status_id:name',
        'contact_id.display_name', 'contact_id.email_primary.email',
        'event_id.title', 'event_id.start_date',
      ],
      'where' => [['id', '=', $participant_id]],
      'checkPermissions' => FALSE,
    ])->first();
    if (!$p) {
      return NULL;
    }
    $start = strtotime((string) $p['event_id.start_date']);
    $facts = [
      'participant' => $p,
      'hours_before_start' => $start ? ($start - $this->time->getCurrentTime()) / 3600 : -1,
      'refund_hours' => $this->refundHours(),
      'is_test' => (bool) $p['is_test'],
      'contribution_id' => NULL,
      'contribution_status' => NULL,
      'contribution_total' => 0.0,
      'participant_count' => 0,
      'payments' => [],
      'refunded' => 0.0,
      'contribution_count' => 0,
      'payer_id' => (int) $participant_id,
    ];

    // An additional participant has no payment of their own; the person who
    // registered them paid for the group, which decide() sends to staff.
    $payer = (int) ($p['registered_by_id'] ?: $participant_id);
    $contribution_ids = array_values(array_unique(array_map('intval', array_column(civicrm_api3('ParticipantPayment', 'get', [
      'participant_id' => $payer,
      'return' => ['contribution_id'],
      'options' => ['limit' => 0],
      'check_permissions' => 0,
    ])['values'] ?? [], 'contribution_id'))));
    if (!$contribution_ids) {
      return $facts;
    }
    $facts['contribution_count'] = count($contribution_ids);
    $facts['payer_id'] = $payer;
    if ($payer !== $participant_id) {
      // An additional participant cancelling alone: part of a group payment.
      $facts['participant_count'] = 2;
    }
    $cid = $contribution_ids[0];
    $contribution = civicrm_api4('Contribution', 'get', [
      'select' => ['id', 'contribution_status_id:name', 'total_amount'],
      'where' => [['id', '=', $cid]],
      'checkPermissions' => FALSE,
    ])->first();
    if (!$contribution) {
      return $facts;
    }
    $facts['contribution_id'] = $cid;
    $facts['contribution_status'] = (string) $contribution['contribution_status_id:name'];
    $facts['contribution_total'] = (float) $contribution['total_amount'];

    if ($facts['participant_count'] === 0) {
      $on_contribution = civicrm_api3('ParticipantPayment', 'getcount', [
        'contribution_id' => $cid,
        'check_permissions' => 0,
      ]);
      $additional = civicrm_api4('Participant', 'get', [
        'select' => ['row_count'],
        'where' => [['registered_by_id', '=', $participant_id]],
        'checkPermissions' => FALSE,
      ])->countMatched();
      $facts['participant_count'] = (int) $on_contribution + (int) $additional;
    }

    $payments = civicrm_api4('Payment', 'get', [
      'select' => ['id', 'total_amount', 'trxn_id', 'payment_processor_id'],
      'where' => [['contribution_id', '=', $cid]],
      'checkPermissions' => FALSE,
    ]);
    foreach ($payments as $payment) {
      $amount = (float) $payment['total_amount'];
      if ($amount < 0) {
        $facts['refunded'] += abs($amount);
        continue;
      }
      if ($amount == 0) {
        continue;
      }
      $facts['payments'][] = [
        'id' => (int) $payment['id'],
        'amount' => $amount,
        'trxn_id' => (string) ($payment['trxn_id'] ?? ''),
        'can_refund' => $this->processorCanRefund((int) ($payment['payment_processor_id'] ?? 0)),
      ];
    }
    return $facts;
  }

  /**
   * The policy window in hours.
   */
  public function refundHours(): int {
    $hours = $this->configFactory->get('makehaven_event_capacity.settings')->get('self_cancel_refund_hours');
    return is_numeric($hours) ? (int) $hours : self::DEFAULT_HOURS;
  }

  /**
   * Whether automatic refunds are switched on.
   */
  public function enabled(): bool {
    return (bool) $this->configFactory->get('makehaven_event_capacity.settings')->get('self_cancel_refund_enabled');
  }

  /**
   * Whether a payment processor can send a refund (Stripe can, PayPal can't).
   */
  protected function processorCanRefund(int $processor_id): bool {
    if (!$processor_id) {
      return FALSE;
    }
    try {
      $processor = \Civi\Payment\System::singleton()->getById($processor_id);
      return $processor && method_exists($processor, 'supportsRefund') && $processor->supportsRefund();
    }
    catch (\Throwable $e) {
      return FALSE;
    }
  }

  /**
   * The note shown on the cancel screen, saying what happens to the money.
   *
   * @return string|null
   *   HTML, or NULL when nothing was paid.
   */
  public function noticeFor(int $participant_id): ?string {
    if (!$this->enabled()) {
      return NULL;
    }
    $facts = $this->facts($participant_id);
    if (!$facts) {
      return NULL;
    }
    return self::noticeHtml(self::decide($facts), $facts['refund_hours']);
  }

  /**
   * The cancel-screen note for a decision.
   */
  public static function noticeHtml(array $decision, int $hours): ?string {
    $policy = '<a href="' . self::POLICY_PATH . '">event policy</a>';
    $amount = '$' . number_format((float) $decision['amount'], 2);
    switch ($decision['outcome']) {
      case self::REFUND:
        $text = sprintf('<strong>If you cancel now, you get a full refund of %s</strong> to the card you paid with. It usually shows up in 5 to 10 business days.', $amount);
        break;

      case self::STAFF:
        $text = sprintf('<strong>If you cancel now, you get a full refund of %s.</strong> We will send it ourselves, so it can take a few days; we will email you when it is done.', $amount);
        break;

      case self::TOO_LATE:
        $text = sprintf('<strong>The class starts in less than %d hours, so cancelling now does not include a refund</strong> (see our %s). Cancelling still frees your seat for someone on the waiting list.', $hours, $policy);
        break;

      default:
        return NULL;
    }
    return '<div class="messages status mh-self-cancel-refund"><p>' . $text . '</p></div>';
  }

  /**
   * Remembers that the person submitted the cancel button.
   *
   * Called from validateForm, before core cancels the registration, so the
   * hours are measured from the moment they asked.
   */
  public function expectCancellation(int $participant_id): void {
    if (!$this->enabled()) {
      return;
    }
    $facts = $this->facts($participant_id);
    if (!$facts || $facts['participant']['status_id:name'] === 'Cancelled') {
      return;
    }
    $this->pending[$participant_id] = self::decide($facts);
  }

  /**
   * Whether a submitted cancellation for this registration is waiting.
   */
  public function isPending(int $participant_id): bool {
    return isset($this->pending[$participant_id]);
  }

  /**
   * Acts on a self-service cancellation once it is committed.
   */
  public function afterCancellation(int $participant_id): void {
    $expected = $this->pending[$participant_id] ?? NULL;
    unset($this->pending[$participant_id]);
    if (!$expected || in_array($expected['outcome'], [self::TOO_LATE, self::NOTHING_PAID], TRUE)) {
      return;
    }
    $logger = $this->loggerFactory->get('makehaven_event_capacity');
    $facts = $this->facts($participant_id);
    if (!$facts || $facts['participant']['status_id:name'] !== 'Cancelled') {
      return;
    }
    // Measured when they pressed cancel, not now.
    $facts['hours_before_start'] = max($facts['hours_before_start'], (float) $facts['refund_hours']);
    $decision = self::decide($facts);
    $p = $facts['participant'];

    if ($decision['outcome'] === self::REFUND) {
      try {
        civicrm_api4('PaymentMJW', 'refund', [
          'paymentID' => $facts['payments'][0]['id'],
          'refundAmount' => $decision['amount'],
          'checkPermissions' => FALSE,
        ]);
        $this->results[$participant_id] = ['outcome' => self::REFUND, 'amount' => $decision['amount']];
        $logger->notice('Self-service cancellation refunded: @name, "@title", $@amount (participant @p, contribution @c).', [
          '@name' => (string) $p['contact_id.display_name'],
          '@title' => (string) $p['event_id.title'],
          '@amount' => number_format($decision['amount'], 2),
          '@p' => $participant_id,
          '@c' => $facts['contribution_id'],
        ]);
        $this->recordActivity($facts, sprintf('Refunded $%s automatically: cancelled with the self-service link more than %d hours before the class.', number_format($decision['amount'], 2), $facts['refund_hours']));
        \CRM_Core_Session::setStatus(sprintf('A full refund of $%s is on its way to your card. It usually shows up in 5 to 10 business days.', number_format($decision['amount'], 2)), 'Refund sent', 'success');
        return;
      }
      catch (\Throwable $e) {
        $logger->error('Self-service cancellation: refund failed for participant @p (contribution @c): @m', [
          '@p' => $participant_id,
          '@c' => $facts['contribution_id'],
          '@m' => $e->getMessage(),
        ]);
        $decision = ['outcome' => self::STAFF, 'reason' => 'the automatic refund failed: ' . $e->getMessage(), 'amount' => $decision['amount']];
      }
    }

    if ($decision['outcome'] === self::STAFF) {
      $this->results[$participant_id] = ['outcome' => self::STAFF, 'amount' => $decision['amount']];
      $this->recordActivity($facts, sprintf('Cancelled with the self-service link in time for a refund of $%s, which needs staff: %s.', number_format($decision['amount'], 2), $decision['reason']));
      $this->tellStaff($facts, $decision);
      \CRM_Core_Session::setStatus(sprintf('You are owed a full refund of $%s. We will send it and email you when it is done.', number_format($decision['amount'], 2)), 'Refund', 'info');
    }
  }

  /**
   * What happened to a cancellation in this request, for the email.
   */
  public function result(int $participant_id): ?array {
    return $this->results[$participant_id] ?? NULL;
  }

  /**
   * The line added to the cancellation email.
   */
  public static function emailLine(array $result): array {
    $amount = '$' . number_format((float) $result['amount'], 2);
    $text = $result['outcome'] === self::REFUND
      ? sprintf('A full refund of %s has been sent to the card you paid with. It usually shows up in 5 to 10 business days.', $amount)
      : sprintf('You are owed a full refund of %s. Our events team will send it and email you when it is done.', $amount);
    return ['text' => $text, 'html' => '<p><strong>' . htmlspecialchars($text, ENT_QUOTES) . '</strong></p>'];
  }

  /**
   * Notes the refund (or the hand-off) on the contact.
   */
  protected function recordActivity(array $facts, string $details): void {
    $p = $facts['participant'];
    try {
      civicrm_api4('Activity', 'create', [
        'values' => [
          'activity_type_id:name' => 'Event Registration',
          'subject' => sprintf('Cancellation refund: %s', $p['event_id.title']),
          'details' => $details,
          'source_record_id' => (int) $p['id'],
          'source_contact_id' => (int) $p['contact_id'],
          'target_contact_id' => [(int) $p['contact_id']],
          'status_id:name' => 'Completed',
        ],
        'checkPermissions' => FALSE,
      ]);
    }
    catch (\Throwable $e) {
      $this->loggerFactory->get('makehaven_event_capacity')->warning('Self-service refund: activity not recorded for participant @p: @m', [
        '@p' => (int) $p['id'],
        '@m' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Emails events@ about a refund they have to send.
   */
  protected function tellStaff(array $facts, array $decision): void {
    $config = $this->configFactory->get('makehaven_event_capacity.settings');
    $to = trim((string) ($config->get('self_cancel_refund_email') ?: self::DEFAULT_TO));
    $base_url = rtrim((string) ($config->get('site_base_url') ?: 'https://www.makehaven.org'), '/');
    $result = $this->mailManager->mail('makehaven_event_capacity', 'self_cancel_refund_staff', $to, 'en', self::staffMailParams($facts, $decision, $base_url));
    if (empty($result['result'])) {
      $this->loggerFactory->get('makehaven_event_capacity')->error('Self-service refund: could not email @to about participant @p.', [
        '@to' => $to,
        '@p' => (int) $facts['participant']['id'],
      ]);
    }
  }

  /**
   * Values for the staff email.
   */
  public static function staffMailParams(array $facts, array $decision, string $base_url): array {
    $p = $facts['participant'];
    $start = strtotime((string) $p['event_id.start_date']);
    return [
      'name' => (string) $p['contact_id.display_name'],
      'email' => (string) ($p['contact_id.email_primary.email'] ?? ''),
      'event_title' => (string) $p['event_id.title'],
      'event_date' => $start ? date('D M j, g:ia', $start) : '',
      'amount' => '$' . number_format((float) $decision['amount'], 2),
      'reason' => (string) $decision['reason'],
      'hours' => (int) $facts['refund_hours'],
      'link' => sprintf('%s/civicrm/contact/view/participant?reset=1&action=view&id=%d&cid=%d', $base_url, (int) $p['id'], (int) $p['contact_id']),
      'contribution_link' => $facts['contribution_id'] ? sprintf('%s/civicrm/contact/view/contribution?reset=1&action=view&id=%d&cid=%d', $base_url, (int) $facts['contribution_id'], (int) $p['contact_id']) : '',
    ];
  }

}

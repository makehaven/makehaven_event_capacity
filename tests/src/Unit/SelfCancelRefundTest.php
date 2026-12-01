<?php

namespace Drupal\Tests\makehaven_event_capacity\Unit;

use Drupal\makehaven_event_capacity\SelfCancelRefund;
use Drupal\Tests\UnitTestCase;

/**
 * A self-service cancellation in time gets its card payment back.
 *
 * @coversDefaultClass \Drupal\makehaven_event_capacity\SelfCancelRefund
 * @group makehaven_event_capacity
 */
class SelfCancelRefundTest extends UnitTestCase {

  /**
   * One registration, one $150 Stripe payment, a week before the class.
   */
  protected static function base(array $over = []): array {
    return $over + [
      'hours_before_start' => 168.0,
      'refund_hours' => 72,
      'is_test' => FALSE,
      'contribution_status' => 'Completed',
      'contribution_total' => 150.0,
      'participant_count' => 1,
      'payments' => [['amount' => 150.0, 'trxn_id' => 'ch_3Tc8UkDcZgkV0aNT1oMRhTpF', 'can_refund' => TRUE]],
      'refunded' => 0.0,
    ];
  }

  /**
   * Cases: [facts overrides, expected outcome].
   */
  public static function decideProvider(): array {
    $paypal = [['amount' => 150.0, 'trxn_id' => '7BW83271EN2546', 'can_refund' => FALSE]];
    $cash = [['amount' => 150.0, 'trxn_id' => '', 'can_refund' => FALSE]];
    return [
      // Live 2026-06-01: participant 4765 cancelled 27 days ahead, not refunded.
      'card, a week ahead' => [[], SelfCancelRefund::REFUND],
      // Live 2026-10-18: participant 5392 cancelled 73.5 hours ahead.
      'card, just over 72 hours' => [['hours_before_start' => 73.5, 'contribution_total' => 25.0, 'payments' => [['amount' => 25.0, 'trxn_id' => 'ch_x', 'can_refund' => TRUE]]], SelfCancelRefund::REFUND],
      'card, exactly 72 hours' => [['hours_before_start' => 72.0], SelfCancelRefund::REFUND],
      // Live 2026-11-23: participant 5586 cancelled 26 hours ahead.
      'card, 26 hours ahead' => [['hours_before_start' => 26.0], SelfCancelRefund::TOO_LATE],
      'card, after the start' => [['hours_before_start' => -2.0], SelfCancelRefund::TOO_LATE],
      'policy window set to 7 days' => [['hours_before_start' => 100.0, 'refund_hours' => 168], SelfCancelRefund::TOO_LATE],
      // Not paid: nothing to refund, at any time.
      'pay later, never paid' => [['contribution_status' => 'Pending', 'payments' => []], SelfCancelRefund::NOTHING_PAID],
      'pay later, never paid, late' => [['hours_before_start' => 1.0, 'contribution_status' => 'Pending'], SelfCancelRefund::NOTHING_PAID],
      'no contribution' => [['contribution_status' => NULL, 'contribution_total' => 0.0, 'payments' => []], SelfCancelRefund::NOTHING_PAID],
      'free class' => [['contribution_total' => 0.0], SelfCancelRefund::NOTHING_PAID],
      'test registration' => [['is_test' => TRUE], SelfCancelRefund::NOTHING_PAID],
      'already refunded' => [['contribution_status' => 'Refunded'], SelfCancelRefund::NOTHING_PAID],
      // In time, but staff send it.
      'old PayPal payment' => [['payments' => $paypal], SelfCancelRefund::STAFF],
      'cash or check' => [['payments' => $cash], SelfCancelRefund::STAFF],
      // Live: participants 3516 and 3517 shared contribution 3157.
      'one payment for two people' => [['participant_count' => 2], SelfCancelRefund::STAFF],
      'two payments' => [['payments' => [['amount' => 75.0, 'trxn_id' => 'ch_a', 'can_refund' => TRUE], ['amount' => 75.0, 'trxn_id' => 'ch_b', 'can_refund' => TRUE]]], SelfCancelRefund::STAFF],
      'gift card covered part' => [['payments' => [['amount' => 100.0, 'trxn_id' => 'ch_a', 'can_refund' => TRUE]]], SelfCancelRefund::STAFF],
      'partly paid' => [['contribution_status' => 'Partially paid'], SelfCancelRefund::STAFF],
      'partly refunded already' => [['refunded' => 50.0], SelfCancelRefund::STAFF],
      'completed with no payment row' => [['payments' => []], SelfCancelRefund::STAFF],
      // Too late beats needing staff: no refund is owed.
      'PayPal, too late' => [['hours_before_start' => 10.0, 'payments' => $paypal], SelfCancelRefund::TOO_LATE],
    ];
  }

  /**
   * @covers ::decide
   * @dataProvider decideProvider
   */
  public function testDecide(array $over, string $expected): void {
    $decision = SelfCancelRefund::decide(self::base($over));
    $this->assertSame($expected, $decision['outcome'], $decision['reason']);
    if ($expected === SelfCancelRefund::REFUND) {
      $this->assertEqualsWithDelta(self::base($over)['contribution_total'], $decision['amount'], 0.001);
    }
  }

  /**
   * @covers ::noticeHtml
   */
  public function testNotice(): void {
    $refund = SelfCancelRefund::noticeHtml(SelfCancelRefund::decide(self::base()), 72);
    $this->assertStringContainsString('full refund of $150.00', $refund);
    $this->assertStringContainsString('card you paid with', $refund);

    $late = SelfCancelRefund::noticeHtml(SelfCancelRefund::decide(self::base(['hours_before_start' => 5.0])), 72);
    $this->assertStringContainsString('less than 72 hours', $late);
    $this->assertStringContainsString(SelfCancelRefund::POLICY_PATH, $late);
    $this->assertStringContainsString('waiting list', $late);

    $staff = SelfCancelRefund::noticeHtml(SelfCancelRefund::decide(self::base(['participant_count' => 2])), 72);
    $this->assertStringContainsString('We will send it ourselves', $staff);

    $this->assertNull(SelfCancelRefund::noticeHtml(SelfCancelRefund::decide(self::base(['contribution_status' => 'Pending'])), 72));
  }

  /**
   * @covers ::emailLine
   */
  public function testEmailLine(): void {
    $sent = SelfCancelRefund::emailLine(['outcome' => SelfCancelRefund::REFUND, 'amount' => 25.0]);
    $this->assertStringContainsString('has been sent to the card', $sent['text']);
    $this->assertStringContainsString('$25.00', $sent['html']);
    $owed = SelfCancelRefund::emailLine(['outcome' => SelfCancelRefund::STAFF, 'amount' => 91.0]);
    $this->assertStringContainsString('events team will send it', $owed['text']);
  }

}

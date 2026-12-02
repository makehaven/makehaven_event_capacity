<?php

namespace Drupal\Tests\makehaven_event_capacity\Unit;

use Drupal\makehaven_event_capacity\ClassCancellation;
use Drupal\makehaven_event_capacity\SelfCancelRefund;
use Drupal\Tests\UnitTestCase;

/**
 * When MakeHaven cancels a class, everyone gets their money back.
 *
 * @coversDefaultClass \Drupal\makehaven_event_capacity\ClassCancellation
 * @group makehaven_event_capacity
 */
class ClassCancellationTest extends UnitTestCase {

  /**
   * SelfCancelRefund::facts() for a payer, two days before the class.
   */
  protected static function facts(array $over = []): array {
    return $over + [
      'hours_before_start' => 30.0,
      'refund_hours' => 72,
      'is_test' => FALSE,
      'contribution_id' => 10,
      'contribution_status' => 'Completed',
      'contribution_total' => 104.0,
      'participant_count' => 1,
      'contribution_count' => 1,
      'payments' => [['id' => 7, 'amount' => 104.0, 'trxn_id' => 'ch_x', 'can_refund' => TRUE]],
      'refunded' => 0.0,
    ];
  }

  /**
   * Cases: [facts overrides, group size, payer active, expected outcome].
   */
  public static function groupProvider(): array {
    return [
      // Inside 72 hours a self-cancel gets nothing; our cancellation does.
      'card, two days out' => [[], 1, TRUE, SelfCancelRefund::REFUND],
      'card, after the start (weather, same day)' => [['hours_before_start' => -1.0], 1, TRUE, SelfCancelRefund::REFUND],
      // Live: participants 3516 and 3517 on one contribution.
      'one payment for two, both in the class' => [['participant_count' => 2, 'contribution_total' => 278.0, 'payments' => [['id' => 7, 'amount' => 278.0, 'trxn_id' => 'ch_x', 'can_refund' => TRUE]]], 2, TRUE, SelfCancelRefund::REFUND],
      'one payment for two, one already cancelled' => [['participant_count' => 2], 1, TRUE, SelfCancelRefund::STAFF],
      'payer cancelled earlier, guest still registered' => [['participant_count' => 2], 1, FALSE, SelfCancelRefund::STAFF],
      'pay later, unpaid' => [['contribution_status' => 'Pending', 'payments' => []], 1, TRUE, SelfCancelRefund::NOTHING_PAID],
      'waitlist, no contribution' => [['contribution_status' => NULL, 'contribution_total' => 0.0, 'payments' => [], 'contribution_id' => NULL], 1, TRUE, SelfCancelRefund::NOTHING_PAID],
      'paid by check' => [['payments' => [['id' => 7, 'amount' => 104.0, 'trxn_id' => '', 'can_refund' => FALSE]]], 1, TRUE, SelfCancelRefund::STAFF],
      'moved here with a second contribution' => [['contribution_count' => 2], 1, TRUE, SelfCancelRefund::STAFF],
      'already refunded once' => [['contribution_status' => 'Refunded'], 1, TRUE, SelfCancelRefund::NOTHING_PAID],
    ];
  }

  /**
   * @covers ::decideForGroup
   * @dataProvider groupProvider
   */
  public function testDecideForGroup(array $over, int $size, bool $payer_active, string $expected): void {
    $d = ClassCancellation::decideForGroup(self::facts($over), $size, $payer_active);
    $this->assertSame($expected, $d['outcome'], $d['reason']);
  }

  /**
   * @covers ::decideForGroup
   */
  public function testNoFacts(): void {
    $this->assertSame(SelfCancelRefund::NOTHING_PAID, ClassCancellation::decideForGroup([], 1, TRUE)['outcome']);
  }

  /**
   * @covers ::summarize
   */
  public function testSummarize(): void {
    $plan = [
      ['people' => [1 => [], 2 => []], 'decision' => ['outcome' => SelfCancelRefund::REFUND, 'amount' => 208.0]],
      ['people' => [3 => []], 'decision' => ['outcome' => SelfCancelRefund::STAFF, 'amount' => 104.0]],
      ['people' => [4 => []], 'decision' => ['outcome' => SelfCancelRefund::NOTHING_PAID, 'amount' => 0.0]],
    ];
    $sum = ClassCancellation::summarize($plan);
    $this->assertSame(4, $sum['people']);
    $this->assertSame(1, $sum['refund_count']);
    $this->assertEqualsWithDelta(208.0, $sum['refund_total'], 0.001);
    $this->assertSame(1, $sum['staff_count']);
  }

  /**
   * @covers ::personMailParams
   */
  public function testPersonMail(): void {
    $event = ['title' => 'Intro to Sewing', 'start_date' => '2026-12-10 17:30:00'];
    $person = ['first_name' => 'Ana', 'name' => 'Ana B'];
    $paid = ClassCancellation::personMailParams($event, $person, 'refunded', 71.0, TRUE, 'Not enough people signed up for it to run.', 'https://www.makehaven.org');
    $this->assertStringContainsString('$71.00 has been sent to the card', $paid['money']);
    $this->assertSame('https://www.makehaven.org/events', $paid['events_link']);
    $this->assertStringContainsString('December 10', $paid['event_date']);

    $guest = ClassCancellation::personMailParams($event, $person, 'refunded', 142.0, FALSE, '', 'https://x');
    $this->assertStringNotContainsString('$', $guest['money']);

    $staff = ClassCancellation::personMailParams($event, $person, 'staff', 71.0, TRUE, '', 'https://x');
    $this->assertStringContainsString('events team will send it', $staff['money']);

    $free = ClassCancellation::personMailParams($event, ['first_name' => '', 'name' => 'X'], 'cancelled', 0.0, TRUE, '', 'https://x');
    $this->assertSame('', $free['money']);
    $this->assertSame('there', $free['first_name']);
  }

}

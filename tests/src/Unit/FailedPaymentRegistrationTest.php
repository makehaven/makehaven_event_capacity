<?php

namespace Drupal\Tests\makehaven_event_capacity\Unit;

use Drupal\makehaven_event_capacity\FailedPaymentRegistration;
use Drupal\Tests\UnitTestCase;

/**
 * A declined card releases the seat it was holding.
 *
 * @coversDefaultClass \Drupal\makehaven_event_capacity\FailedPaymentRegistration
 * @group makehaven_event_capacity
 */
class FailedPaymentRegistrationTest extends UnitTestCase {

  /**
   * Cases: [participant status, is test, payment statuses, expected].
   */
  public static function releaseProvider(): array {
    return [
      // Live 2026-11-24: participant 5744, contribution 5178.
      'registered, only payment failed' => ['Registered', FALSE, ['Failed'], TRUE],
      'registered, two failed attempts' => ['Registered', FALSE, ['Failed', 'Failed'], TRUE],
      'registered, failed then pending' => ['Registered', FALSE, ['Failed', 'Pending'], TRUE],
      // Staff took the money another way and linked it.
      'failed but a later payment completed' => ['Registered', FALSE, ['Failed', 'Completed'], FALSE],
      'failed but partially paid' => ['Registered', FALSE, ['Failed', 'Partially paid'], FALSE],
      'failed but refunded (money was taken)' => ['Registered', FALSE, ['Failed', 'Refunded'], FALSE],
      'no failed payment at all' => ['Registered', FALSE, ['Pending'], FALSE],
      'no payments linked' => ['Registered', FALSE, [], FALSE],
      // Only Registered rows come from the declined-card path.
      'already attended' => ['Attended', FALSE, ['Failed'], FALSE],
      'already cancelled' => ['Cancelled', FALSE, ['Failed'], FALSE],
      'pay later' => ['Pending from pay later', FALSE, ['Failed'], FALSE],
      'on waitlist' => ['On waitlist', FALSE, ['Failed'], FALSE],
      'test registration' => ['Registered', TRUE, ['Failed'], FALSE],
    ];
  }

  /**
   * @covers ::shouldRelease
   * @dataProvider releaseProvider
   */
  public function testShouldRelease(string $status, bool $is_test, array $payments, bool $expected): void {
    $this->assertSame($expected, FailedPaymentRegistration::shouldRelease($status, $is_test, $payments));
  }

  /**
   * @covers ::mailParams
   */
  public function testMailParams(): void {
    $notice = [
      'event_id' => 1007,
      'event_title' => 'Laser-Cut LED Lantern: Design & Build Workshop',
      'event_start' => '2026-12-04 19:30:00',
      'amount' => 104.0,
      'reason' => 'Your card was declined.',
    ];
    $people = [5744 => ['contact_id' => 15839, 'name' => 'Pat Example', 'email' => 'pat@example.com']];
    $p = FailedPaymentRegistration::mailParams($notice, $people, 'https://www.makehaven.org');
    $this->assertSame('$104.00', $p['amount']);
    $this->assertSame('Fri Dec 4, 7:30pm', $p['event_date']);
    $this->assertSame('Your card was declined.', $p['reason']);
    $this->assertSame(['Pat Example (pat@example.com): https://www.makehaven.org/civicrm/contact/view/participant?reset=1&action=view&id=5744&cid=15839'], $p['people']);
    $this->assertSame('https://www.makehaven.org/civicrm/event/search?reset=1&force=1&event=1007', $p['event_link']);

    // No reason from Stripe, no email on file.
    $notice['reason'] = '';
    $people = [9 => ['contact_id' => 3, 'name' => '', 'email' => '']];
    $p = FailedPaymentRegistration::mailParams($notice, $people, 'https://www.makehaven.org');
    $this->assertSame('no reason given', $p['reason']);
    $this->assertStringStartsWith('Unnamed contact: ', $p['people'][0]);
  }

}

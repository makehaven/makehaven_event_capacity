<?php

namespace Drupal\makehaven_event_capacity\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\makehaven_event_capacity\ClassCancellation;
use Drupal\makehaven_event_capacity\SelfCancelRefund;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Staff page: cancel a class and refund everyone registered.
 *
 * Reached from the low-enrollment warning email and the Manage Events list
 * (/admin/makerspace/class-cancel?event=ID).
 */
class CancelClassForm extends FormBase {

  public function __construct(protected ClassCancellation $cancellation) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('makehaven_event_capacity.class_cancellation'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'makehaven_event_capacity_cancel_class';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $event_id = (int) ($this->getRequest()->query->get('event') ?? $form_state->getValue('event_id') ?? 0);
    $event = $event_id ? $this->cancellation->event($event_id) : NULL;
    if (!$event || !empty($event['is_template'])) {
      throw new NotFoundHttpException();
    }
    $form['#title'] = $this->t('Cancel @title', ['@title' => $event['title']]);
    $form['event_id'] = ['#type' => 'value', '#value' => $event_id];

    $plan = $this->cancellation->plan($event_id);
    $sum = ClassCancellation::summarize($plan);
    $start = strtotime((string) $event['start_date']);

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('@date. Cancelling the class cancels every registration below, refunds card payments in full straight away, and emails each person.', [
        '@date' => $start ? date('l, F j, Y \a\t g:ia', $start) : '',
      ]) . '</p>',
    ];
    if ($start && $start < time() - 86400) {
      $form['past'] = [
        '#markup' => '<div class="messages messages--warning">' . $this->t('This class already took place. Only cancel it if it did not run.') . '</div>',
      ];
    }

    $rows = [];
    foreach ($plan as $group) {
      $d = $group['decision'];
      $amount = '$' . number_format((float) $d['amount'], 2);
      $what = match ($d['outcome']) {
        SelfCancelRefund::REFUND => $this->t('Card refund of @a, automatic', ['@a' => $amount]),
        SelfCancelRefund::STAFF => $this->t('@a for staff to refund: @why', ['@a' => $amount, '@why' => $d['reason']]),
        default => $this->t('Nothing paid'),
      };
      foreach ($group['people'] as $pid => $person) {
        $rows[] = [
          $person['name'],
          $person['status'],
          $pid === $group['payer_id'] ? $what : $this->t('Paid for by the person who registered them'),
        ];
      }
    }
    $form['people'] = [
      '#type' => 'table',
      '#header' => [$this->t('Person'), $this->t('Status'), $this->t('Money')],
      '#rows' => $rows,
      '#empty' => $this->t('Nobody is registered.'),
    ];

    $options = array_map(static fn($r) => $r['label'], ClassCancellation::REASONS);
    $reason = $form_state->getValue('reason') ?? 'low_enrollment';
    $form['reason'] = [
      '#type' => 'select',
      '#title' => $this->t('Why'),
      '#options' => $options,
      '#default_value' => $reason,
    ];
    $form['message'] = [
      '#type' => 'textarea',
      '#title' => $this->t('What the email tells them'),
      '#rows' => 2,
      '#default_value' => ClassCancellation::REASONS[$reason]['message'],
      '#description' => $this->t('One or two sentences, after "We have had to cancel CLASS on DATE." The refund line and a link to other classes are added.'),
      '#required' => TRUE,
      '#attributes' => ['data-mh-reason-messages' => json_encode(array_map(static fn($r) => $r['message'], ClassCancellation::REASONS))],
    ];
    $form['#attached']['library'][] = 'makehaven_event_capacity/cancel_class';
    $form['email_people'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Email everyone that the class is cancelled'),
      '#default_value' => TRUE,
    ];
    $form['close_event'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Take the class off the website (registration closes)'),
      '#default_value' => !empty($event['is_active']),
    ];
    $form['confirm'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('I want to cancel this class. @n card payments (@total) are refunded now; this cannot be undone.', [
        '@n' => $sum['refund_count'],
        '@total' => '$' . number_format($sum['refund_total'], 2),
      ]),
      '#required' => TRUE,
    ];
    if ($sum['staff_count']) {
      $form['staff_note'] = [
        '#markup' => '<p>' . $this->t('@n payment(s) (@total) cannot be refunded automatically; events@ gets a list to refund by hand.', [
          '@n' => $sum['staff_count'],
          '@total' => '$' . number_format($sum['staff_total'], 2),
        ]) . '</p>',
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Cancel class and refund everyone'),
      '#button_type' => 'danger',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $event_id = (int) $form_state->getValue('event_id');
    $plan = $this->cancellation->cancel(
      $event_id,
      trim((string) $form_state->getValue('message')),
      (bool) $form_state->getValue('email_people'),
      (bool) $form_state->getValue('close_event'),
    );
    $counts = array_count_values(array_column($plan, 'result'));
    $refunded = ClassCancellation::summarize(array_filter($plan, static fn($g) => $g['result'] === 'refunded'));
    $this->messenger()->addStatus($this->t('Class cancelled. @r card refund(s) sent (@t). @s refund(s) for staff to send. @c with nothing paid.', [
      '@r' => $refunded['refund_count'],
      '@t' => '$' . number_format($refunded['refund_total'], 2),
      '@s' => $counts['staff'] ?? 0,
      '@c' => $counts['cancelled'] ?? 0,
    ]));
    if (!empty($counts['failed'])) {
      $this->messenger()->addError($this->t('@n registration(s) could not be cancelled; see the email to events@.', ['@n' => $counts['failed']]));
    }
    $form_state->setRedirectUrl(\Drupal\Core\Url::fromUri('internal:/civicrm/event/search', ['query' => ['reset' => 1, 'force' => 1, 'event' => $event_id]]));
  }

}

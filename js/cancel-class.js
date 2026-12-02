/**
 * @file
 * Cancel-class form: choosing a reason fills in its suggested message.
 */
(function (Drupal, once) {
  Drupal.behaviors.mhCancelClassReason = {
    attach(context) {
      once('mh-cancel-class', 'select[name="reason"]', context).forEach((select) => {
        const text = select.form.querySelector('textarea[name="message"]');
        if (!text) {
          return;
        }
        const messages = JSON.parse(text.getAttribute('data-mh-reason-messages') || '{}');
        select.addEventListener('change', () => {
          text.value = messages[select.value] || '';
          text.focus();
        });
      });
    },
  };
})(Drupal, once);

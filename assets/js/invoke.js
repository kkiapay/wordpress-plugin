/* global kkiapayWidgetConfig */
document.addEventListener('DOMContentLoaded', function () {
  var button = document.getElementById('wc__kkiapay-button');
  if (!button || typeof kkiapayWidgetConfig === 'undefined') {
    return;
  }

  var config = Object.assign({}, kkiapayWidgetConfig, {
    sdk: 'woocommerce',
    paymentmethod: kkiapayWidgetConfig.paymentmethod ? [kkiapayWidgetConfig.paymentmethod] : undefined,
  });
  var callback = config.callback;
  delete config.callback; // the redirection is done below, once
  var redirecting = false;

  // The server verifies the transaction with the kkiapay API before updating the order.
  window.addSuccessListener(function (response) {
    if (redirecting || !response || !response.transactionId) {
      return;
    }
    redirecting = true;
    var url = new URL(callback, window.location.href);
    url.searchParams.set('transaction_id', response.transactionId);
    window.location.assign(url.toString());
  });

  button.addEventListener('click', function (event) {
    event.preventDefault();
    window.openKkiapayWidget(config);
  });
});

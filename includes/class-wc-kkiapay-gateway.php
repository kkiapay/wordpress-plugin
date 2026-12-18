<?php
// Exit if accessed directly.

require_once  __DIR__ . '/class-kkiapay-gateway.php';

use KkiapayGateway\KkiapayGateway;
use KkiapayGateway\STATUS;

if (!defined('ABSPATH')) {
    exit;
}

class WC_Kkiapay_Gateway extends WC_Payment_Gateway
{
    /**
     * Kkiapay config to open iframe
     *
     * @var array
     */
    private array $kkiapay_config;

    /**
     * API public key
     *
     * @var string
     */
    private $public_key;

    /**
     * API private key
     *
     * @var string
     */
    private $private_key;

    /**
     * API secret key
     *
     * @var string
     */
    private $secret;

    /**
     * Is test mode active?
     *
     * @var bool
     */
    private $testmode;

    /**
     * Gateway disabled message
     *
     * @var string
     */
    public $msg;


    /**
     * Protected constructor to prevent creating a new instance of the
     * *Singleton* via the `new` operator from outside of this class.
     */
    public function __construct()
    {

        $this->id                 = 'kkiapay_woocommerce_plugin';
        $this->icon               = WC_KKIAPAY_LOGO_URL;
        $this->has_fields         = false;
        $this->method_title       = 'kkiapay';
        $this->supports           = array('products');

        $this->init_form_fields();
        $this->init_settings();

        $this->title              = $this->get_option('title');
        $this->method_description = $this->get_option('description');
        $this->description        = "<div class='kkiapay-payment-method'>Moov Money, MTN Money, Orange Money, TMoney, FreeMoney, Wave, Visa, Mastercard</div>";
        $this->public_key         = $this->get_option('public_key');
        $this->private_key        = $this->get_option('private_key');
        $this->secret             = $this->get_option('secret');
        $this->testmode           = 'yes' === $this->get_option('testmode');

        $this->kkiapay_config = array(
            'key'           => $this->public_key,
            'paymentmethod' => $this->get_option('paymentmethod'),
            'theme'         => $this->get_option('theme'),
            'position'      => $this->get_option('position'),
            'sandbox'       => $this->testmode,
        );

        add_action('admin_notices', array($this, 'do_ssl_check'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_style'));
        add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));

        // Payment listener/API hook.
        add_action('woocommerce_api_wc_kkiapay_gateway', array($this, 'on_kkiapay_back'));

        // Webhook listener/API hook.
        add_action('woocommerce_api_wc_kkiapay_gateway_webhook', array($this, 'on_kkiapay_webhook'));

        if (is_admin()) {
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        }


        if (!$this->is_valid_for_use()) {
            $this->enabled = false;
        }
    }





    /**
     * Initialise Gateway Settings Form Fields.
     */
    public function init_form_fields()
    {
        $this->form_fields = include plugin_dir_path(__DIR__) . '/admin/kkiapay-settings.php';
    }

    /**
     * Check if this gateway is enabled and can work with user currency.
     */
    public function is_valid_for_use()
    {

        //verify currency
        $currency = get_woocommerce_currency();

        $allowed_currency = array('XOF');

        if (!in_array($currency, $allowed_currency)) {
            $this->msg = __('Kkiapay does not support your store currency. Kindly set it to XOF (FCFA)', 'kkiapay-woocommerce') . '<a href="' . admin_url('admin.php?page=wc-settings&tab=general') . '">here</a>';

            return false;
        }
        return true;
    }


    public function admin_options()
    {
        if (!$this->is_valid_for_use()) {
            echo '<div class="inline error"><p><strong>' . __('Kkiapay Payment Gateway Disabled', 'kkiapay-woocommerce') . '</strong>: ' . $this->msg . '</p></div>';
        } else {
            echo '<table class="form-table">';
            $this->generate_settings_html();
            echo '</table>';
        }
?>
        <h4>
            <strong><?php printf(__('Facultatif : Pour éviter les situations où un mauvais réseau rend impossible la vérification des transactions, définissez l\'URL de votre webhook <a href="%1$s" target="_blank" rel="noopener noreferrer">ici</a> sur l\'URL ci-dessous, puis recopiez le secret du webhook dans le champ « Webhook secret ». <span><pre><code>%2$s</code></pre></span>', 'kkiapay-woocommerce'), 'https://app.kkiapay.me/dashboard/developers/keys', esc_url(WC()->api_request_url('Wc_Kkiapay_Gateway_Webhook'))); ?></strong>
        </h4>
<?php
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);

        return array(
            'result' => 'success',
            'redirect' => $order->get_checkout_payment_url(true)
        );
    }

    /**
     * Checkout receipt page
     *
     * @return void
     */
    public function receipt_page($order_id)
    {
        $this->kkiapay_config['callback'] = $this->get_callback_url($order_id);

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        if ($this->id !== $order->get_payment_method()) {
            return;
        }

        echo '<p>' . __('Thank you for your order, please click the <b>Proceed to payment</b> button below to make payment.', 'kkiapay-woocommerce') . '</p>';
        echo '<a class="button cancel" href="' . esc_url($order->get_cancel_order_url()) . '">';
        echo __('Cancel order', 'kkiapay-woocommerce') . '</a> ';
        echo '<button class="button alt  wc-forward"  id="wc__kkiapay-button">' . __('Proceed to payment', 'kkiapay-woocommerce') . '</button> ';


        $this->setKkiapayConfig($order);


        $this->request_kkiapay_payment($this->kkiapay_config);
    }

    /**
     * Set kkiapay_config based on order
     *
     * @return void
     */
    private function setKkiapayConfig(WC_Order $order)
    {
        $this->kkiapay_config['amount'] = (int) round((float) $order->get_total());
        $this->kkiapay_config['phone']  = $order->get_billing_phone();
        $this->kkiapay_config['email']  = $order->get_billing_email();
        $this->kkiapay_config['name']   = $order->get_formatted_billing_full_name();

        $products = array();
        foreach ($order->get_items() as $item) {
            $products[] = $item->get_name() . ' [product_id: ' . $item->get_product_id() . '] (Qty: ' . $item->get_quantity() . ')';
        }

        // Stored by kkiapay with the transaction and returned as "state" by the status API.
        $this->kkiapay_config['data'] = [
            "sdk" => "woocommerce",
            "woocommerce_version" => WC()->version,
            "order_id" => $order->get_id(),
            "orderer_name" => $order->get_formatted_billing_full_name(),
            "orderer_email" => $order->get_billing_email(),
            "orderer_phone" => $order->get_billing_phone(),
            "products" => implode(' | ', $products)
        ];
    }

    public function get_callback_url($order_id)
    {
        return add_query_arg(array('wc-api' => get_class($this), 'order_id' => absint($order_id)), home_url('/'));
    }

    /**
     * Logo sizing on the checkout payment list.
     */
    public function enqueue_checkout_style()
    {
        if (function_exists('is_checkout') && is_checkout()) {
            wp_enqueue_style('kkiapay-woocommerce', plugins_url('assets/css/style.css', WC_KKIAPAY_MAIN_FILE), array(), WC_KKIAPAY_VERSION);
        }
    }

    /**
     * Loads the kkiapay widget only on the order-pay page that needs it.
     */
    public function request_kkiapay_payment($data)
    {
        wp_enqueue_script('kkiapay-widget', 'https://cdn.kkiapay.me/k.js', array(), null, true);
        wp_enqueue_script('kkiapay-woocommerce', plugins_url('assets/js/invoke.js', WC_KKIAPAY_MAIN_FILE), array('kkiapay-widget'), WC_KKIAPAY_VERSION, true);
        wp_add_inline_script('kkiapay-woocommerce', 'var kkiapayWidgetConfig = ' . wp_json_encode($data) . ';', 'before');
    }

    /**
     * Browser return from the widget (?wc-api=WC_Kkiapay_Gateway&order_id=..&transaction_id=..).
     * Everything in the query string is untrusted: the order is only updated after the
     * transaction has been verified server-side with the kkiapay status API.
     */
    public function on_kkiapay_back()
    {
        $transaction_id = isset($_GET['transaction_id']) ? sanitize_text_field(wp_unslash($_GET['transaction_id'])) : '';
        $order_id       = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;

        $result = $this->process_transaction($transaction_id, $order_id);
        $order  = $result['order'];

        if (in_array($result['status'], array('paid', 'already_paid', 'on-hold'), true)) {
            if (function_exists('WC') && WC()->cart) {
                WC()->cart->empty_cart();
            }
            wp_safe_redirect($this->get_return_url($order));
            $this->terminate();
        }

        if ('unreachable' === $result['status']) {
            wc_add_notice(__('We could not verify your payment yet. If you have been charged, please contact us with your kkiapay transaction reference.', 'kkiapay-woocommerce'), 'error');
        } else {
            wc_add_notice(__('Your payment could not be validated. Please try again.', 'kkiapay-woocommerce'), 'error');
        }

        wp_safe_redirect($order ? $order->get_checkout_payment_url(true) : wc_get_checkout_url());
        $this->terminate();
    }

    /**
     * Webhook sent by kkiapay (header x-kkiapay-secret). The payload is only used to learn the
     * transaction id: amount, status and order come from the status API.
     */
    public function on_kkiapay_webhook()
    {
        if ('POST' !== strtoupper(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '')) {
            status_header(405);
            $this->terminate();
        }

        $expected_secret = (string) $this->get_option('webhook_secret');
        $received_secret = isset($_SERVER['HTTP_X_KKIAPAY_SECRET']) ? (string) wp_unslash($_SERVER['HTTP_X_KKIAPAY_SECRET']) : '';
        // A webhook secret is mandatory: without it, webhook calls are refused.
        if ('' === $expected_secret || '' === $received_secret || !hash_equals($expected_secret, $received_secret)) {
            status_header(401);
            $this->terminate();
        }

        $payload = json_decode($this->read_request_body());
        if (!is_object($payload) || empty($payload->transactionId)) {
            status_header(400);
            $this->terminate();
        }
        if (isset($payload->stateData->sdk) && 'woocommerce' !== $payload->stateData->sdk) {
            // Transaction from another integration of the same merchant account.
            status_header(200);
            $this->terminate();
        }

        $result = $this->process_transaction(sanitize_text_field((string) $payload->transactionId), 0);

        // 5xx makes kkiapay retry; everything else is final.
        status_header('unreachable' === $result['status'] ? 503 : 200);
        $this->terminate();
    }

    /**
     * Verify a kkiapay transaction and apply it to its order.
     *
     * @param string $transaction_id   Transaction id (untrusted).
     * @param int    $fallback_order_id Order id from the return URL, used only if the API returns no state.
     *
     * @return array{status: string, order: WC_Order|null}
     */
    private function process_transaction($transaction_id, $fallback_order_id)
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) $transaction_id)) {
            return array('status' => 'invalid', 'order' => $fallback_order_id ? $this->get_own_order($fallback_order_id) : null);
        }

        $kkiapay  = new KkiapayGateway($this->public_key, $this->private_key, $this->secret, $this->testmode);
        $response = $kkiapay->verifyTransaction($transaction_id);

        if (!is_object($response) || !isset($response->status) || STATUS::TRANSACTION_NOT_FOUND === $response->status) {
            return array('status' => 'unreachable', 'order' => $fallback_order_id ? $this->get_own_order($fallback_order_id) : null);
        }
        if (isset($response->transactionId) && (string) $response->transactionId !== $transaction_id) {
            return array('status' => 'invalid', 'order' => null);
        }

        // The order is taken from the state stored with the transaction by kkiapay, never from the request.
        $state    = isset($response->state) ? $response->state : null;
        if (is_string($state)) {
            $state = json_decode($state);
        }
        $order_id = (is_object($state) && !empty($state->order_id)) ? absint($state->order_id) : absint($fallback_order_id);
        $order    = $order_id ? $this->get_own_order($order_id) : null;

        if (!$order) {
            return array('status' => 'invalid', 'order' => null);
        }
        if ($fallback_order_id && (int) $fallback_order_id !== (int) $order->get_id()) {
            return array('status' => 'invalid', 'order' => null);
        }
        if ($order->is_paid()) {
            return array('status' => $order->get_transaction_id() === $transaction_id ? 'already_paid' : 'invalid', 'order' => $order);
        }

        if (STATUS::SUCCESS !== $response->status && STATUS::PENDING !== $response->status) {
            $order->add_order_note(sprintf(__('kkiapay transaction %1$s was not successful (%2$s).', 'kkiapay-woocommerce'), $transaction_id, sanitize_text_field((string) $response->status)));
            return array('status' => 'failed', 'order' => $order);
        }

        // One kkiapay transaction can only ever pay one order (replay protection).
        if (!$this->claim_transaction($transaction_id, $order->get_id())) {
            $order->add_order_note(sprintf(__('kkiapay transaction %s is already attached to another order and was refused.', 'kkiapay-woocommerce'), $transaction_id));
            return array('status' => 'invalid', 'order' => $order);
        }

        $paid_amount = isset($response->amount) && is_numeric($response->amount) ? (float) $response->amount : 0.0;
        $order_total = (float) $order->get_total();

        if (STATUS::SUCCESS === $response->status && 'XOF' === $order->get_currency() && round($paid_amount) >= round($order_total)) {
            $this->handlePaymentSuccess($order, $transaction_id);
            return array('status' => 'paid', 'order' => $order);
        }

        // Pending, or paid with a wrong amount: the merchant has to look at it before shipping.
        $order->set_transaction_id($transaction_id);
        $order->update_status('on-hold');
        $customer_note  = __('Thank you for your order.<br>', 'kkiapay-woocommerce');
        $customer_note .= __('Your payment has not been confirmed yet, so we have to put your order <strong>on-hold</strong> ', 'kkiapay-woocommerce');
        $customer_note .= __('If this persists, Please, contact us for information regarding this order.', 'kkiapay-woocommerce');
        $order->add_order_note($customer_note, 1);

        if (STATUS::SUCCESS === $response->status) {
            $order->add_order_note(sprintf(
                __('Attention: order placed on hold because of incorrect payment amount or currency. Amount paid: XOF %1$s. Order amount: %2$s %3$s. Reference: %4$s', 'kkiapay-woocommerce'),
                $paid_amount,
                $order->get_currency(),
                $order_total,
                $transaction_id
            ));
        }
        wc_maybe_reduce_stock_levels($order->get_id());
        $order->save();

        return array('status' => 'on-hold', 'order' => $order);
    }

    /**
     * Raw request body (overridable in tests).
     */
    protected function read_request_body()
    {
        return (string) file_get_contents('php://input');
    }

    /**
     * Ends the request (overridable in tests).
     */
    protected function terminate()
    {
        exit;
    }

    /**
     * @return WC_Order|null the order if it exists and uses this gateway.
     */
    private function get_own_order($order_id)
    {
        $order = wc_get_order($order_id);

        return ($order instanceof WC_Order && $this->id === $order->get_payment_method()) ? $order : null;
    }

    /**
     * Atomically bind a transaction to an order. add_option() relies on the UNIQUE option_name
     * index, so two concurrent requests cannot both claim the same transaction.
     */
    private function claim_transaction($transaction_id, $order_id)
    {
        $key = 'kkiapay_wc_tx_' . md5($transaction_id);
        if (add_option($key, (int) $order_id, '', false)) {
            return true;
        }

        return (int) get_option($key) === (int) $order_id;
    }

    /**
     * Apply a verified payment once, even when both kkiapay callbacks arrive.
     *
     * @param WC_Order $order
     * @param string $transaction_id
     */
    private function handlePaymentSuccess(WC_Order $order, $transaction_id)
    {
        if ($order->is_paid()) {
            return;
        }

        // payment_complete() stores the transaction id, sets processing/completed and reduces stock once.
        $order->payment_complete($transaction_id);
        $order->add_order_note(sprintf(__('Payment was successful on Kkiapay. Transaction Id: %s', 'kkiapay-woocommerce'), $transaction_id));

        $customer_note  = __('Thank you for your order.<br>', 'kkiapay-woocommerce');
        $customer_note .= __('Your payment was successful, we are now <strong>processing</strong> your order.', 'kkiapay-woocommerce');
        $order->add_order_note($customer_note, 1);
    }

    /**
     * Warn the merchant when the store is not served over HTTPS.
     */
    public function do_ssl_check()
    {
        if ('yes' === $this->enabled && !wc_site_is_https()) {
            echo '<div class="error"><p>' . sprintf(
                wp_kses_post(__('<strong>%s</strong> is enabled but your store is not served over HTTPS. Please install a valid SSL certificate.', 'kkiapay-woocommerce')),
                esc_html($this->method_title)
            ) . '</p></div>';
        }
    }
}

<?php
class PPLog {
  public function write($thing) {
    print_r($thing);
  }
}

class PayFlexOrder {
  // required
  public $order_id = '';
  // required
  public $total = '';
  public $subtotal = '';
  public $payment_phone  = '';
  public $payment_firstname = '';
  public $payment_lastname = '';
  // required
  public $email = '';
  public $payment_address_1 = '';
  public $payment_address_2 = '';
  public $payment_city = '';
  public $payment_zone = '';
  public $payment_postcode = '';
  public $shipping_address_1 = '';
  public $shipping_address_2 = '';
  public $shipping_city = '';
  public $shipping_zone = '';
  public $shipping_postcode = '';
  // required
  public $confirm_url = '';
  // required
  public $cancel_url = '';
  public $status_url = '';
  public $items = [];
}

class PayFlexProduct {
  public $name = '';
  public $product_id = '';
  public $quantity = '';
  public $price = '';
}

const CURL_OK = 0;

class PayFlexService {
  /**
   * The access token is cached in Configuration rather than on disk, so it is
   * never reachable over HTTP and is scoped to the shop like every other setting.
   */
  const TOKEN_CACHE_KEY = 'PAYFLEX_API_TOKEN';
  const TOKEN_CACHE_TTL = 60;

  public $environments = array();
  public $log;

  /**
   * Set whenever a call below returns false, so callers can log or display
   * a reason without needing to catch an exception.
   */
  public $lastError = null;

  private $env = '';
  private $clientId = '';
  private $secret = '';

  public function __construct($env, $clientId, $secret) {
    $this->createEnvironments();
    $this->log = new PPLog();
    if($env != 'develop' && $env != 'production') {
      throw new Exception('Bad $env parameter');
    }
    if(empty($clientId) || empty($secret)) {
      throw new Exception('Need clientId and secret');
    }
    $this->env = $env;
    $this->clientId = $clientId;
    $this->secret = $secret;
  }

  private function createEnvironments() {
    $this->environments["develop"] = array(
      "name"          => "Sandbox Test",
      "api_url"       => "https://api.uat.payflex.co.za",
      "auth_url"      => "https://auth-uat.payflex.co.za/auth/merchant",
      "web_url"       => "https://api.uat.payflex.co.za",
      "auth_audience" => "https://auth-dev.payflex.co.za",
    );
    $this->environments["production"] = array(
        "name"          => "Production",
        "api_url"       => "https://api.payflex.co.za",
        "auth_url"      => "https://auth.payflex.co.za/auth/merchant",
        "web_url"       => "https://api.payflex.co.za",
        "auth_audience" => "https://auth-production.payflex.co.za",
    );
  }

  /**
   * Get a token from auth0 so we can do stuff - "login"
   * $env = 'develop' or 'production'
   * $clientId = auth0 clientid
   * $secret = auth0 secret
   * @return string|false Access token, or false on failure (see $this->lastError).
   */
  public function getAuthorizationCode()
  {
      if ($this->env != 'develop' && $this->env != 'production') {
          $this->lastError = 'Bad $env parameter';
          return false;
      }
      $tokenFromCache = $this->getCachedToken();
      if ($tokenFromCache !== false) {
          return $tokenFromCache;
      }

      $freshToken = $this->getTokenApiCall();
      if ($freshToken === false) {
          return false;
      }
      $this->storeToken($freshToken);
      return $freshToken;
  }

  /**
   * Ties a cached token to the environment and client id it was issued for, so
   * changing either one discards it instead of reusing another account's token.
   */
  private function tokenFingerprint()
  {
      return md5($this->env . '|' . $this->clientId);
  }

  /**
   * @return string|false Cached token while it is still valid, false otherwise.
   */
  private function getCachedToken()
  {
      if (!class_exists('Configuration')) {
          return false;
      }

      $cached = json_decode((string) Configuration::get(self::TOKEN_CACHE_KEY), true);
      if (!is_array($cached) || !isset($cached['token'], $cached['expires'], $cached['fingerprint'])) {
          return false;
      }
      if ($cached['fingerprint'] !== $this->tokenFingerprint() || (int) $cached['expires'] <= time()) {
          return false;
      }

      return $cached['token'];
  }

  private function storeToken($token)
  {
      if (!class_exists('Configuration')) {
          return;
      }

      Configuration::updateValue(self::TOKEN_CACHE_KEY, json_encode(array(
          'token' => $token,
          'expires' => time() + self::TOKEN_CACHE_TTL,
          'fingerprint' => $this->tokenFingerprint(),
      )));
  }

  /**
   * @return string|false Access token, or false on failure (see $this->lastError).
   */
  public function getTokenApiCall(){
    $AuthURL = $this->environments[$this->env]['auth_url'];
    $Audience = $this->environments[$this->env]['auth_audience'];

    $AuthBody = (object) array(
      'client_id'     => $this->clientId,
      'client_secret' => $this->secret,
      'audience'      => $Audience,
      'grant_type'    => 'client_credentials',
    );

    $args = array(
        'method' => 'POST',
        'headers' => array('Content-Type' => 'application/json'),
        'body' => $AuthBody,
    );

    $result = $this->sendCurl($AuthURL, $args);
    if (!$result['success']) {
        $this->lastError = $result['error'];
        return false;
    }

    $response = json_decode($result['body']);
    if (json_last_error() !== JSON_ERROR_NONE || !isset($response->access_token)) {
        $this->lastError = 'Error getting auth token';
        return false;
    }
    return $response->access_token;

  }
  private function apiUrl() {
    return $this->environments[$this->env]['api_url'];
  }

  private function orderUrl() {
    return $this->apiUrl() . '/order/productSelect';
  }
  private function transactionStatusCheckUrl($partpayId) {
    return $this->apiUrl() . '/order/'.$partpayId;
  }
  private function configurationUrl() {
    return $this->apiUrl() . '/configuration';
  }
  /**
   * @return object|false Merchant configuration, or false on failure (see $this->lastError).
   */
  public function getMerchantConfiguration()
  {
    $access_token = $this->getAuthorizationCode();
    if ($access_token === false) {
        return false;
    }
    $args = array(
        'headers' => array(
          'Content-Type' => 'application/json',
          'Authorization' => 'Bearer '. $access_token
        )
      );
    $result = $this->sendCurl($this->configurationUrl(), $args);
    if (!$result['success']) {
        $this->lastError = $result['error'];
        return false;
    }
    $body = json_decode($result['body']);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $this->lastError = 'Invalid response received from Payflex configuration endpoint';
        return false;
    }
    return $body;
  }

  public function createOrderBody($order, $products, $pluginVersion = '2.1.0') {
    $shippingAmount = !empty($order->subtotal) ? (float)$order->total - (float)$order->subtotal : 0.0;

    $ecommercePlatform = defined('_PS_VERSION_') ? 'PrestaShop ' . _PS_VERSION_ : 'PrestaShop';

    $items = array();
    foreach ($products as $product) {
      $items[] = array(
        'name'     => (string) substr($product->name, 0, 26),
        'sku'      => (string) substr($product->product_id, 0, 12),
        'quantity' => (int) $product->quantity,
        'price'    => (float) $product->price,
      );
    }

    $body = array(
      'amount'   => (float) $order->total,
      'consumer' => array(
        'phoneNumber' => (string) $order->payment_phone,
        'givenNames'  => (string) $order->payment_firstname,
        'surname'     => (string) $order->payment_lastname,
        'email'       => (string) $order->email,
      ),
      'billing' => array(
        'addressLine1' => (string) $order->payment_address_1,
        'addressLine2' => (string) $order->payment_address_2,
        'city'         => (string) $order->payment_city,
        'suburb'       => (string) $order->payment_city,
        'state'        => (string) $order->payment_zone,
        'postcode'     => (string) $order->payment_postcode,
      ),
      'shipping' => array(
        'addressLine1' => (string) $order->shipping_address_1,
        'addressLine2' => (string) $order->shipping_address_2,
        'city'         => (string) $order->shipping_city,
        'suburb'       => (string) $order->shipping_city,
        'state'        => (string) $order->shipping_zone,
        'postcode'     => (string) $order->shipping_postcode,
      ),
      'description' => 'string',
      'items'       => $items,
      'merchant'    => array(
        'redirectConfirmUrl' => $order->confirm_url . '&status=confirmed',
        'redirectCancelUrl'  => $order->cancel_url . '&status=cancelled',
      ),
      'merchantReference' => (string) $order->order_id,
      'token'             => (string) $order->order_id,
      'taxAmount'         => $shippingAmount,
      'shippingAmount'    => $shippingAmount,
      'merchantSystemInformation' => array(
        'php_version'         => phpversion(),
        'prestashop_version'  => $ecommercePlatform,
        'plugin_version'      => $pluginVersion,
        'platform'            => 'PrestaShop',
      ),
    );

    return json_encode($body);
  }
  /**
   * @return array|false Decoded transaction status, or false on failure (see $this->lastError).
   */
  public function getTransactionStatus($partpayId)
  {
    // Get the authorization token
    $access_token = $this->getAuthorizationCode();
    if ($access_token === false) {
        return false;
    }
    $order_args = array(
      'method' => 'GET',
      'headers' => array(
        'Content-Type' => 'application/json',
        'Authorization' => 'Bearer '. $access_token
      ),
      'timeout' => 30
    );
    $result = $this->sendCurl($this->transactionStatusCheckUrl($partpayId), $order_args);
    if (!$result['success']) {
        $this->lastError = $result['error'];
        return false;
    }
    $order_response = json_decode($result['body'], true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $this->lastError = 'Invalid response received from Payflex order status endpoint';
        return false;
    }
    return $order_response;
  }
  // PayFlexOrder $order,
  // PayFlexProduct[] $products
  /**
   * @return string|false Checkout redirect URL, or false on failure (see $this->lastError).
   */
  public function getCheckoutUrl($order) {

    // Get the authorization token
    $access_token = $this->getAuthorizationCode();
    if ($access_token === false) {
        return false;
    }

    $OrderBodyString = $this->createOrderBody($order, $order->items);
    $OrderBody = json_decode($OrderBodyString);

    $order_args = array(
      'method' => 'POST',
      'headers' => array(
        'Content-Type' => 'application/json',
        'Authorization' => 'Bearer '. $access_token
      ),
      'body' => $OrderBody,
      'timeout' => 30
    );

    $result = $this->sendCurl($this->orderUrl(), $order_args);
    if (!$result['success']) {
        $this->lastError = $result['error'];
        return false;
    }

    $order_body = json_decode($result['body']);
    if (json_last_error() !== JSON_ERROR_NONE || empty($order_body->redirectUrl)) {
        $this->lastError = 'Invalid response received from Payflex order endpoint';
        return false;
    }
    $redirect = $order_body->redirectUrl;

    $cartId = (int) $order->order_id;
    $getPayflexRow = Db::getInstance()->executeS(
      'SELECT id FROM `' . _DB_PREFIX_ . 'PayFlex` WHERE cart_id = ' . $cartId
    );

    if (!empty($getPayflexRow)) {
      Db::getInstance()->update('PayFlex', array(
        'token'      => $order_body->token,
        'url'        => $redirect,
        'expire'     => $order_body->expiryDateTime,
        'partpay_id' => $order_body->orderId,
        'consumed'   => 0,
      ), 'cart_id = ' . $cartId);
    } else {
      Db::getInstance()->insert('PayFlex', array(
        'token'      => $order_body->token,
        'url'        => $redirect,
        'expire'     => $order_body->expiryDateTime,
        'cart_id'    => $cartId,
        'partpay_id' => $order_body->orderId,
        'consumed'   => 0,
      ));
    }

    return $redirect;
  }

  /**
   * POST / GET to a URL. For example:
   * $args = array(
   *   'method' => 'GET',
   *   'headers' => array('Content-Type' => 'application/json'),
   *   'body' => json_decode('{
   *       "client_id":"blarg",
   *       "client_secret":"derp",
   *       "audience":"whoknows",
   *       "grant_type":"client_credentials"
   *   }')
   * );
   */
  /**
   * Always returns an array with the same three keys, so callers never have
   * to guess whether they got back a body or an error object:
   *   'success' => bool
   *   'body'    => string|null   raw response body, only set when success is true
   *   'error'   => string|null   message, only set when success is false
   */
  public function sendCurl($url, $data) {
    $ch = curl_init($url);

    $allHeaders = array();
    foreach($data['headers'] as $key => $value) {
      $allHeaders[] = $key . ': ' . $value;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $allHeaders);

    if (isset($data['method']) AND $data['method'] === 'POST') {
      curl_setopt($ch, CURLOPT_POST, 1);
      curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data['body']));
    } else {
      curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 1);
    curl_setopt($ch, CURLOPT_FORBID_REUSE, 1);
    curl_setopt($ch, CURLOPT_FRESH_CONNECT, 1);

    $body = curl_exec($ch);

    if (curl_errno($ch) != CURL_OK) {
      $error = 'POST Error: ' . curl_error($ch) . ' URL: ' . $url;
      curl_close($ch);
      return array('success' => false, 'body' => null, 'error' => $error);
    }

    $info = curl_getinfo($ch);
    curl_close($ch);

    if ($info['http_code'] != 200 && $info['http_code'] != 201) {
      if ($info['http_code'] == 401
        || $info['http_code'] == 404
        || $info['http_code'] == 403) {
        $error = 'Please check the API Key and Password';
      } else {
        $error = 'Error connecting to Payflex: ' . $info['http_code'];
      }
      return array('success' => false, 'body' => null, 'error' => $error);
    }

    return array('success' => true, 'body' => $body, 'error' => null);
  }

}

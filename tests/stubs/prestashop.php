<?php

/**
 * Small doubles for the PrestaShop classes the module uses.
 *
 * State lives in Shop and is cleared before every test by TestCase::setUp().
 */

// phpcs:ignoreFile

namespace {
 /** In-memory state of the fake store. */
 final class Shop
 {
  public static array $config = [];
  public static array $logs = [];
  public static array $mails = [];
  public static array $orders = [];
  public static array $payments = [];
  public static array $histories = [];
  public static array $records = [];
  public static array $states = [];
  public static array $stock = [];
  public static array $request = [];
  public static array $paymentModules = [];
  public static array $currencies = [];
  public static array $assigned = [];
  public static ?string $redirect = null;
  public static array $sql = [];
  public static array $dbResults = [];
  public static array $fail = [];
  public static bool $tokenValid = true;
  public static bool $delivered = false;

  public static function reset(): void
  {
   foreach ((new ReflectionClass(self::class))->getDefaultProperties() as $name => $value) {
    self::$$name = $value;
   }
  }

  public static function fails(string $what): bool
  {
   if (in_array($what, self::$fail, true)) {
    return true;
   }
   if (in_array('throw:' . $what, self::$fail, true)) {
    throw new PrestaShopException($what . ' broke');
   }
   return false;
  }
 }

 class PrestaShopException extends Exception {}

 function pSQL(mixed $value, $html = false)
 {
  return addslashes($html ? (string)$value : strip_tags((string)$value));
 }

 class Configuration
 {
  public static function get(string $key)
  {
   return Shop::$config[$key] ?? false;
  }
  public static function getGlobalValue(string $key)
  {
   return self::get($key);
  }
  public static function updateValue(string $key, mixed $value)
  {
   Shop::$config[$key] = $value;
   return true;
  }
  public static function updateGlobalValue(string $key, mixed $value)
  {
   return self::updateValue($key, $value);
  }
  public static function deleteByName(string $key)
  {
   unset(Shop::$config[$key]);
   return true;
  }
 }

 class PrestaShopLogger
 {
  public static function addLog(string $message, $severity = 1, $error = null, $type = null, $id = null, $duplicate = false)
  {
   Shop::$logs[] = [$severity, $message];
  }
 }

 class Db
 {
  public const REPLACE = 3;
  public static function getInstance()
  {
   return new self();
  }
  private function run(string $sql)
  {
   Shop::$sql[] = $sql;
   return array_shift(Shop::$dbResults);
  }
  public function execute(string $sql, $cache = true)
  {
   return $this->run($sql) ?? true;
  }
  public function executeS(string $sql, $array = true, $cache = true)
  {
   return $this->run($sql) ?? [];
  }
  public function getRow(string $sql, $cache = true)
  {
   return $this->run($sql) ?? false;
  }
  public function getValue(string $sql, $cache = true)
  {
   return $this->run($sql) ?? false;
  }
  public function insert(string $table, array $data, $nulls = false, $cache = true, $type = 1)
  {
   return $this->run(($type === self::REPLACE ? 'REPLACE ' : 'INSERT ') . $table . ' ' . json_encode($data)) ?? true;
  }
  public function update(string $table, array $data, $where = '', $limit = 0, $nulls = false, $cache = true)
  {
   return $this->run('UPDATE ' . $table . ' ' . json_encode($data) . ' WHERE ' . $where) ?? true;
  }
  public function delete(string $table, $where = '', $limit = 0, $cache = true)
  {
   return $this->run('DELETE ' . $table . ' WHERE ' . $where) ?? true;
  }
 }

 class Validate
 {
  public static function isLoadedObject(mixed $object)
  {
   return is_object($object) && $object->id > 0;
  }
 }

 /** Loads its properties from Shop::$records[class][id]. */
 class Record
 {
  public $id = 0;
  public function __construct($id = null)
  {
   foreach (Shop::$records[static::class][(int)$id] ?? [] as $name => $value) {
    $this->$name = $value;
   }
   $this->id = isset(Shop::$records[static::class][(int)$id]) ? (int)$id : 0;
  }
 }

 class Language
 {
  public $id = 1;
  public static function getLanguages($active = true)
  {
   return [['id_lang' => 1, 'locale' => 'en-US'], ['id_lang' => 2, 'locale' => 'de-DE']];
  }
 }

 class Currency extends Record
 {
  public $iso_code = '';
  public $precision = 2;
  public static function getIdByIsoCode(string $iso)
  {
   foreach (Shop::$records['Currency'] ?? [] as $id => $row) {
    if ($row['iso_code'] === $iso) {
     return $id;
    }
   }
   return 0;
  }
  public static function checkPaymentCurrencies(int $moduleId)
  {
   return Shop::$currencies;
  }
 }

 class Customer extends Record
 {
  public $email = '';
  public $secure_key = '';
 }

 class Cart extends Record
 {
  public const BOTH = 3;
  public $id_customer = 0;
  public $id_currency = 1;
  public $id_address_delivery = 1;
  public $id_address_invoice = 1;
  public $total = 0.0;
  public $products = [];
  public mixed $copy = null;
  public function getOrderTotal($tax = true, $type = 3)
  {
   return $this->total;
  }
  public function getProducts()
  {
   return $this->products;
  }
  public function nbProducts()
  {
   return count($this->products);
  }
  public function orderExists()
  {
   return (bool)Order::getIdByCartId($this->id);
  }
  public function duplicate()
  {
   return $this->copy;
  }
 }

 class CartRule
 {
  public static function autoAddToCart(Context $context)
  {
   Shop::$assigned['cart_rules'] = true;
  }
 }

 class OrderPayment
 {
  public $transaction_id = '';
  public $amount = 0.0;
  public function update()
  {
   return !Shop::fails('payment_update');
  }
 }

 class Order extends Record
 {
  public $module = 'mobipaid';
  public $reference = '';
  public $id_cart = 0;
  public $id_customer = 0;
  public $id_currency = 1;
  public $current_state = 0;
  public $total_paid_tax_incl = 0.0;
  public $total_discounts_tax_incl = 0.0;
  public function __construct($id = null)
  {
   parent::__construct($id);
  }
  public static function getByReference(string $reference)
  {
   return array_filter(Shop::$orders, static fn($o) => $o->reference === $reference);
  }
  public static function getIdByCartId(int $cartId)
  {
   foreach (Shop::$orders as $o) {
    if ($o->id_cart === (int)$cartId) {
     return $o->id;
    }
   }
   return false;
  }
  public function getOrderPayments()
  {
   return Shop::$payments[$this->reference] ?? [];
  }
  public function addOrderPayment(string $amount, $method = null, $transactionId = null)
  {
   if (Shop::fails('add_payment')) {
    return false;
   }
   $payment = new OrderPayment();
   $payment->amount = (float)$amount;
   $payment->transaction_id = $transactionId;
   Shop::$payments[$this->reference][] = $payment;
   return true;
  }
  public function hasBeenDelivered()
  {
   return Shop::$delivered;
  }
 }

 class OrderHistory
 {
  public $id = 0;
  public ?int $id_order = null;
  public ?int $id_employee = null;
  private ?int $state = null;
  public function changeIdOrderState(int $state, Order $order, $useExisting = false)
  {
   Shop::fails('state');
   $this->state = $state;
   $order->current_state = $state;
  }
  public function add($auto = true)
  {
   if (Shop::fails('history')) {
    return false;
   }
   $this->id = 1;
   Shop::$histories[] = [$this->id_order, $this->state, false];
   return true;
  }
  public function addWithemail($auto = true)
  {
   if (Shop::fails('history')) {
    return false;
   }
   $this->id = 1;
   Shop::$histories[] = [$this->id_order, $this->state, true];
   return !Shop::fails('status_mail');
  }
 }

 class OrderState extends Record
 {
  public $deleted = false;
  public $name = [];
  public ?string $module_name = null;
  public ?string $color = null;
  public bool $send_email = true;
  public ?bool $invoice = null;
  public bool $logable = true;
  public ?bool $paid = null;
  public ?bool $hidden = null;
  public ?bool $unremovable = null;
  public function add()
  {
   if (Shop::fails('order_state')) {
    return false;
   }
   $this->id = 19;
   Shop::$states[] = $this;
   return true;
  }
  public function update()
  {
   Shop::$states[] = $this;
   return true;
  }
 }

 class OrderSlip
 {
  public $id_order = 0;
  public $amount = 0.0;
  public $total_products_tax_incl = 0.0;
  public $total_shipping_tax_incl = 0.0;
 }

 class OrderDetail extends Record
 {
  public $product_id = 0;
  public $product_attribute_id = 0;
  public $id_shop = 1;
  public $product_quantity = 0;
  public $product_quantity_reinjected = 0;
 }

 class StockAvailable
 {
  public static function updateQuantity(int $product, int $attribute, int $delta, $shop = null)
  {
   Shop::$stock[] = [$product, $attribute, $delta, $shop];
  }
 }

 class Mail
 {
  public static function Send(int $lang, string $template, string $subject, array $vars, string $to, $toName = null, $from = null, $fromName = null, $attachment = null, $smtp = null, $path = null, $die = false, $shop = null)
  {
   if (Shop::fails('mail')) {
    return false;
   }
   Shop::$mails[] = compact('lang', 'template', 'subject', 'vars', 'to', 'toName', 'shop');
   return true;
  }
 }

 class Media
 {
  public static function getMediaPath(string $path)
  {
   return '/modules/mobipaid/views/img/' . basename($path);
  }
 }

 class Tools
 {
  public static function ps_round(mixed $value, $precision = 0)
  {
   return round($value, $precision);
  }
  public static function getValue(string $key, $default = false)
  {
   return Shop::$request[$key] ?? $default;
  }
  public static function isSubmit(string $key)
  {
   return isset(Shop::$request[$key]);
  }
  public static function getToken($page = true)
  {
   return 'form-token';
  }
  public static function getAdminTokenLite(string $tab)
  {
   return 'admin-token';
  }
  public static function getRemoteAddr()
  {
   return '203.0.113.7';
  }
  public static function redirect(string $url)
  {
   Shop::$redirect = $url;
  }
 }

 class Link
 {
  public function getModuleLink(string $module, $controller = 'default', array $params = [], $ssl = null)
  {
   return 'https://shop.test/module/' . $module . '/' . $controller . ($params ? '?' . http_build_query($params) : '');
  }
  public function getAdminLink(string $controller, bool $withToken = true, array $sfRouteParams = [], array $params = [])
  {
   $token = $withToken ? ['token' => 'admin-token'] : [];
   return 'https://shop.test/admin/index.php?' . http_build_query(['controller' => $controller] + $params + $token);
  }
  public function getPageLink(string $page, $ssl = null, $lang = null, $params = null)
  {
   return 'https://shop.test/' . $page . ($params ? '?' . http_build_query($params) : '');
  }
 }

 class Context
 {
  private static ?self $instance = null;
  public ?Cart $cart = null;
  public ?Customer $customer = null;
  public ?object $cookie = null;
  public ?object $smarty = null;
  public ?Link $link = null;
  public ?Language $language = null;
  public static function getContext()
  {
   return self::$instance ??= new self();
  }
  public static function fresh(): self
  {
   $c = self::$instance = new self();
   $c->link = new Link();
   $c->language = new Language();
   $c->cart = new Cart();
   $c->customer = new Customer();
   $c->smarty = new class() {
    public function assign(array|string $name, $value = null)
    {
     Shop::$assigned = array_merge(Shop::$assigned, is_array($name) ? $name : [$name => $value]);
    }
   };
   $c->cookie = new class() {
    public function __set(string $key, $value)
    {
     $this->$key = $value;
    }
    public $id_cart = 0;
    public $written = false;
    public function write()
    {
     $this->written = true;
    }
   };
   return $c;
  }
 }

 class Module
 {
  public int $id = 82;
  public ?string $name = null;
  public ?string $tab = null;
  public ?string $version = null;
  public ?string $author = null;
  public ?string $module_key = null;
  public ?array $ps_versions_compliancy = null;
  public ?array $controllers = null;
  public ?int $need_instance = null;
  public ?bool $bootstrap = null;
  public ?string $displayName = null;
  public ?string $description = null;
  public ?string $confirmUninstall = null;
  public bool $active = true;
  public array $_errors = [];
  public ?bool $currencies = null;
  public ?string $currencies_mode = null;
  public ?string $currentOrderReference = null;
  public $registered = [], $unregistered = [];
  protected ?Context $context = null;
  public function __construct()
  {
   $this->context = Context::getContext();
  }
  public $folder = '';
  public function getLocalPath()
  {
   return $this->folder;
  }
  public function install()
  {
   return true;
  }
  public function uninstall()
  {
   return true;
  }
  public function registerHook(array|string $hooks)
  {
   $this->registered = array_merge($this->registered, (array)$hooks);
   return true;
  }
  public function unregisterHook(string $hook)
  {
   $this->unregistered[] = $hook;
   return true;
  }
  public function l(string $string, $specific = false, $locale = null)
  {
   return $string;
  }
  public function fetch(string $template)
  {
   return 'fetched ' . $template;
  }
  public function display(string $file, string $template)
  {
   return 'displayed ' . $template;
  }
  public function displayConfirmation(string $text)
  {
   return '<ok>' . $text . '</ok>';
  }
  public function displayError(string $text)
  {
   return '<error>' . $text . '</error>';
  }
  public function getCurrency($id = null)
  {
   return Shop::$currencies;
  }
  public static function getPaymentModules()
  {
   return Shop::$paymentModules;
  }
 }

 class PaymentModule extends Module
 {
  /** PrestaShop calls this hook before each e-mail; a module may override it to stop one. */
  public function hookActionEmailSendBefore(array $params)
  {
   return true;
  }
  public function validateOrder(int $cartId, int $state, float $paid, $method = '', $message = null, $extra = [], $currency = null, $noTouch = false, $secureKey = false)
  {
   Shop::fails('validate');
   $cart = new Cart($cartId);
   $order = new Order();
   $order->id = 100 + $cartId;
   $order->id_cart = $cartId;
   $order->id_customer = $cart->id_customer;
   $order->reference = 'REF' . $cartId;
   $order->current_state = $state;
   $order->total_paid_tax_incl = $paid;
   Shop::$orders[] = $order;
   $this->currentOrderReference = $order->reference;
   $this->hookActionEmailSendBefore(['template' => 'order_conf', 'idLang' => 1, 'subject' => 'Order confirmation', 'templateVars' => ['{products}' => '<tr>Mug</tr>'], 'to' => 'jane@example.test', 'toName' => 'Jane', 'idShop' => 1]);
   return true;
  }
 }

 class AdminController
 {
  public static $currentIndex = 'index.php?controller=AdminModules';
 }

 class HelperForm
 {
  public ?Module $module = null;
  public ?string $name_controller = null;
  public ?string $token = null;
  public ?string $currentIndex = null;
  public ?int $default_form_language = null;
  public ?string $submit_action = null;
  public ?array $fields_value = null;
  public function generateForm(array $forms)
  {
   Shop::$assigned['form'] = $forms[0]['form'];
   Shop::$assigned['values'] = $this->fields_value;
   Shop::$assigned['action'] = $this->currentIndex . ($this->token ? '&token=' . $this->token : '');
   return '<form>';
  }
 }

 class ModuleFrontController
 {
  public $errors = [];
  public ?Context $context = null;
  public $module;
  public function isTokenValid()
  {
   return Shop::$tokenValid;
  }
  public function redirectWithNotifications(string $url)
  {
   Shop::$redirect = $url;
  }
 }
}

namespace PrestaShop\PrestaShop\Core\Module\Exception {
 class ModuleErrorException extends \Exception {}
}

namespace PrestaShop\PrestaShop\Core\Payment {
 class PaymentOption
 {
  public array $values = [];
  public function __call(string $name, array $arguments)
  {
   $this->values[substr($name, 3)] = $arguments[0];
   return $this;
  }
 }
}

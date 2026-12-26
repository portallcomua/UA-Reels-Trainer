<?php
if (!defined('ABSPATH')) exit;

/**
 * Independent learner referral programme.
 * Commissions are created only from confirmed learner payments.
 */
final class UA_Reels_Trainer_Partners {
 const OPTION = 'uart_partner_settings';
 const DB_VERSION = '1.0.0';
 const RATE = 20;
 const MIN_PAYOUT = 100;
 private static $instance;

 public static function instance() {
  if (!self::$instance) self::$instance = new self();
  return self::$instance;
 }

 public static function activate() {
  global $wpdb;
  require_once ABSPATH . 'wp-admin/includes/upgrade.php';
  $c = $wpdb->get_charset_collate();
  $ledger = $wpdb->prefix . 'uart_partner_ledger';
  $payouts = $wpdb->prefix . 'uart_partner_payouts';
  dbDelta("CREATE TABLE $ledger (
   id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
   partner_id bigint(20) unsigned NOT NULL,
   referred_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
   order_id varchar(190) NOT NULL DEFAULT '',
   wallet varchar(20) NOT NULL DEFAULT 'cash',
   entry_type varchar(30) NOT NULL,
   amount decimal(18,4) NOT NULL DEFAULT 0,
   currency varchar(10) NOT NULL DEFAULT 'USD',
   status varchar(20) NOT NULL DEFAULT 'available',
   entry_key varchar(190) NOT NULL,
   description varchar(255) NOT NULL DEFAULT '',
   created_at datetime NOT NULL,
   updated_at datetime NOT NULL,
   PRIMARY KEY  (id),
   UNIQUE KEY entry_key (entry_key),
   KEY partner_wallet (partner_id,wallet),
   KEY referred_user_id (referred_user_id),
   KEY order_id (order_id),
   KEY status (status)
  ) $c;");
  dbDelta("CREATE TABLE $payouts (
   id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
   partner_id bigint(20) unsigned NOT NULL,
   amount decimal(18,4) NOT NULL DEFAULT 0,
   currency varchar(10) NOT NULL DEFAULT 'USD',
   paypal_email varchar(190) NOT NULL,
   status varchar(20) NOT NULL DEFAULT 'pending',
   ledger_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
   admin_note text NULL,
   created_at datetime NOT NULL,
   updated_at datetime NOT NULL,
   PRIMARY KEY  (id),
   KEY partner_id (partner_id),
   KEY status (status)
  ) $c;");
  if (!get_option(self::OPTION)) add_option(self::OPTION, array('attribution_days'=>30), '', 'no');
  update_option('uart_partner_db_version', self::DB_VERSION, false);
 }

 private function __construct() {
  if (get_option('uart_partner_db_version') !== self::DB_VERSION) self::activate();
  add_action('init', array($this, 'capture_referral'), 1);
  add_action('uart_partner_cleanup_reservations', array($this, 'cleanup_reservations'));
  add_action('user_register', array($this, 'attach_referral'), 20, 1);
  add_action('uart_payment_confirmed', array($this, 'payment_confirmed'), 10, 6);
  add_action('uart_payment_refunded', array($this, 'payment_refunded'), 10, 2);
  add_action('admin_menu', array($this, 'admin_menu'), 100);
  add_action('admin_post_uart_partner_preference', array($this, 'save_preference'));
  add_action('admin_post_uart_partner_convert', array($this, 'convert_balance'));
  add_action('admin_post_uart_partner_payout', array($this, 'request_payout'));
  add_action('admin_post_uart_partner_payout_decision', array($this, 'payout_decision'));
  add_action('admin_post_uart_partner_export', array($this, 'export_csv'));
  add_shortcode('uart_partner_dashboard', array($this, 'shortcode'));
  if (!wp_next_scheduled('uart_partner_cleanup_reservations')) wp_schedule_event(time()+HOUR_IN_SECONDS, 'daily', 'uart_partner_cleanup_reservations');
 }

 private function ledger_table() { global $wpdb; return $wpdb->prefix . 'uart_partner_ledger'; }
 private function payouts_table() { global $wpdb; return $wpdb->prefix . 'uart_partner_payouts'; }

 private function referral_code($uid) {
  $code = (string) get_user_meta($uid, '_uart_referral_code', true);
  if (!$code) {
   do { $code = strtolower(wp_generate_password(12, false, false)); $code = preg_replace('/[^a-z0-9]/', '', $code); } while (strlen($code) < 8 || $this->user_by_code($code));
   update_user_meta($uid, '_uart_referral_code', $code);
  }
  return $code;
 }

 private function user_by_code($code) {
  $users = get_users(array('meta_key'=>'_uart_referral_code','meta_value'=>$code,'number'=>1,'fields'=>'ID'));
  return $users ? absint($users[0]) : 0;
 }

 public function capture_referral() {
  if (empty($_GET['ref'])) return;
  $code = sanitize_text_field(wp_unslash($_GET['ref']));
  $code = strtolower(preg_replace('/[^a-z0-9]/', '', $code));
  if (strlen($code) < 6) return;
  $partner = $this->user_by_code($code);
  if (!$partner || (is_user_logged_in() && $partner === get_current_user_id())) return;
  $days = 30;
  $settings = get_option(self::OPTION, array());
  if (isset($settings['attribution_days'])) $days = min(90, max(1, absint($settings['attribution_days'])));
  $secure = is_ssl();
  if (PHP_VERSION_ID >= 70300) {
   setcookie('uart_ref', $code, array('expires'=>time()+$days*DAY_IN_SECONDS,'path'=>COOKIEPATH ?: '/','domain'=>(defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) ? COOKIE_DOMAIN : '','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax'));
  } else {
   setcookie('uart_ref', $code, time()+$days*DAY_IN_SECONDS, COOKIEPATH ?: '/', COOKIE_DOMAIN, $secure, true);
  }
  $_COOKIE['uart_ref'] = $code;
 }

 public function attach_referral($uid) {
  if (get_user_meta($uid, '_uart_referrer_id', true)) return;
  $code = sanitize_text_field(wp_unslash($_COOKIE['uart_ref'] ?? ''));
  $partner = $code ? $this->user_by_code($code) : 0;
  if (!$partner || $partner === (int)$uid) return;
  update_user_meta($uid, '_uart_referrer_id', $partner);
  update_user_meta($uid, '_uart_referral_attached_at', time());
  setcookie('uart_ref', '', time()-DAY_IN_SECONDS, COOKIEPATH ?: '/', defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '', is_ssl(), true);
  unset($_COOKIE['uart_ref']);
 }

 private function add_entry($data) {
  global $wpdb;
  $now = gmdate('Y-m-d H:i:s');
  $row = array(
   'partner_id'=>absint($data['partner_id']),
   'referred_user_id'=>absint($data['referred_user_id'] ?? 0),
   'order_id'=>sanitize_text_field($data['order_id'] ?? ''),
   'wallet'=>sanitize_key($data['wallet'] ?? 'cash'),
   'entry_type'=>sanitize_key($data['entry_type'] ?? 'adjustment'),
   'amount'=>(float)$data['amount'],
   'currency'=>strtoupper(preg_replace('/[^A-Z]/','', $data['currency'] ?? 'USD')),
   'status'=>sanitize_key($data['status'] ?? 'available'),
   'entry_key'=>sanitize_text_field($data['entry_key']),
   'description'=>sanitize_text_field($data['description'] ?? ''),
   'created_at'=>$now,
   'updated_at'=>$now
  );
  $ok = $wpdb->insert($this->ledger_table(), $row);
  return $ok ? (int)$wpdb->insert_id : 0;
 }

 public function payment_confirmed($buyer_id, $amount, $currency, $order_id, $plan_key, $provider) {
  $buyer_id = absint($buyer_id);
  $partner_id = absint(get_user_meta($buyer_id, '_uart_referrer_id', true));
  $amount = (float)$amount;
  $currency = strtoupper(preg_replace('/[^A-Z]/','', (string)$currency));
  $order_id = sanitize_text_field((string)$order_id);
  if (!$partner_id || $partner_id === $buyer_id || $amount <= 0 || !$order_id || !$currency) return;
  $mode = get_user_meta($partner_id, '_uart_partner_reward_mode', true);
  $wallet = $mode === 'discount' ? 'discount' : 'cash';
  $commission = round($amount * self::RATE / 100, 2);
  if ($commission <= 0) return;
  $this->add_entry(array(
   'partner_id'=>$partner_id,'referred_user_id'=>$buyer_id,'order_id'=>$order_id,
   'wallet'=>$wallet,'entry_type'=>'commission','amount'=>$commission,'currency'=>$currency,
   'status'=>'available','entry_key'=>'commission:'.$order_id,
   'description'=>'20% commission: '.$plan_key.' ('.$provider.')'
  ));
 }

 public function payment_refunded($order_id, $buyer_id = 0) {
  global $wpdb;
  $order_id = sanitize_text_field((string)$order_id);
  if (!$order_id) return;
  $t = $this->ledger_table();
  $entry = $wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE entry_key=%s", 'commission:'.$order_id));
  if (!$entry) return;
  $reverse_key = 'reversal:'.$order_id;
  $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE entry_key=%s", $reverse_key));
  if ($exists) return;
  $this->add_entry(array(
   'partner_id'=>$entry->partner_id,'referred_user_id'=>$entry->referred_user_id,'order_id'=>$order_id,
   'wallet'=>$entry->wallet,'entry_type'=>'reversal','amount'=>-1*(float)$entry->amount,
   'currency'=>$entry->currency,'status'=>'available','entry_key'=>$reverse_key,
   'description'=>'Commission reversal after refund or chargeback'
  ));
 }

 public function balance($uid, $wallet = 'cash', $currency = 'USD') {
  global $wpdb; $t = $this->ledger_table();
  return (float)$wpdb->get_var($wpdb->prepare(
   "SELECT COALESCE(SUM(amount),0) FROM $t WHERE partner_id=%d AND wallet=%s AND currency=%s AND status IN ('available','reserved','paid')",
   absint($uid), sanitize_key($wallet), strtoupper($currency)
  ));
 }

 public function discount_balance($uid, $currency = 'USD') {
  return max(0, $this->balance($uid, 'discount', $currency));
 }

 public function reserve_discount($uid, $amount, $currency, $order_id) {
  $amount = round((float)$amount, 2);
  if ($amount <= 0 || $this->discount_balance($uid, $currency) + 0.0001 < $amount) return false;
  return (bool)$this->add_entry(array(
   'partner_id'=>$uid,'wallet'=>'discount','entry_type'=>'discount_reserve','amount'=>-$amount,
   'currency'=>$currency,'status'=>'reserved','entry_key'=>'discount-reserve:'.$order_id,
   'order_id'=>$order_id,'description'=>'Reserved for learner plan checkout'
  ));
 }

 public function settle_discount($order_id) {
  global $wpdb;
  return (bool)$wpdb->update($this->ledger_table(),array('status'=>'available','updated_at'=>gmdate('Y-m-d H:i:s')),array('entry_key'=>'discount-reserve:'.sanitize_text_field($order_id),'status'=>'reserved'));
 }

 public function release_discount($order_id) {
  global $wpdb;
  return (bool)$wpdb->update($this->ledger_table(),array('status'=>'cancelled','updated_at'=>gmdate('Y-m-d H:i:s')),array('entry_key'=>'discount-reserve:'.sanitize_text_field($order_id),'status'=>'reserved'));
 }

 public function refund_discount($uid, $amount, $currency, $order_id) {
  $amount = round((float)$amount, 2);
  if ($amount <= 0) return false;
  return (bool)$this->add_entry(array(
   'partner_id'=>$uid,'wallet'=>'discount','entry_type'=>'discount_refund','amount'=>$amount,
   'currency'=>$currency,'status'=>'available','entry_key'=>'discount-refund:'.$order_id,
   'order_id'=>$order_id,'description'=>'Discount balance restored after payment refund'
  ));
 }

 public function dashboard_html() {
  if (!is_user_logged_in()) return '<div class="uart-partner-panel"><p>Увійдіть, щоб користуватися партнерською програмою.</p></div>';
  $uid = get_current_user_id();
  $code = $this->referral_code($uid);
  $url = add_query_arg('ref', rawurlencode($code), home_url('/'));
  $mode = get_user_meta($uid, '_uart_partner_reward_mode', true);
  if (!in_array($mode, array('cash','discount'), true)) $mode = 'cash';
  $cash = $this->balance($uid, 'cash', 'USD');
  $discount = $this->balance($uid, 'discount', 'USD');
  $q = new WP_User_Query(array('meta_key'=>'_uart_referrer_id','meta_value'=>$uid,'count_total'=>true,'fields'=>'ID','number'=>1));
  $referrals = (int)$q->get_total();
  $ref_users = get_users(array('meta_key'=>'_uart_referrer_id','meta_value'=>$uid,'number'=>50,'orderby'=>'registered','order'=>'DESC'));
  global $wpdb; $t=$this->ledger_table();
  $entries=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE partner_id=%d ORDER BY id DESC LIMIT 8",$uid));
  ob_start(); ?>
  <section class="uart-partner-panel" style="margin:28px 0;padding:20px;border:1px solid #d9e2ec;border-radius:16px;background:#fff;color:#172033">
   <h3 style="margin-top:0">Партнерська програма</h3>
   <p>Запрошуйте друзів і отримуйте <strong><?php echo esc_html(self::RATE); ?>%</strong> з кожної підтвердженої оплати.</p>
   <p><small>Бонусний баланс автоматично застосовується до LiqPay checkout. Зовнішні Freemius checkout-посилання не підтримують списання внутрішніх бонусів.</small></p>
   <label style="display:block;font-weight:600;margin:12px 0 6px">Ваше персональне посилання</label>
   <div style="display:flex;gap:8px;flex-wrap:wrap"><input id="uart-ref-link" readonly value="<?php echo esc_attr($url); ?>" style="flex:1;min-width:220px;padding:10px;border:1px solid #ccd5df;border-radius:8px"><button type="button" class="uart-button" onclick="var x=document.getElementById('uart-ref-link');x.select();if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(x.value)}else{document.execCommand('copy')}this.textContent='Скопійовано';">Скопіювати</button></div>
   <div style="display:flex;gap:12px;flex-wrap:wrap;margin:16px 0">
    <div style="padding:12px 16px;background:#f3f6fa;border-radius:10px"><small>Запрошено</small><div style="font-size:22px;font-weight:700"><?php echo esc_html($referrals); ?></div></div>
    <div style="padding:12px 16px;background:#f3f6fa;border-radius:10px"><small>Грошовий баланс</small><div style="font-size:22px;font-weight:700"><?php echo esc_html(number_format($cash,2).' USD'); ?></div></div>
    <div style="padding:12px 16px;background:#f3f6fa;border-radius:10px"><small>Баланс знижок</small><div style="font-size:22px;font-weight:700"><?php echo esc_html(number_format($discount,2).' USD'); ?></div></div>
   </div>
   <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:14px 0">
    <input type="hidden" name="action" value="uart_partner_preference"><?php wp_nonce_field('uart_partner_preference'); ?>
    <label style="font-weight:600">Як отримувати майбутні винагороди?</label>
    <select name="reward_mode" style="display:block;margin:6px 0 10px;padding:8px"><option value="cash" <?php selected($mode,'cash'); ?>>Грошовий баланс</option><option value="discount" <?php selected($mode,'discount'); ?>>Знижка на власний план</option></select>
    <button class="uart-button" type="submit">Зберегти вибір</button>
   </form>
   <?php if ($cash > 0) : ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:14px 0">
    <input type="hidden" name="action" value="uart_partner_convert"><input type="hidden" name="from_wallet" value="cash"><input type="hidden" name="to_wallet" value="discount"><?php wp_nonce_field('uart_partner_convert'); ?>
    <label>Конвертувати грошовий баланс у знижку (USD): <input type="number" name="amount" min="0.01" max="<?php echo esc_attr(number_format($cash,2,'.','')); ?>" step="0.01" required></label>
    <button class="uart-button uart-button-light" type="submit">Конвертувати в знижку</button>
   </form><?php endif; ?>
   <?php if ($discount > 0) : ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:14px 0">
    <input type="hidden" name="action" value="uart_partner_convert"><input type="hidden" name="from_wallet" value="discount"><input type="hidden" name="to_wallet" value="cash"><?php wp_nonce_field('uart_partner_convert'); ?>
    <label>Конвертувати бонуси у грошовий баланс (USD): <input type="number" name="amount" min="0.01" max="<?php echo esc_attr(number_format($discount,2,'.','')); ?>" step="0.01" required></label>
    <button class="uart-button uart-button-light" type="submit">Конвертувати в гроші</button>
   </form><?php endif; ?>
   <?php if ($cash >= self::MIN_PAYOUT) : ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:14px 0">
    <input type="hidden" name="action" value="uart_partner_payout"><?php wp_nonce_field('uart_partner_payout'); ?>
    <label>Сума виплати (USD): <input type="number" name="amount" min="<?php echo esc_attr(self::MIN_PAYOUT); ?>" max="<?php echo esc_attr(number_format($cash,2,'.','')); ?>" step="0.01" value="<?php echo esc_attr(number_format($cash,2,'.','')); ?>" required></label>
    <label style="display:block;margin:8px 0">PayPal email: <input type="email" name="paypal_email" required></label>
    <button class="uart-button" type="submit">Запросити виплату</button><small style="display:block;margin-top:5px">Мінімальна виплата — $<?php echo esc_html(self::MIN_PAYOUT); ?>. Запити перевіряє адміністратор.</small>
   </form><?php else : ?><p><small>Для запиту грошової виплати потрібно накопичити щонайменше $<?php echo esc_html(self::MIN_PAYOUT); ?>.</small></p><?php endif; ?>
   <h4>Мої реферали</h4>
   <?php if ($ref_users) : ?><table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left">Користувач</th><th style="text-align:left">Реєстрація</th><th style="text-align:left">Статус</th></tr></thead><tbody>
   <?php foreach($ref_users as $ru) : $ra=get_user_meta($ru->ID,'_ua_reels_client_access',true);$active=is_array($ra)&&($ra['status']??'')==='active'&&(!empty($ra['lifetime'])||(int)($ra['expires']??0)>time()); ?>
   <tr><td><?php echo esc_html($ru->display_name); ?></td><td><?php echo esc_html(mysql2date('Y-m-d',$ru->user_registered)); ?></td><td><?php echo $active?'Оплатив':'Ще не оплатив'; ?></td></tr>
   <?php endforeach; ?></tbody></table><?php else : ?><p>Поки що запрошених користувачів немає.</p><?php endif; ?>
   <h4>Останні операції</h4>
   <?php if ($entries) : ?><table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left">Операція</th><th style="text-align:right">Сума</th><th style="text-align:left">Статус</th><th style="text-align:left">Дата</th></tr></thead><tbody>
   <?php foreach($entries as $e) : ?><tr><td><?php echo esc_html($e->description ?: $e->entry_type); ?></td><td style="text-align:right"><?php echo esc_html(number_format((float)$e->amount,2).' '.$e->currency); ?></td><td><?php echo esc_html($e->status); ?></td><td><?php echo esc_html(mysql2date('Y-m-d',$e->created_at)); ?></td></tr><?php endforeach; ?>
   </tbody></table><?php else : ?><p>Поки що операцій немає.</p><?php endif; ?>
  </section>
  <?php return ob_get_clean();
 }

 public function shortcode() { return $this->dashboard_html(); }

 public function save_preference() {
  if (!is_user_logged_in()) wp_die('Login required',401);
  check_admin_referer('uart_partner_preference');
  $mode = sanitize_key($_POST['reward_mode'] ?? 'cash');
  if (!in_array($mode,array('cash','discount'),true)) $mode='cash';
  update_user_meta(get_current_user_id(),'_uart_partner_reward_mode',$mode);
  wp_safe_redirect(wp_get_referer() ?: home_url('/')); exit;
 }

 public function convert_balance() {
  if (!is_user_logged_in()) wp_die('Login required',401);
  check_admin_referer('uart_partner_convert');
  $uid=get_current_user_id(); $amount=round((float)($_POST['amount']??0),2);
  $from=sanitize_key($_POST['from_wallet']??'cash');$to=sanitize_key($_POST['to_wallet']??'discount');
  if (!in_array($from,array('cash','discount'),true)||!in_array($to,array('cash','discount'),true)||$from===$to) wp_die('Invalid wallet conversion',400);
  if ($amount<=0 || $this->balance($uid,$from,'USD')+0.0001<$amount) wp_die('Insufficient balance',400);
  global $wpdb; $key=wp_generate_uuid4(); $wpdb->query('START TRANSACTION');
  $a=$this->add_entry(array('partner_id'=>$uid,'wallet'=>$from,'entry_type'=>'conversion_out','amount'=>-$amount,'currency'=>'USD','entry_key'=>'convert-out:'.$key,'description'=>'Converted to '.$to.' wallet'));
  $b=$this->add_entry(array('partner_id'=>$uid,'wallet'=>$to,'entry_type'=>'conversion_in','amount'=>$amount,'currency'=>'USD','entry_key'=>'convert-in:'.$key,'description'=>'Converted from '.$from.' wallet'));
  if (!$a || !$b) {$wpdb->query('ROLLBACK');wp_die('Could not convert balance',500);}
  $wpdb->query('COMMIT');
  wp_safe_redirect(wp_get_referer() ?: home_url('/')); exit;
 }

 public function request_payout() {
  if (!is_user_logged_in()) wp_die('Login required',401);
  check_admin_referer('uart_partner_payout');
  $uid=get_current_user_id(); $amount=round((float)($_POST['amount']??0),2);
  $email=sanitize_email(wp_unslash($_POST['paypal_email']??''));
  if (!$email || $amount<self::MIN_PAYOUT || $amount>$this->balance($uid,'cash','USD')+0.0001) wp_die('Invalid payout request',400);
  global $wpdb;
  $key='payout-reserve:'.wp_generate_uuid4();
  $entry=$this->add_entry(array('partner_id'=>$uid,'wallet'=>'cash','entry_type'=>'payout_reserve','amount'=>-$amount,'currency'=>'USD','status'=>'reserved','entry_key'=>$key,'description'=>'Reserved for payout request'));
  if (!$entry) wp_die('Could not reserve balance',500);
  $saved=$wpdb->insert($this->payouts_table(),array('partner_id'=>$uid,'amount'=>$amount,'currency'=>'USD','paypal_email'=>$email,'status'=>'pending','ledger_entry_id'=>$entry,'admin_note'=>'','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')));
  if(!$saved){$wpdb->update($this->ledger_table(),array('status'=>'cancelled'),array('id'=>$entry));wp_die('Could not save payout request',500);}
  wp_safe_redirect(wp_get_referer() ?: home_url('/')); exit;
 }

 public function admin_menu() {
  add_submenu_page('ua-reels-trainer','Партнерська програма','Партнерська програма','manage_options','uart-partners',array($this,'admin_page'));
 }

 public function admin_page() {
  if (!current_user_can('manage_options')) return;
  global $wpdb; $p=$wpdb->get_results("SELECT * FROM ".$this->payouts_table()." ORDER BY id DESC LIMIT 100");
  $l=$wpdb->get_results("SELECT * FROM ".$this->ledger_table()." ORDER BY id DESC LIMIT 100");
  echo '<div class="wrap"><h1>Партнерська програма</h1><p>Комісія: <strong>20%</strong>. Мінімальна виплата: <strong>$100</strong>. Грошові виплати наразі проходять після ручного підтвердження адміністратором.</p>';
  echo '<p><a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uart_partner_export'),'uart_partner_export')).'">Експорт партнерських операцій (CSV)</a></p><h2>Запити на виплату</h2>';
  echo '<table class="widefat striped"><tr><th>Партнер</th><th>PayPal</th><th>Сума</th><th>Статус</th><th>Дата</th><th>Дія</th></tr>';
  foreach($p as $r){$u=get_user_by('id',$r->partner_id);echo '<tr><td>'.esc_html($u?$u->user_email:$r->partner_id).'</td><td>'.esc_html($r->paypal_email).'</td><td>'.esc_html($r->amount.' '.$r->currency).'</td><td>'.esc_html($r->status).'</td><td>'.esc_html($r->created_at).'</td><td>';
   if($r->status==='pending'){foreach(array('paid'=>'Позначити виплаченим','declined'=>'Відхилити') as $status=>$label){echo '<form style="display:inline-block;margin-right:5px" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_partner_payout_decision"><input type="hidden" name="payout_id" value="'.absint($r->id).'"><input type="hidden" name="decision" value="'.esc_attr($status).'">';wp_nonce_field('uart_partner_payout_'.$r->id);echo '<button class="button" type="submit">'.esc_html($label).'</button></form>';}}
   echo '</td></tr>';
  } echo '</table><h2>Останні партнерські операції</h2><table class="widefat striped"><tr><th>Партнер ID</th><th>Запрошений ID</th><th>Замовлення</th><th>Гаманець</th><th>Тип</th><th>Сума</th><th>Статус</th><th>Дата</th></tr>';
  foreach($l as $e)echo '<tr><td>'.absint($e->partner_id).'</td><td>'.absint($e->referred_user_id).'</td><td>'.esc_html($e->order_id).'</td><td>'.esc_html($e->wallet).'</td><td>'.esc_html($e->entry_type).'</td><td>'.esc_html($e->amount.' '.$e->currency).'</td><td>'.esc_html($e->status).'</td><td>'.esc_html($e->created_at).'</td></tr>';
  echo '</table><p>Показано останні 100 записів кожного типу.</p></div>';
 }

 public function payout_decision() {
  if (!current_user_can('manage_options')) wp_die('Forbidden',403);
  $id=absint($_POST['payout_id']??0); check_admin_referer('uart_partner_payout_'.$id);
  $decision=sanitize_key($_POST['decision']??'');
  if (!in_array($decision,array('paid','declined'),true)) wp_die('Invalid decision',400);
  global $wpdb; $pt=$this->payouts_table(); $lt=$this->ledger_table();
  $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM $pt WHERE id=%d",$id));
  if (!$r || $r->status!=='pending') wp_die('Payout request is no longer pending',409);
  $wpdb->update($pt,array('status'=>$decision,'updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$id));
  $wpdb->update($lt,array('status'=>$decision==='paid'?'paid':'cancelled','updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>(int)$r->ledger_entry_id));
  wp_safe_redirect(admin_url('admin.php?page=uart-partners')); exit;
 }


 public function cleanup_reservations() {
  global $wpdb;
  $cutoff=gmdate('Y-m-d H:i:s',time()-7*DAY_IN_SECONDS);
  $wpdb->query($wpdb->prepare("UPDATE ".$this->ledger_table()." SET status='cancelled',updated_at=%s WHERE entry_type='discount_reserve' AND status='reserved' AND created_at<%s",gmdate('Y-m-d H:i:s'),$cutoff));
 }

 public function export_csv() {
  if (!current_user_can('manage_options')) wp_die('Forbidden',403);
  check_admin_referer('uart_partner_export'); global $wpdb;
  $rows=$wpdb->get_results("SELECT * FROM ".$this->ledger_table()." ORDER BY id ASC",ARRAY_A);
  $payouts=$wpdb->get_results("SELECT * FROM ".$this->payouts_table()." ORDER BY id ASC",ARRAY_A);
  nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename=ua-reels-partners-'.gmdate('Y-m-d').'.csv');
  $out=fopen('php://output','w'); fprintf($out,chr(239).chr(187).chr(191));
  fputcsv($out,array('Record Type','ID','Partner ID','Referred User ID','Order ID','Wallet','Type','Amount','Currency','Status','PayPal Email','Entry Key','Description / Admin Note','Created UTC'));
  foreach($rows as $r) fputcsv($out,array('ledger',$r['id'],$r['partner_id'],$r['referred_user_id'],$r['order_id'],$r['wallet'],$r['entry_type'],$r['amount'],$r['currency'],$r['status'],'',$r['entry_key'],$r['description'],$r['created_at']));
  foreach($payouts as $p) fputcsv($out,array('payout',$p['id'],$p['partner_id'],'','','cash','payout',$p['amount'],$p['currency'],$p['status'],$p['paypal_email'],'',$p['admin_note'],$p['created_at']));
  fclose($out); exit;
 }
}
UA_Reels_Trainer_Partners::instance();

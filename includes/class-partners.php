<?php
if (!defined('ABSPATH')) exit;

/**
 * Independent learner referral programme.
 * Commissions are created only from confirmed learner payments.
 */
final class UA_Reels_Trainer_Partners {
 const OPTION = 'uart_partner_settings';
 const DB_VERSION = '1.1.0';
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
   paypal_email varchar(190) NOT NULL DEFAULT '',
   payout_name_enc longtext NULL,
   payout_card_enc longtext NULL,
   payment_method varchar(30) NOT NULL DEFAULT 'bank_card',
   paid_at datetime NULL,
   status varchar(20) NOT NULL DEFAULT 'pending',
   ledger_entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
   admin_note text NULL,
   created_at datetime NOT NULL,
   updated_at datetime NOT NULL,
   PRIMARY KEY  (id),
   KEY partner_id (partner_id),
   KEY status (status)
  ) $c;");
  if (!get_option(self::OPTION)) add_option(self::OPTION, array('attribution_days'=>30,'payout_minimum'=>100,'terms_version'=>'1.0','payout_schedule_note'=>'Виплата після фактичного отримання коштів від Freemius.','payout_earliest_date'=>''), '', 'no');
  else update_option(self::OPTION,wp_parse_args(get_option(self::OPTION,array()),array('attribution_days'=>30,'payout_minimum'=>100,'terms_version'=>'1.0','payout_schedule_note'=>'Виплата після фактичного отримання коштів від Freemius.','payout_earliest_date'=>'')),false);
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
  add_action('admin_post_uart_partner_funds_received',array($this,'funds_received'));
  add_action('admin_post_uart_partner_settings_save',array($this,'save_admin_settings'));
  add_action('wp_ajax_uart_partner_payout_details',array($this,'payout_details'));
  add_action('admin_post_uart_partner_export', array($this, 'export_csv'));
  add_shortcode('uart_partner_dashboard', array($this, 'shortcode'));
  if (!wp_next_scheduled('uart_partner_cleanup_reservations')) wp_schedule_event(time()+HOUR_IN_SECONDS, 'daily', 'uart_partner_cleanup_reservations');
 }

 private function ledger_table() { global $wpdb; return $wpdb->prefix . 'uart_partner_ledger'; }
 private function encrypt_payout_value($value){
  if(!function_exists('openssl_encrypt'))return '';
  $iv=random_bytes(16);$key=hash('sha256',wp_salt('auth'),true);
  $encrypted=openssl_encrypt((string)$value,'AES-256-CBC',$key,OPENSSL_RAW_DATA,$iv);
  return $encrypted===false?'':base64_encode($iv.$encrypted);
 }
 private function decrypt_payout_value($value){
  if(!function_exists('openssl_decrypt'))return '';
  $raw=base64_decode((string)$value,true);if(!$raw||strlen($raw)<17)return '';
  $key=hash('sha256',wp_salt('auth'),true);
  return (string)openssl_decrypt(substr($raw,16),'AES-256-CBC',$key,OPENSSL_RAW_DATA,substr($raw,0,16));
 }
 private function settings(){ $s=wp_parse_args(get_option(self::OPTION,array()),array('attribution_days'=>30,'payout_minimum'=>100,'terms_version'=>'1.0','payout_schedule_note'=>'Виплата після фактичного отримання коштів від Freemius.','payout_earliest_date'=>'')); $s['payout_minimum']=max(100,(float)$s['payout_minimum']); return $s; }
 public function save_admin_settings(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_partner_settings_save');
  $s=$this->settings();$s['payout_minimum']=max(100,min(10000,(float)($_POST['payout_minimum']??100)));
  $s['terms_version']=sanitize_text_field(wp_unslash($_POST['terms_version']??'1.0'));
  $s['payout_schedule_note']=sanitize_text_field(wp_unslash($_POST['payout_schedule_note']??''));
  $s['payout_earliest_date']=sanitize_text_field(wp_unslash($_POST['payout_earliest_date']??''));
  update_option(self::OPTION,$s,false);wp_safe_redirect(admin_url('admin.php?page=uart-partners&saved=1'));exit;
 }
 public function funds_received(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);$order=sanitize_text_field(wp_unslash($_POST['order_id']??''));check_admin_referer('uart_partner_funds_'.$order);
  if(!$order)wp_die('Missing order ID',400);
  global $wpdb;$t=$this->ledger_table();$rows=$wpdb->get_results($wpdb->prepare("SELECT id,description FROM $t WHERE order_id=%s AND entry_type='commission' AND status='pending_funds'",$order));
  foreach((array)$rows as $row)$wpdb->update($t,array('status'=>'available','description'=>substr($row->description.' | Seller funds received: '.sanitize_text_field(wp_unslash($_POST['note']??'')),0,255),'updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$row->id));
  wp_safe_redirect(admin_url('admin.php?page=uart-partners&funds_received=1'));exit;
 }
 public function payout_details(){
  if(!current_user_can('manage_options'))wp_send_json_error(array('message'=>'Forbidden'),403);
  check_ajax_referer('uart_partner_payout_details','nonce');$id=absint($_POST['payout_id']??0);
  global $wpdb;$row=$wpdb->get_row($wpdb->prepare("SELECT * FROM ".$this->payouts_table()." WHERE id=%d",$id));
  if(!$row)wp_send_json_error(array('message'=>'Not found'),404);
  wp_send_json_success(array('name'=>$this->decrypt_payout_value($row->payout_name_enc??''),'card'=>$this->decrypt_payout_value($row->payout_card_enc??'')));
 }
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
  $buyer_id=absint($buyer_id);$amount=(float)$amount;
  $currency=strtoupper(preg_replace('/[^A-Z]/','',(string)$currency));$order_id=sanitize_text_field((string)$order_id);
  if(!$buyer_id||$amount<=0||!$order_id||!$currency)return;
  $direct=absint(get_user_meta($buyer_id,'_uart_referrer_id',true));
  if(!$direct||$direct===$buyer_id)return;
  $this->create_commission($direct,$buyer_id,$order_id,$amount,$currency,$plan_key,$provider,20,1);
  $second=absint(get_user_meta($direct,'_uart_referrer_id',true));
  if($second&&$second!==$buyer_id&&$second!==$direct)$this->create_commission($second,$buyer_id,$order_id,$amount,$currency,$plan_key,$provider,2,2);
 }
 private function create_commission($partner_id,$buyer_id,$order_id,$amount,$currency,$plan_key,$provider,$rate,$level){
  global $wpdb;$t=$this->ledger_table();
  $legacy=$level===1?$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE entry_key=%s",'commission:'.$order_id)):false;
  $key='commission:'.$order_id.':level'.$level;
  if($legacy||$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE entry_key=%s",$key)))return;
  $mode=get_user_meta($partner_id,'_uart_partner_reward_mode',true);if(!in_array($mode,array('cash','discount'),true))$mode='discount';
  $wallet=$mode==='cash'?'cash':'discount';$commission=round($amount*$rate/100,2);if($commission<=0)return;
  $status=$wallet==='cash'?'pending_funds':'available';
  $this->add_entry(array('partner_id'=>$partner_id,'referred_user_id'=>$buyer_id,'order_id'=>$order_id,'wallet'=>$wallet,'entry_type'=>'commission','amount'=>$commission,'currency'=>$currency,'status'=>$status,'entry_key'=>$key,'description'=>$rate.'% level '.$level.' commission: '.$plan_key.' ('.$provider.')'));
 }
 public function payment_refunded($order_id,$buyer_id=0){
  global $wpdb;$order_id=sanitize_text_field((string)$order_id);if(!$order_id)return;
  $t=$this->ledger_table();$entries=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE order_id=%s AND entry_type='commission'",$order_id));
  foreach((array)$entries as $entry){
   $key='reversal:'.$order_id.':'.$entry->partner_id;
   if($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE entry_key=%s",$key)))continue;
   if($entry->entry_key==='commission:'.$order_id&&$wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE entry_key=%s",'reversal:'.$order_id)))continue;
   $this->add_entry(array('partner_id'=>$entry->partner_id,'referred_user_id'=>$entry->referred_user_id,'order_id'=>$order_id,'wallet'=>$entry->wallet,'entry_type'=>'reversal','amount'=>-1*(float)$entry->amount,'currency'=>$entry->currency,'status'=>'available','entry_key'=>$key,'description'=>'Commission reversal after refund or chargeback'));
  }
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
  $en=preg_match('/^en(?:[-,;]|$)/i',sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE']??'')));
  if (!is_user_logged_in()) return '<div class="uart-partner-panel"><p>'.($en?'Log in to use the partner programme.':'Увійдіть, щоб користуватися партнерською програмою.').'</p></div>';
  $uid=get_current_user_id();global $wpdb;
  $tx_table=$wpdb->prefix.'uart_client_transactions';
  $has_purchase=$wpdb->get_var($wpdb->prepare("SELECT id FROM $tx_table WHERE user_id=%d AND status='paid' LIMIT 1",$uid));
  $page_id=absint(get_option('ua_reels_trainer_page_id'));$canonical=esc_url_raw(get_option('uart_canonical_url',''));if(!$canonical)$canonical=$page_id?get_permalink($page_id):home_url('/');
  $code=$has_purchase?$this->referral_code($uid):'';
  $url=$has_purchase?add_query_arg('ref',rawurlencode($code),$canonical):'';
  $mode=get_user_meta($uid,'_uart_partner_reward_mode',true);if(!in_array($mode,array('cash','discount'),true))$mode='discount';
  $cash=$this->balance($uid,'cash','USD');$discount=$this->balance($uid,'discount','USD');
  $settings=$this->settings();$terms_version=(string)$settings['terms_version'];
  $terms_ok=get_user_meta($uid,'_uart_partner_terms_version',true)===$terms_version;
  $minimum=(float)$settings['payout_minimum'];
  $q = new WP_User_Query(array('meta_key'=>'_uart_referrer_id','meta_value'=>$uid,'count_total'=>true,'fields'=>'ID','number'=>1));
  $referrals = (int)$q->get_total();
  $ref_users = get_users(array('meta_key'=>'_uart_referrer_id','meta_value'=>$uid,'number'=>50,'orderby'=>'registered','order'=>'DESC'));
  global $wpdb; $t=$this->ledger_table();
  $entries=$wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE partner_id=%d ORDER BY id DESC LIMIT 8",$uid));
  $payout_history=$wpdb->get_results($wpdb->prepare("SELECT id,amount,currency,status,created_at,paid_at,admin_note FROM ".$this->payouts_table()." WHERE partner_id=%d ORDER BY id DESC LIMIT 20",$uid));
  ob_start(); ?>
  <section class="uart-partner-panel" style="margin:28px 0;padding:20px;border:1px solid #d9e2ec;border-radius:16px;background:#fff;color:#172033">
   <h3 style="margin-top:0"><?php echo $en?'Partner programme':'Партнерська програма'; ?></h3>
   <p><?php echo $en?'Earn 20% from direct referrals and 2% from the next partner level. Rewards are calculated from the amount actually paid after discounts.':'Отримуй 20% за прямі запрошення та 2% за другий рівень. Комісія розраховується від фактично сплаченої суми після знижок.'; ?></p>
   <p><small><?php echo $en?'Cash rewards become payable only after the seller confirms receipt of Freemius funds. Discount credits are recorded separately. Refunds reverse both commission levels.':'Грошові нарахування стають доступними для виплати лише після підтвердження фактичного надходження коштів від Freemius. Бонуси-знижки обліковуються окремо. Повернення скасовує обидва рівні комісії.'; ?></small></p>
   <?php if($has_purchase): ?>
   <label style="display:block;font-weight:600;margin:12px 0 6px"><?php echo $en?'Your personal referral link':'Ваше персональне посилання'; ?></label>
   <div style="display:flex;gap:8px;flex-wrap:wrap"><input id="uart-ref-link" readonly value="<?php echo esc_attr($url); ?>" style="flex:1;min-width:220px;padding:10px;border:1px solid #ccd5df;border-radius:8px"><button type="button" class="uart-button" onclick="var x=document.getElementById('uart-ref-link');x.select();if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(x.value)}else{document.execCommand('copy')}this.textContent='<?php echo $en?'Copied':'Скопійовано'; ?>';"><?php echo $en?'Copy':'Скопіювати'; ?></button></div>
   <?php else: ?><p><strong><?php echo $en?'Buy your first package to unlock your referral link and start earning.':'Придбай перший пакет, щоб отримати посилання, запрошувати учнів і заробляти.'; ?></strong></p><?php endif; ?>
   <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:18px 0;padding:14px;background:#f3f6fa;border-radius:12px"><input type="hidden" name="action" value="uart_partner_preference"><?php wp_nonce_field('uart_partner_preference'); ?><strong><?php echo $en?'Reward preference':'Як отримувати винагороду'; ?></strong><p><label><input type="radio" name="reward_mode" value="discount" <?php checked($mode,'discount'); ?>> <?php echo $en?'Discount credits':'Бонуси на знижку'; ?></label> <label><input type="radio" name="reward_mode" value="cash" <?php checked($mode,'cash'); ?>> <?php echo $en?'Cash payout':'Грошова виплата'; ?></label></p>
   <label><input type="checkbox" name="terms_accept" value="1" <?php checked($terms_ok); ?>> <?php echo $en?'I have read and accept the cash payout terms.':'Я прочитав і погоджуюся з умовами грошових виплат.'; ?></label><p><small><?php echo esc_html($settings['payout_schedule_note']); ?> <?php if(!empty($settings['payout_earliest_date'])): ?> · <?php echo $en?'Earliest indicative date: ':'Орієнтовна найраніша дата: '; echo esc_html($settings['payout_earliest_date']); ?><?php endif; ?> <?php echo $en?'Terms version: ':'Версія умов: '; echo esc_html($terms_version); ?></small></p><button class="uart-button" type="submit"><?php echo $en?'Save preference':'Зберегти вибір'; ?></button></form>
   <?php if($mode==='cash'&&$terms_ok): ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="padding:14px;background:#f8fafc;border:1px solid #dbe4ee;border-radius:12px"><input type="hidden" name="action" value="uart_partner_payout"><?php wp_nonce_field('uart_partner_payout'); ?><strong><?php echo $en?'Request a bank card payout':'Запит на виплату на картку'; ?></strong><p><?php echo $en?'Available: ':'Доступно: '; ?><strong><?php echo esc_html(number_format($cash,2).' USD'); ?></strong> · <?php echo $en?'Minimum: ':'Мінімум: '; echo esc_html(number_format($minimum,2).' USD'); ?></p><p><input required name="payout_name" class="regular-text" placeholder="<?php echo esc_attr($en?'Cardholder full name':'ПІБ власника картки'); ?>"><br><input required name="payout_card" inputmode="numeric" autocomplete="off" pattern="[0-9 ]{12,23}" class="regular-text" placeholder="<?php echo esc_attr($en?'Bank card number':'Номер банківської картки'); ?>"></p><p><input required type="number" name="amount" min="<?php echo esc_attr($minimum); ?>" max="<?php echo esc_attr(max($minimum,$cash)); ?>" step="0.01" placeholder="<?php echo esc_attr($en?'Amount USD':'Сума USD'); ?>"></p><button class="uart-button" type="submit"><?php echo $en?'Submit payout request':'Подати заявку на виплату'; ?></button></form><?php endif; ?>
   <div style="display:flex;gap:12px;flex-wrap:wrap;margin:16px 0">
    <div style="padding:12px 16px;background:#f3f6fa;border-radius:10px"><small><?php echo $en?'Invited':'Запрошено'; ?></small><div style="font-size:22px;font-weight:700"><?php echo esc_html($referrals); ?></div></div>
     
    <div style="padding:12px 16px;background:#f3f6fa;border-radius:10px"><small><?php echo $en?'Discount balance':'Баланс знижок'; ?></small><div style="font-size:22px;font-weight:700"><?php echo esc_html(number_format($discount,2).' USD'); ?></div></div>
    <div style="padding:12px 16px;background:#f3f6fa;border-radius:10px"><small><?php echo $en?'Cash available after seller funds receipt':'Грошовий баланс (після надходження коштів)'; ?></small><div style="font-size:22px;font-weight:700"><?php echo esc_html(number_format($cash,2).' USD'); ?></div></div>
   </div>
   <h4><?php echo $en?'My referrals':'Мої реферали'; ?></h4>
   <?php if ($ref_users) : ?><table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left"><?php echo $en?'User':'Користувач'; ?></th><th style="text-align:left"><?php echo $en?'Registered':'Реєстрація'; ?></th><th style="text-align:left"><?php echo $en?'Status':'Статус'; ?></th></tr></thead><tbody>
   <?php foreach($ref_users as $ru) : $ra=get_user_meta($ru->ID,'_ua_reels_client_access',true);$active=is_array($ra)&&($ra['status']??'')==='active'&&(!empty($ra['lifetime'])||(int)($ra['expires']??0)>time()); ?>
   <tr><td><?php echo esc_html($ru->display_name); ?></td><td><?php echo esc_html(mysql2date('Y-m-d',$ru->user_registered)); ?></td><td><?php echo $active?($en?'Paid':'Оплатив'):($en?'Not paid yet':'Ще не оплатив'); ?></td></tr>
   <?php endforeach; ?></tbody></table><?php else : ?><p><?php echo $en?'No referrals yet.':'Поки що запрошених користувачів немає.'; ?></p><?php endif; ?>
   <h4><?php echo $en?'Payout history':'Історія виплат'; ?></h4>
   <?php if($payout_history): ?><table style="width:100%;border-collapse:collapse"><thead><tr><th><?php echo $en?'Amount':'Сума'; ?></th><th><?php echo $en?'Status':'Статус'; ?></th><th><?php echo $en?'Requested':'Подано'; ?></th><th><?php echo $en?'Paid':'Виплачено'; ?></th></tr></thead><tbody><?php foreach($payout_history as $pr): ?><tr><td><?php echo esc_html(number_format((float)$pr->amount,2).' '.$pr->currency); ?></td><td><?php echo esc_html($pr->status); ?></td><td><?php echo esc_html(mysql2date('Y-m-d',$pr->created_at)); ?></td><td><?php echo $pr->paid_at?esc_html(mysql2date('Y-m-d',$pr->paid_at)):'—'; ?></td></tr><?php endforeach; ?></tbody></table><?php else: ?><p><?php echo $en?'No payout requests yet.':'Заявок на виплату ще немає.'; ?></p><?php endif; ?>
   <h4><?php echo $en?'Recent activity':'Останні операції'; ?></h4>
   <?php if ($entries) : ?><table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left"><?php echo $en?'Activity':'Операція'; ?></th><th style="text-align:right"><?php echo $en?'Amount':'Сума'; ?></th><th style="text-align:left"><?php echo $en?'Status':'Статус'; ?></th><th style="text-align:left"><?php echo $en?'Date':'Дата'; ?></th></tr></thead><tbody>
   <?php foreach($entries as $e) : ?><tr><td><?php echo esc_html($e->description ?: $e->entry_type); ?></td><td style="text-align:right"><?php echo esc_html(number_format((float)$e->amount,2).' '.$e->currency); ?></td><td><?php echo esc_html($e->status); ?></td><td><?php echo esc_html(mysql2date('Y-m-d',$e->created_at)); ?></td></tr><?php endforeach; ?>
   </tbody></table><?php else : ?><p><?php echo $en?'No activity yet.':'Поки що операцій немає.'; ?></p><?php endif; ?>
  </section>
  <?php return ob_get_clean();
 }

 public function shortcode() { return $this->dashboard_html(); }

 public function save_preference() {
  if (!is_user_logged_in()) wp_die('Login required',401);
  check_admin_referer('uart_partner_preference');
  $mode=sanitize_key($_POST['reward_mode']??'discount');if(!in_array($mode,array('cash','discount'),true))$mode='discount';
  $settings=$this->settings();$version=(string)$settings['terms_version'];
  if($mode==='cash'){
   if(empty($_POST['terms_accept']))wp_die('You must accept the cash payout terms.',400);
   update_user_meta(get_current_user_id(),'_uart_partner_terms_version',$version);
   update_user_meta(get_current_user_id(),'_uart_partner_terms_accepted_at',time());
  }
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
  $uid=get_current_user_id();$amount=round((float)($_POST['amount']??0),2);
  $name=sanitize_text_field(wp_unslash($_POST['payout_name']??''));$card=preg_replace('/[^0-9]/','',(string)wp_unslash($_POST['payout_card']??''));
  $settings=$this->settings();$minimum=(float)$settings['payout_minimum'];$terms=(string)$settings['terms_version'];
  if(get_user_meta($uid,'_uart_partner_terms_version',true)!==$terms||!$name||strlen($card)<12||strlen($card)>19||$amount<$minimum||$amount>$this->balance($uid,'cash','USD')+0.0001)wp_die('Payout details, accepted terms, amount or available balance are invalid.',400);
  if(!function_exists('openssl_encrypt'))wp_die('Secure payout storage requires OpenSSL.',500);
  $name_enc=$this->encrypt_payout_value($name);$card_enc=$this->encrypt_payout_value($card);
  if(!$name_enc||!$card_enc)wp_die('Could not securely store payout details.',500);
  global $wpdb;$key='payout-reserve:'.wp_generate_uuid4();
  $entry=$this->add_entry(array('partner_id'=>$uid,'wallet'=>'cash','entry_type'=>'payout_reserve','amount'=>-$amount,'currency'=>'USD','status'=>'reserved','entry_key'=>$key,'description'=>'Reserved for bank card payout'));
  if(!$entry)wp_die('Could not reserve balance',500);
  $saved=$wpdb->insert($this->payouts_table(),array('partner_id'=>$uid,'amount'=>$amount,'currency'=>'USD','paypal_email'=>'','payout_name_enc'=>$name_enc,'payout_card_enc'=>$card_enc,'payment_method'=>'bank_card','status'=>'pending','ledger_entry_id'=>$entry,'admin_note'=>'','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')));
  if(!$saved){$wpdb->update($this->ledger_table(),array('status'=>'cancelled'),array('id'=>$entry));wp_die('Could not save payout request',500);}
  wp_safe_redirect(wp_get_referer() ?: home_url('/'));exit;
 }

 public function admin_menu() {
  add_submenu_page('ua-reels-trainer','Партнерська програма','Партнерська програма','manage_options','uart-partners',array($this,'admin_page'));
 }

 public function admin_page() {
  if (!current_user_can('manage_options')) return;
  global $wpdb;$p=$wpdb->get_results("SELECT * FROM ".$this->payouts_table()." ORDER BY id DESC LIMIT 100");
  $l=$wpdb->get_results("SELECT * FROM ".$this->ledger_table()." ORDER BY id DESC LIMIT 100");
  $pending=$wpdb->get_results("SELECT order_id,MAX(created_at) created_at,SUM(amount) amount,MAX(currency) currency,COUNT(*) commissions FROM ".$this->ledger_table()." WHERE entry_type='commission' AND status='pending_funds' GROUP BY order_id ORDER BY MAX(id) DESC LIMIT 100");
  $settings=$this->settings();
  echo '<div class="wrap"><h1>Партнерська програма</h1><p>Комісія: <strong>20% / 2%</strong>. Грошові нарахування доступні лише після фактичного надходження коштів продавцю.</p>';
  echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" style="background:#fff;border:1px solid #ccd0d4;padding:14px;margin:14px 0"><input type="hidden" name="action" value="uart_partner_settings_save">';wp_nonce_field('uart_partner_settings_save');echo '<h2>Налаштування виплат</h2><p>Мінімальна сума USD <input type="number" min="1" step="1" name="payout_minimum" value="'.esc_attr($settings['payout_minimum']).'"></p><p>Версія умов <input name="terms_version" value="'.esc_attr($settings['terms_version']).'"></p><p>Найраніша дата виплат (орієнтир) <input type="date" name="payout_earliest_date" value="'.esc_attr($settings['payout_earliest_date']).'"></p><p>Пояснення графіка / надходження коштів<br><input class="large-text" name="payout_schedule_note" value="'.esc_attr($settings['payout_schedule_note']).'"></p><button class="button button-primary">Зберегти</button></form>';
  echo '<h2>Комісії, очікують фактичного надходження коштів</h2><p>Підтверджуй замовлення лише після реального надходження коштів від Freemius.</p><table class="widefat striped"><tr><th>Замовлення</th><th>Комісії</th><th>Сума</th><th>Дата</th><th>Підтвердження</th></tr>';
  foreach($pending as $row){echo '<tr><td>'.esc_html($row->order_id).'</td><td>'.absint($row->commissions).'</td><td>'.esc_html($row->amount.' '.$row->currency).'</td><td>'.esc_html($row->created_at).'</td><td><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_partner_funds_received"><input type="hidden" name="order_id" value="'.esc_attr($row->order_id).'">';wp_nonce_field('uart_partner_funds_'.$row->order_id);echo '<input name="note" placeholder="Коментар / дата надходження"><button class="button button-primary">Кошти отримано</button></form></td></tr>';}
  echo '</table>';
  echo '<p><a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uart_partner_export'),'uart_partner_export')).'">Експорт партнерських операцій (CSV)</a></p><h2>Запити на виплату</h2>';
  echo '<table class="widefat striped"><tr><th>Партнер</th><th>Реквізити картки</th><th>Сума</th><th>Статус</th><th>Дата</th><th>Дія</th></tr>';
  foreach($p as $r){$u=get_user_by('id',$r->partner_id);$card=$this->decrypt_payout_value($r->payout_card_enc??'');$masked=$card?'•••• '.substr($card,-4):($r->paypal_email?:'—');echo '<tr><td>'.esc_html($u?$u->user_email:$r->partner_id).'</td><td>'.esc_html($masked).' <button type="button" class="button uart-payout-reveal" data-id="'.absint($r->id).'">Показати</button><span id="uart-payout-details-'.absint($r->id).'"></span></td><td>'.esc_html($r->amount.' '.$r->currency).'</td><td>'.esc_html($r->status).'</td><td>'.esc_html($r->created_at).'</td><td>';
   if($r->status==='pending'){foreach(array('paid'=>'Позначити виплаченим','declined'=>'Відхилити') as $status=>$label){echo '<form style="display:inline-block;margin-right:5px" method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_partner_payout_decision"><input type="hidden" name="payout_id" value="'.absint($r->id).'"><input type="hidden" name="decision" value="'.esc_attr($status).'">';wp_nonce_field('uart_partner_payout_'.$r->id);echo '<input name="admin_note" placeholder="Коментар" style="width:110px"><button class="button" type="submit">'.esc_html($label).'</button></form>';}}
   echo '</td></tr>';
  } echo '</table><script>(function(){document.querySelectorAll(".uart-payout-reveal").forEach(function(b){b.addEventListener("click",function(){var id=b.dataset.id,box=document.getElementById("uart-payout-details-"+id);b.disabled=true;var data=new URLSearchParams({action:"uart_partner_payout_details",payout_id:id,nonce:"'.esc_js(wp_create_nonce('uart_partner_payout_details')).'"});fetch("'.esc_js(admin_url('admin-ajax.php')).'",{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:data.toString()}).then(function(r){return r.json()}).then(function(r){box.textContent=r.success?" · "+r.data.name+" / "+r.data.card:" · Помилка";}).finally(function(){b.disabled=false;});});});})();</script><h2>Останні партнерські операції</h2><table class="widefat striped"><tr><th>Партнер ID</th><th>Запрошений ID</th><th>Замовлення</th><th>Гаманець</th><th>Тип</th><th>Сума</th><th>Статус</th><th>Дата</th></tr>';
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
  $note=sanitize_text_field(wp_unslash($_POST['admin_note']??''));
  $wpdb->update($pt,array('status'=>$decision,'paid_at'=>$decision==='paid'?gmdate('Y-m-d H:i:s'):null,'admin_note'=>$note,'updated_at'=>gmdate('Y-m-d H:i:s')),array('id'=>$id));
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

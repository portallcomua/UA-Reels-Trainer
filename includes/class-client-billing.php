<?php
if (!defined('ABSPATH')) exit;

/** Independent learner payments; no UAPM dependency. */
final class UA_Reels_Trainer_Client_Billing {
 const OPTION='uart_client_billing';
 private static $instance;
 public static function instance(){ if(!self::$instance) self::$instance=new self(); return self::$instance; }
 public static function activate(){
  global $wpdb; require_once ABSPATH.'wp-admin/includes/upgrade.php';
  $t=$wpdb->prefix.'uart_client_transactions'; $c=$wpdb->get_charset_collate();
  dbDelta("CREATE TABLE $t (
   id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
   order_id varchar(100) NOT NULL, user_id bigint(20) unsigned NOT NULL DEFAULT 0,
   email varchar(190) NOT NULL DEFAULT '', plan_key varchar(40) NOT NULL,
   provider varchar(30) NOT NULL, amount decimal(18,4) NOT NULL DEFAULT 0,
   gross_amount decimal(18,4) NOT NULL DEFAULT 0,
   discount_amount decimal(18,4) NOT NULL DEFAULT 0,
   currency varchar(10) NOT NULL DEFAULT 'USD', status varchar(30) NOT NULL DEFAULT 'pending',
   provider_ref varchar(190) NOT NULL DEFAULT '', raw_payload longtext NULL,
   created_at datetime NOT NULL, updated_at datetime NOT NULL,
   PRIMARY KEY  (id), UNIQUE KEY order_id (order_id), KEY user_id (user_id), KEY status (status)
  ) $c;");
  if(!get_option(self::OPTION)) add_option(self::OPTION,self::defaults(),'','no');
 }
 public static function defaults(){ return array(
  'trial_days'=>5,
  'whitelist_emails'=>array(),
  'plans'=>array(
   'month'=>array('enabled'=>1,'name'=>'UA Reels Trainer 1 Month','duration_months'=>1,'amount'=>'3.00','currency'=>'USD','freemius_plan_id'=>'','checkout_url'=>''),
   'six_months'=>array('enabled'=>1,'name'=>'UA Reels Trainer 6 Months','duration_months'=>6,'amount'=>'15.00','currency'=>'USD','freemius_plan_id'=>'','checkout_url'=>''),
   'twelve_months'=>array('enabled'=>1,'name'=>'UA Reels Trainer 12 Months','duration_months'=>12,'amount'=>'28.00','currency'=>'USD','freemius_plan_id'=>'','checkout_url'=>''),
   'lifetime'=>array('enabled'=>1,'name'=>'Lifetime','duration_months'=>0,'amount'=>'43.40','currency'=>'USD','freemius_plan_id'=>'','checkout_url'=>'')
  ),
  'freemius'=>array('enabled'=>0,'product_id'=>'','secret_key'=>'','api_token'=>''),
  'liqpay'=>array('enabled'=>0,'public_key'=>'','private_key'=>'')
 );}
 private function s(){
  $v=get_option(self::OPTION,array());$v=is_array($v)?$v:array();$defaults=self::defaults();
  $out=wp_parse_args($v,$defaults);
  if(empty($v['plans']['month'])){
   $out['plans']=$defaults['plans'];
  }else{
   foreach($defaults['plans'] as $key=>$plan)$out['plans'][$key]=wp_parse_args($v['plans'][$key]??array(),$plan);
  }
  $out['freemius']=wp_parse_args($v['freemius']??array(),$defaults['freemius']);
  return $out;
 }
 private function __construct(){
  add_action('admin_menu',array($this,'menu'),99);
  add_action('admin_post_uart_billing_save',array($this,'save'));
  add_action('admin_post_uart_billing_export',array($this,'export_csv'));
  add_action('admin_post_uart_billing_export_xlsx',array($this,'export_xlsx'));
  add_action('admin_post_uart_billing_checkout',array($this,'checkout'));
  add_action('admin_post_uart_partner_coupon_checkout',array($this,'partner_coupon_checkout'));
  add_action('rest_api_init',array($this,'routes'));
  if(get_option('uart_client_billing_db_version')!== '1.2.0'){ self::activate(); update_option('uart_client_billing_db_version','1.2.0',false); }
 }
 public function menu(){ add_submenu_page('ua-reels-trainer','Оплати учнів','Оплати учнів','manage_options','uart-client-billing',array($this,'page')); }
 public function page(){
  if(!current_user_can('manage_options')) return;
  $s=$this->s(); $tab=sanitize_key($_GET['tab']??'plans');
  echo '<div class="wrap"><h1>Оплати учнів UA Reels Trainer</h1><p>Автономна система. Не використовує UA Project Manager для обліку учнів.</p>';
  foreach(array('plans'=>'Тарифи','providers'=>'Платіжні системи','students'=>'Учні','transactions'=>'Транзакції') as $k=>$v)
   echo '<a class="nav-tab '.($tab===$k?'nav-tab-active':'').'" href="'.esc_url(admin_url('admin.php?page=uart-client-billing&tab='.$k)).'">'.esc_html($v).'</a>';
  if($tab==='providers') $this->providers($s);
  elseif($tab==='students') $this->students();
  elseif($tab==='transactions') $this->transactions();
  else $this->plans($s);
  echo '</div>';
 }
 private function form_start($section){ echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_billing_save"><input type="hidden" name="section" value="'.esc_attr($section).'">'; wp_nonce_field('uart_billing_save'); }
 private function plans($s){
  $this->form_start('plans');
  echo '<h2>Чотири одноразові пакети доступу</h2><p>Тривалість доступу керується плагіном. У Freemius для кожного пакета має бути One-Time Price, без trial і без автоматичного продовження.</p>';
  echo '<table class="widefat striped"><thead><tr><th>Налаштування</th><th>1 місяць</th><th>6 місяців</th><th>12 місяців</th><th>Lifetime</th></tr></thead><tbody>';
  $fields=array('enabled'=>'Активний','name'=>'Назва','amount'=>'Ціна USD','freemius_plan_id'=>'Freemius Plan ID','checkout_url'=>'Checkout URL');
  foreach($fields as $field=>$label){
   echo '<tr><th>'.esc_html($label).'</th>';
   foreach(array('month','six_months','twelve_months','lifetime') as $key){
    $value=$s['plans'][$key][$field]??'';
    echo '<td>';
    if($field==='enabled') echo '<input type="checkbox" name="plans['.$key.'][enabled]" value="1" '.checked($value,1,false).'>';
    else echo '<input class="'.($field==='checkout_url'?'large-text':'regular-text').'" name="plans['.$key.']['.$field.']" value="'.esc_attr($value).'" '.($field==='amount'?'type="number" min="0" step="0.01"':'').'>';
    echo '</td>';
   }
   echo '</tr>';
  }
  echo '</tbody></table><p><label>Тривалість безкоштовного trial (днів)<br><input type="number" min="1" max="30" name="trial_days" value="'.absint($s['trial_days']).'" class="small-text"></label><br><small>Trial починається після підтвердження email і надається один раз на обліковий запис.</small></p>';
  $whitelist=is_array($s['whitelist_emails']??null)?implode("\n",$s['whitelist_emails']):'';
  echo '<p><label><strong>Whitelist email (безстроковий доступ)</strong><br><textarea class="large-text" rows="5" name="whitelist_emails" placeholder="user@example.com">'.esc_textarea($whitelist).'</textarea></label><br><small>Один email на рядок. Порівняння без урахування регістру. Доступ не залежить від trial або покупки; після видалення email із whitelist звичайні правила доступу знову діють. Прогрес і історія не видаляються.</small></p>';
  submit_button('Зберегти тарифи');echo '</form>';
 }
 private function providers($s){
  $furl=rest_url('ua-reels-trainer/v1/webhook/freemius'); $lurl=rest_url('ua-reels-trainer/v1/webhook/liqpay');
  $this->form_start('providers');
  echo '<h2>Freemius</h2><p>Це окремий Freemius-продукт учнівських доступів, не ліцензія плагіна.</p>';
  echo '<p><label><input type="checkbox" name="freemius[enabled]" value="1" '.checked(!empty($s['freemius']['enabled']),true,false).'> Увімкнути Freemius</label></p>';
  echo '<p>Product ID<br><input class="regular-text" name="freemius[product_id]" value="'.esc_attr($s['freemius']['product_id']).'"></p>';
  echo '<p>Product Secret Key<br><input type="password" autocomplete="new-password" class="regular-text" name="freemius[secret_key]" value="'.esc_attr($s['freemius']['secret_key']).'"></p>';
  echo '<p>API Bearer Token (потрібен для персональних купонів бонусного балансу)<br><input type="password" autocomplete="new-password" class="large-text" name="freemius[api_token]" value="'.esc_attr($s['freemius']['api_token']??'').'"></p>';
  echo '<p>Webhook URL: <code>'.esc_html($furl).'</code></p><p>Використовуємо лише Freemius. LiqPay для учнів вимкнено.</p>';
  submit_button('Зберегти платіжні системи'); echo '</form>';
 }
 public function save(){
  if(!current_user_can('manage_options')) wp_die('Forbidden',403); check_admin_referer('uart_billing_save');
  $s=$this->s(); $section=sanitize_key($_POST['section']??'');
  if($section==='plans'){
   $s['trial_days']=min(30,max(1,absint($_POST['trial_days']??5)));
   $raw_whitelist=sanitize_textarea_field(wp_unslash($_POST['whitelist_emails']??''));
   $emails=preg_split('/\\r\\n|\\r|\\n/', $raw_whitelist);
   $s['whitelist_emails']=array_values(array_unique(array_filter(array_map(function($email){$email=strtolower(trim($email));return is_email($email)?$email:'';},$emails))));
   foreach(array('month','six_months','twelve_months','lifetime') as $key){
    $p=wp_unslash($_POST['plans'][$key]??array());
    $s['plans'][$key]['enabled']=empty($p['enabled'])?0:1;
    $s['plans'][$key]['name']=sanitize_text_field($p['name']??$s['plans'][$key]['name']);
    $s['plans'][$key]['amount']=number_format(max(0,(float)($p['amount']??$s['plans'][$key]['amount'])),2,'.','');
    $s['plans'][$key]['currency']='USD';
    $s['plans'][$key]['duration_months']=$key==='month'?1:($key==='six_months'?6:($key==='twelve_months'?12:0));
    $s['plans'][$key]['freemius_plan_id']=sanitize_text_field($p['freemius_plan_id']??'');
    $s['plans'][$key]['checkout_url']=esc_url_raw($p['checkout_url']??'');
   }
  }elseif($section==='providers'){
   $f=wp_unslash($_POST['freemius']??array());
   $s['freemius']['enabled']=empty($f['enabled'])?0:1;
   $s['freemius']['product_id']=sanitize_text_field($f['product_id']??'');
   if(!empty($f['secret_key']))$s['freemius']['secret_key']=sanitize_text_field($f['secret_key']);
   if(!empty($f['api_token']))$s['freemius']['api_token']=sanitize_text_field($f['api_token']);
   $s['liqpay']['enabled']=0;
  }
  update_option(self::OPTION,$s,false); wp_safe_redirect(admin_url('admin.php?page=uart-client-billing&tab='.($section==='providers'?'providers':'plans').'&saved=1')); exit;
 }
 private function frontend_language(){
  $header=sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE']??''));
  return preg_match('/^en(?:[-,;]|$)/i',$header)?'en':'uk';
 }
 private function usd_uah_rate(){
  $rate=(float)get_transient('uart_usd_uah_rate');
  if($rate>0)return $rate;
  $response=wp_remote_get('https://bank.gov.ua/NBUStatService/v1/statdirectory/exchange?valcode=USD&json',array('timeout'=>5,'headers'=>array('Accept'=>'application/json')));
  if(!is_wp_error($response)&&wp_remote_retrieve_response_code($response)===200){
   $data=json_decode(wp_remote_retrieve_body($response),true);
   if(isset($data[0]['rate'])&&(float)$data[0]['rate']>0){$rate=(float)$data[0]['rate'];set_transient('uart_usd_uah_rate',$rate,12*HOUR_IN_SECONDS);}
  }
  return $rate;
 }
 public function render_plans(){
  if(!is_user_logged_in())return '';
  $s=$this->s();$lang=$this->frontend_language();$rate=$this->usd_uah_rate();$html='<div class="uart-plan-list">';
  $names=array(
   'month'=>$lang==='en'?'1 month':'1 місяць',
   'six_months'=>$lang==='en'?'6 months':'6 місяців',
   'twelve_months'=>$lang==='en'?'12 months':'12 місяців',
   'lifetime'=>$lang==='en'?'Lifetime':'Назавжди'
  );
  foreach(array('month','six_months','twelve_months','lifetime') as $key){
   $p=$s['plans'][$key]??array();
   if(empty($p['enabled'])||empty($p['name'])||(float)$p['amount']<=0)continue;
   $usd=(float)$p['amount'];$uah=$rate>0?round($usd*$rate):0;
   $price='<span class="uart-plan-usd">$'.esc_html(number_format($usd,2)).'</span>';
   if($uah>0)$price.='<span class="uart-plan-uah">≈ '.esc_html(number_format_i18n($uah,0)).' ₴</span>';
   $html.='<div class="uart-plan-card" data-plan-key="'.esc_attr($key).'"><strong>'.esc_html($names[$key]??$p['name']).'</strong><span class="uart-plan-price">'.$price.'</span>';
   if(!empty($s['freemius']['enabled'])&&!empty($p['checkout_url'])&&!empty($p['freemius_plan_id'])){
    $url=add_query_arg('email',wp_get_current_user()->user_email,$p['checkout_url']);
    $buy=$lang==='en'?'Buy package':'Придбати пакет';
    $html.='<a class="uart-button" target="_blank" rel="noopener" href="'.esc_url($url).'">'.esc_html($buy).'</a>';
    $partners=class_exists('UA_Reels_Trainer_Partners')?UA_Reels_Trainer_Partners::instance():null;
    if($partners&&$partners->discount_balance(get_current_user_id(),'USD')>=1&&!empty($s['freemius']['api_token'])){
     $bonus=$lang==='en'?'Use bonus balance and buy':'Використати бонуси та придбати';
     $html.='<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_partner_coupon_checkout"><input type="hidden" name="plan" value="'.esc_attr($key).'">'.wp_nonce_field('uart_partner_coupon_'.$key,'_wpnonce',true,false).'<button class="uart-button uart-button-light" type="submit">'.esc_html($bonus).'</button></form>';
    }
   }else{$html.='<small>'.($lang==='en'?'This package is not configured yet.':'Пакет ще не налаштовано адміністратором.').'</small>';}
   $html.='</div>';
  }
  if($rate>0)$html.='<p class="uart-exchange-note">'.($lang==='en'?'UAH equivalent is approximate and uses the latest available NBU rate.':'Сума у гривнях орієнтовна, за останнім доступним курсом НБУ.').'</p>';
  return $html.'</div>';
 }
 private function trainer_url(){
  $custom=esc_url_raw(get_option('uart_canonical_url',''));if($custom)return $custom;
  $id=absint(get_option('ua_reels_trainer_page_id'));$url=$id?get_permalink($id):'';
  return $url?:home_url('/');
 }
 private function table(){global $wpdb;return $wpdb->prefix.'uart_client_transactions';}
 private function tx($data){global $wpdb;$wpdb->insert($this->table(),array(
  'order_id'=>$data['order_id'],'user_id'=>(int)$data['user_id'],'email'=>sanitize_email($data['email']),
  'plan_key'=>$data['plan_key'],'provider'=>$data['provider'],'amount'=>(float)$data['amount'],'gross_amount'=>(float)($data['gross_amount']??$data['amount']),'discount_amount'=>(float)($data['discount_amount']??0),'currency'=>$data['currency'],
  'status'=>$data['status']??'pending','provider_ref'=>$data['provider_ref']??'','raw_payload'=>wp_json_encode($data['payload']??array()),
  'created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')
 ));return $wpdb->insert_id ? (int)$wpdb->insert_id : 0;}
 private function add_calendar_months($timestamp,$months){
  $date=new DateTimeImmutable('@'.(int)$timestamp);$date=$date->setTimezone(new DateTimeZone('UTC'));
  $day=(int)$date->format('j');$target=$date->modify('first day of this month')->modify('+'.max(1,(int)$months).' months');
  $last=(int)$target->format('t');
  return $target->setDate((int)$target->format('Y'),(int)$target->format('n'),min($day,$last))->getTimestamp();
 }
 private function access($uid,$key,$source){
  $s=$this->s();$p=$s['plans'][$key]??null;if(!$uid||!$p)return;
  $old=get_user_meta($uid,'_ua_reels_client_access',true);
  if(is_array($old)&&!empty($old['lifetime'])&&($old['status']??'')==='active'&&$key!=='lifetime')return;
  $lifetime=$key==='lifetime';
  $base=max(time(),is_array($old)?(int)($old['expires']??0):0);
  $months=(int)($p['duration_months']??($key==='month'?1:($key==='six_months'?6:($key==='twelve_months'?12:0))));
  $expires=$lifetime?0:$this->add_calendar_months($base,$months);
  update_user_meta($uid,'_ua_reels_trial_used',1);
  update_user_meta($uid,'_ua_reels_client_access',array('status'=>'active','plan'=>$key,'expires'=>$expires,'lifetime'=>$lifetime,'updated'=>time(),'source'=>$source));
 }
 public function checkout(){
  if(!is_user_logged_in())wp_die('Login required',401);$k=sanitize_key($_POST['plan']??'');check_admin_referer('uart_checkout_'.$k);
  $s=$this->s();$p=$s['plans'][$k]??null;if(!$p||empty($s['liqpay']['enabled']))wp_die('Payment method unavailable',400);
  $u=wp_get_current_user();$oid='uart-'.$u->ID.'-'.wp_generate_password(18,false,false);
  $gross=round((float)$p['amount'],2);$discount=0;$partners=class_exists('UA_Reels_Trainer_Partners')?UA_Reels_Trainer_Partners::instance():null;
  if($partners){$discount=min($gross,$partners->discount_balance($u->ID,$p['currency']));if($discount>0&&!$partners->reserve_discount($u->ID,$discount,$p['currency'],$oid))$discount=0;}
  $charge=round(max(0,$gross-$discount),2);
  $txid=$this->tx(array('order_id'=>$oid,'user_id'=>$u->ID,'email'=>$u->user_email,'plan_key'=>$k,'provider'=>'liqpay','amount'=>$charge,'gross_amount'=>$gross,'discount_amount'=>$discount,'currency'=>$p['currency'],'status'=>$charge<=0?'paid':'pending'));
  if(!$txid){if($discount>0&&$partners)$partners->release_discount($oid);wp_die('Could not create payment order',500);}
  if($charge<=0){$this->access($u->ID,$k,'partner_discount');if($discount>0&&$partners)$partners->settle_discount($oid);wp_safe_redirect(add_query_arg('uart_access','active',home_url('/')));exit;}
  $payload=array('public_key'=>$s['liqpay']['public_key'],'version'=>3,'action'=>'pay','amount'=>$charge,'currency'=>$p['currency'],'description'=>$p['name'],'order_id'=>$oid,'server_url'=>rest_url('ua-reels-trainer/v1/webhook/liqpay'),'result_url'=>home_url('/'));
  $data=base64_encode(wp_json_encode($payload));$sig=base64_encode(hash('sha3-256',$s['liqpay']['private_key'].$data.$s['liqpay']['private_key'],true));
  echo '<form id="pay" method="post" action="https://www.liqpay.ua/api/3/checkout"><input type="hidden" name="data" value="'.esc_attr($data).'"><input type="hidden" name="signature" value="'.esc_attr($sig).'"></form><script>document.getElementById("pay").submit()</script>';exit;
 }
 public function partner_coupon_checkout(){
  if(!is_user_logged_in())wp_die('Login required',401);
  $key=sanitize_key($_POST['plan']??'');check_admin_referer('uart_partner_coupon_'.$key);
  $s=$this->s();$plan=$s['plans'][$key]??null;$f=$s['freemius']??array();
  if(!$plan||empty($plan['enabled'])||empty($plan['freemius_plan_id'])||empty($plan['checkout_url'])||empty($f['enabled'])||empty($f['api_token'])||empty($f['product_id']))wp_die('Freemius plan or API credentials are not configured.',400);
  if(!class_exists('UA_Reels_Trainer_Partners'))wp_die('Partner bonus system unavailable.',500);
  $uid=get_current_user_id();$partners=UA_Reels_Trainer_Partners::instance();$balance=$partners->discount_balance($uid,'USD');
  $discount=min((int)floor($balance+0.00001),(int)floor((float)$plan['amount']+0.00001));
  if($discount<1)wp_die('Your bonus balance is less than $1.',400);
  $order='uartbonus-'.$uid.'-'.wp_generate_password(16,false,false);
  if(!$partners->reserve_discount($uid,$discount,'USD',$order))wp_die('Could not reserve your bonus balance.',409);
  if($discount >= (float)$plan['amount']){
   $txid=$this->tx(array('order_id'=>$order,'user_id'=>$uid,'email'=>wp_get_current_user()->user_email,'plan_key'=>$key,'provider'=>'partner_discount','amount'=>0,'gross_amount'=>$plan['amount'],'discount_amount'=>$plan['amount'],'currency'=>'USD','status'=>'paid'));
   if(!$txid){$partners->release_discount($order);wp_die('Could not record bonus purchase.',500);}
   $this->access($uid,$key,'partner_discount');$partners->settle_discount($order);
   wp_safe_redirect(add_query_arg('uart_access','active',home_url('/')));exit;
  }
  $code='UART'.strtoupper(wp_generate_password(12,false,false));
  $payload=array(
   'plans'=>(string)$plan['freemius_plan_id'],'code'=>$code,'discount'=>$discount,'discount_type'=>'dollar',
   'user_type'=>'all','start_date'=>gmdate('Y-m-d H:i:s'),'end_date'=>gmdate('Y-m-d H:i:s',time()+DAY_IN_SECONDS),
   'redemptions_limit'=>1,'has_renewals_discount'=>false,'has_addons_discount'=>false,'is_one_per_user'=>true,'is_active'=>true
  );
  $response=wp_remote_post('https://api.freemius.com/v1/products/'.rawurlencode($f['product_id']).'/coupons.json',array(
   'timeout'=>20,'headers'=>array('Authorization'=>'Bearer '.$f['api_token'],'Content-Type'=>'application/json','Accept'=>'application/json'),'body'=>wp_json_encode($payload)
  ));
  if(is_wp_error($response)||wp_remote_retrieve_response_code($response)<200||wp_remote_retrieve_response_code($response)>=300){
   $partners->release_discount($order);wp_die('Freemius could not create the personal bonus coupon. Check API Bearer Token and product settings.',502);
  }
  $coupon=json_decode(wp_remote_retrieve_body($response),true);$coupon_id=(string)($coupon['id']??'');
  if(!$coupon_id){$partners->release_discount($order);wp_die('Freemius returned no coupon ID.',502);}
  $map=get_option('uart_freemius_coupon_map',array());if(!is_array($map))$map=array();
  $map[$coupon_id]=array('order_id'=>$order,'user_id'=>$uid,'plan_key'=>$key,'discount'=>(float)$discount,'created'=>time());
  update_option('uart_freemius_coupon_map',$map,false);
  $checkout=add_query_arg(array('email'=>wp_get_current_user()->user_email,'coupon'=>$code,'hide_coupon'=>'true'),$plan['checkout_url']);
  wp_redirect($checkout);exit;
 }
 public function routes(){
  register_rest_route('ua-reels-trainer/v1','/webhook/freemius',array('methods'=>'POST','callback'=>array($this,'freemius'),'permission_callback'=>'__return_true'));
  register_rest_route('ua-reels-trainer/v1','/webhook/liqpay',array('methods'=>'POST','callback'=>array($this,'liqpay'),'permission_callback'=>'__return_true'));
 }
 private function recursive($a,$keys){if(!is_array($a))return '';foreach($keys as $k)if(isset($a[$k])&&!is_array($a[$k]))return $a[$k];foreach($a as $v)if(is_array($v)){ $x=$this->recursive($v,$keys);if($x!=='')return $x;}return '';}
 public function freemius($req){
  $s=$this->s();$raw=$req->get_body();$sig=$req->get_header('x-signature');$secret=$s['freemius']['secret_key']??'';
  if(empty($s['freemius']['enabled'])||!$secret||!$sig||!hash_equals(hash_hmac('sha256',$raw,$secret),trim($sig)))return new WP_Error('bad_signature','Invalid Freemius signature',array('status'=>401));
  $p=json_decode($raw,true);if(!is_array($p))return new WP_Error('bad_payload','Invalid JSON',array('status'=>400));
  $type=strtolower((string)$this->recursive($p,array('type','event')));$pid=(string)$this->recursive($p,array('product_id'));
  if($pid&&$pid!==(string)$s['freemius']['product_id'])return new WP_Error('wrong_product','Wrong product',array('status'=>400));
  if(strpos($type,'refund')!==false||in_array($type,array('payment.dispute.lost','payment.dispute.closed'),true)){
   $refund_ref=(string)($p['objects']['payment']['id']??$this->recursive($p,array('original_payment_id','payment_id','transaction_id')));
   global $wpdb;$refunded=$refund_ref?$wpdb->get_row($wpdb->prepare("SELECT * FROM ".$this->table()." WHERE provider='freemius' AND provider_ref=%s",$refund_ref)):null;
   if($refunded&&$refunded->status==='paid'){
    $wpdb->update($this->table(),array('status'=>'refunded','updated_at'=>gmdate('Y-m-d H:i:s')),array('order_id'=>$refunded->order_id));
    do_action('uart_payment_refunded',$refunded->order_id,$refunded->user_id);
    if((float)($refunded->discount_amount??0)>0&&class_exists('UA_Reels_Trainer_Partners'))UA_Reels_Trainer_Partners::instance()->refund_discount((int)$refunded->user_id,(float)$refunded->discount_amount,$refunded->currency,$refunded->order_id);
    $this->rebuild_access((int)$refunded->user_id);
   }
   return rest_ensure_response(array('ok'=>true,'refunded'=>(bool)$refunded));
  }
  $planid=(string)$this->recursive($p,array('plan_id'));$key='';
  foreach($s['plans'] as $k=>$v)if($planid&&(string)($v['freemius_plan_id']??'')===$planid)$key=$k;
  $email=sanitize_email($this->recursive($p,array('email','user_email')));$u=$email?get_user_by('email',$email):false;
  if(!$u||!$key)return new WP_Error('mapping_missing','User email or plan ID was not matched',array('status'=>422));
  if(strpos($type,'cancel')!==false){$a=get_user_meta($u->ID,'_ua_reels_client_access',true);if(is_array($a)){$a['cancelled']=true;update_user_meta($u->ID,'_ua_reels_client_access',$a);}return rest_ensure_response(array('ok'=>true,'cancelled'=>true));}
  if($type!=='payment.created')return rest_ensure_response(array('ok'=>true,'ignored'=>$type));
  $eid=(string)($p['objects']['payment']['id']??$this->recursive($p,array('payment_id')));$oid='fs-'.($eid?:hash('sha256',$raw));
  global $wpdb;$exists=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.$this->table().' WHERE order_id=%s',$oid));
  if(!$exists){
   $paid_amount=(float)($this->recursive($p,array('amount'))?:$s['plans'][$key]['amount']);$paid_currency=$this->recursive($p,array('currency'))?:'USD';
   $coupon_id=(string)$this->recursive($p,array('coupon_id'));$map=get_option('uart_freemius_coupon_map',array());$coupon_data=$coupon_id&&isset($map[$coupon_id])?$map[$coupon_id]:array();
   $discount=(float)($coupon_data['discount']??0);$tx_order=$coupon_data['order_id']??$oid;
   $txid=$this->tx(array('order_id'=>$oid,'user_id'=>$u->ID,'email'=>$email,'plan_key'=>$key,'provider'=>'freemius','amount'=>$paid_amount,'gross_amount'=>$paid_amount+$discount,'discount_amount'=>$discount,'currency'=>$paid_currency,'status'=>'paid','provider_ref'=>$eid,'payload'=>$p));
   if(!$txid)return new WP_Error('transaction_failed','Could not record verified Freemius payment',array('status'=>500));
   $this->access($u->ID,$key,'freemius');
   if($discount>0&&class_exists('UA_Reels_Trainer_Partners'))UA_Reels_Trainer_Partners::instance()->settle_discount($tx_order);
   if($coupon_id&&isset($map[$coupon_id])){unset($map[$coupon_id]);update_option('uart_freemius_coupon_map',$map,false);}
   do_action('uart_payment_confirmed',$u->ID,$paid_amount,$paid_currency,$oid,$key,'freemius');
  }
  return rest_ensure_response(array('ok'=>true,'duplicate'=>(bool)$exists));
 }
 private function rebuild_access($uid){
  global $wpdb;$rows=$wpdb->get_results($wpdb->prepare("SELECT plan_key,created_at FROM ".$this->table()." WHERE user_id=%d AND status='paid' ORDER BY created_at ASC",$uid));
  $expires=0;$lifetime=false;$last='';
  foreach((array)$rows as $row){$s=$this->s();$p=$s['plans'][$row->plan_key]??null;if(!$p)continue;if($row->plan_key==='lifetime'){$lifetime=true;$last='lifetime';break;}
   $months=(int)($p['duration_months']??1);$purchase_time=strtotime($row->created_at.' UTC');$expires=$this->add_calendar_months(max($purchase_time?:time(),$expires),$months);$last=$row->plan_key;
  }
  if($lifetime||$expires>time())update_user_meta($uid,'_ua_reels_client_access',array('status'=>'active','plan'=>$last,'expires'=>$expires,'lifetime'=>$lifetime,'updated'=>time(),'source'=>'freemius_ledger'));
  else update_user_meta($uid,'_ua_reels_client_access',array('status'=>'expired','expires'=>$expires,'lifetime'=>false,'updated'=>time(),'source'=>'freemius_refund'));
 }
 public function liqpay($req){
  $s=$this->s();$data=(string)$req->get_param('data');$sig=(string)$req->get_param('signature');$key=$s['liqpay']['private_key']??'';
  $expected=base64_encode(hash('sha3-256',$key.$data.$key,true));
  if(empty($s['liqpay']['enabled'])||!$key||!$sig||!hash_equals($expected,$sig))return new WP_Error('bad_signature','Invalid LiqPay signature',array('status'=>401));
  $p=json_decode(base64_decode($data),true);if(!is_array($p)||empty($p['order_id']))return new WP_Error('bad_data','Invalid callback',array('status'=>400));
  global $wpdb;$t=$this->table();$r=$wpdb->get_row($wpdb->prepare("SELECT * FROM $t WHERE order_id=%s",$p['order_id']));
  if(!$r)return new WP_Error('unknown_order','Order not found',array('status'=>404));
  $status=sanitize_key($p['status']??'unknown');
  $provider_ref=sanitize_text_field($p['payment_id']??'');
  if($status==='success'){
   if(abs((float)$r->amount-(float)($p['amount']??0))>=0.001||strtoupper($r->currency)!==strtoupper((string)($p['currency']??'')))return new WP_Error('payment_mismatch','Payment amount or currency does not match the order',array('status'=>400));
   if($r->status==='paid')return rest_ensure_response(array('ok'=>true,'duplicate'=>true));
   $wpdb->update($t,array('status'=>'paid','provider_ref'=>$provider_ref,'raw_payload'=>wp_json_encode($p),'updated_at'=>gmdate('Y-m-d H:i:s')),array('order_id'=>$p['order_id']));
   $this->access((int)$r->user_id,$r->plan_key,'liqpay');
   if((float)($r->discount_amount??0)>0&&class_exists('UA_Reels_Trainer_Partners'))UA_Reels_Trainer_Partners::instance()->settle_discount($r->order_id);
   do_action('uart_payment_confirmed',(int)$r->user_id,(float)$r->amount,$r->currency,$r->order_id,$r->plan_key,'liqpay');
   return rest_ensure_response(array('ok'=>true));
  }
  if($r->status==='paid'&&!in_array($status,array('reversed','refund','refunded'),true))return rest_ensure_response(array('ok'=>true,'ignored'=>true));
  $wpdb->update($t,array('status'=>$status,'provider_ref'=>$provider_ref,'raw_payload'=>wp_json_encode($p),'updated_at'=>gmdate('Y-m-d H:i:s')),array('order_id'=>$p['order_id']));
  if(in_array($status,array('reversed','refund','refunded'),true)&&$r->status==='paid'){
   do_action('uart_payment_refunded',$r->order_id,(int)$r->user_id);
   if((float)($r->discount_amount??0)>0&&class_exists('UA_Reels_Trainer_Partners'))UA_Reels_Trainer_Partners::instance()->refund_discount((int)$r->user_id,(float)$r->discount_amount,$r->currency,$r->order_id);
   update_user_meta((int)$r->user_id,'_ua_reels_client_access',array('status'=>'expired','expires'=>time(),'lifetime'=>false,'updated'=>time(),'source'=>'liqpay_refund'));
  } elseif(in_array($status,array('failure','error','cancelled','expired'),true)&&class_exists('UA_Reels_Trainer_Partners')) {
   UA_Reels_Trainer_Partners::instance()->release_discount($r->order_id);
  }
  return rest_ensure_response(array('ok'=>true));
 }
 private function students(){
  $users=get_users(array('meta_key'=>'_ua_reels_client_access','number'=>200,'orderby'=>'registered','order'=>'DESC'));
  echo '<h2>Учні з доступом</h2><table class="widefat striped"><tr><th>Ім’я</th><th>Email</th><th>План</th><th>Статус</th><th>Доступ до</th><th>Джерело</th></tr>';
  foreach($users as $u){$a=get_user_meta($u->ID,'_ua_reels_client_access',true);if(!is_array($a))continue;
   echo '<tr><td>'.esc_html($u->display_name).'</td><td>'.esc_html($u->user_email).'</td><td>'.esc_html($a['plan']??'').'</td><td>'.esc_html($a['status']??'').'</td><td>'.(!empty($a['lifetime'])?'Безстроково':(!empty($a['expires'])?esc_html(wp_date('Y-m-d',(int)$a['expires'])):'—')).'</td><td>'.esc_html($a['source']??'').'</td></tr>';
  }echo '</table><p>Показано до 200 користувачів.</p>';
 }
 private function transactions(){
  global $wpdb;$rows=$wpdb->get_results('SELECT * FROM '.$this->table().' ORDER BY id DESC LIMIT 200');
  echo '<h2>Останні платежі</h2><p><a class="button button-primary" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=uart_billing_export_xlsx'),'uart_billing_export_xlsx')).'">Експорт усіх платежів в Excel (.xlsx)</a></p><table class="widefat striped"><tr><th>Дата UTC</th><th>Email</th><th>План</th><th>Система</th><th>Сума</th><th>Статус</th></tr>';
  foreach($rows as $r)echo '<tr><td>'.esc_html($r->created_at).'</td><td>'.esc_html($r->email).'</td><td>'.esc_html($r->plan_key).'</td><td>'.esc_html($r->provider).'</td><td>'.esc_html($r->amount.' '.$r->currency).'</td><td>'.esc_html($r->status).'</td></tr>';
  echo '</table><p>Показано останні 200 платежів.</p>';
 }
 public function export_xlsx(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_billing_export_xlsx');
  if(!class_exists('ZipArchive')){$_REQUEST['_wpnonce']=wp_create_nonce('uart_billing_export');$this->export_csv();return;}
  global $wpdb;$rows=$wpdb->get_results('SELECT * FROM '.$this->table().' ORDER BY id ASC',ARRAY_A);
  $headers=array('ID','Order ID','User ID','Email','Plan','Provider','Amount','Gross Amount','Discount Amount','Currency','Status','Provider Ref','Payload','Created UTC','Updated UTC');
  $xmlRows='';$all=array_merge(array($headers),array_map('array_values',$rows));
  foreach($all as $ri=>$row){$xmlRows.='<row r="'.($ri+1).'">';foreach($row as $ci=>$value){
   $col='';$n=$ci+1;while($n){$rem=($n-1)%26;$col=chr(65+$rem).$col;$n=(int)(($n-1)/26);}
   $cell=htmlspecialchars((string)$value,ENT_XML1|ENT_COMPAT,'UTF-8');
   $xmlRows.='<c r="'.$col.($ri+1).'" t="inlineStr"><is><t xml:space="preserve">'.$cell.'</t></is></c>';
  }$xmlRows.='</row>';}
  $sheet='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xmlRows.'</sheetData></worksheet>';
  $tmp=wp_tempnam('uart-export.xlsx');$zip=new ZipArchive();
  if(true!==$zip->open($tmp,ZipArchive::CREATE|ZipArchive::OVERWRITE)){$this->export_csv();return;}
  $zip->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
  $zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
  $zip->addFromString('xl/workbook.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Transactions" sheetId="1" r:id="rId1"/></sheets></workbook>');
  $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
  $zip->addFromString('xl/worksheets/sheet1.xml',$sheet);$zip->close();
  nocache_headers();header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename=ua-reels-transactions-'.gmdate('Y-m-d').'.xlsx');header('Content-Length: '.filesize($tmp));readfile($tmp);@unlink($tmp);exit;
 }
 public function export_csv(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_billing_export');global $wpdb;
  $rows=$wpdb->get_results('SELECT * FROM '.$this->table(),ARRAY_A);nocache_headers();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename=ua-reels-transactions-'.gmdate('Y-m-d').'.csv');
  $o=fopen('php://output','w');fprintf($o,chr(239).chr(187).chr(191));fputcsv($o,array('ID','Order ID','User ID','Email','Plan','Provider','Amount','Gross Amount','Discount Amount','Currency','Status','Provider Ref','Payload','Created UTC','Updated UTC'));
  foreach($rows as $r)fputcsv($o,array_values($r));fclose($o);exit;
 }
}

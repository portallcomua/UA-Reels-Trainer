<?php
if (!defined('ABSPATH')) exit;
final class UA_Reels_Trainer_Reader {
 const OPTION='uart_reading_stories';
 private static $instance;
 public static function instance(){if(!self::$instance)self::$instance=new self();return self::$instance;}
 private function __construct(){
  add_action('init',array($this,'verify_email_link'),1);
  add_action('user_register',array($this,'send_verification_email'),20,1);
  add_action('init',array($this,'schedule_reminders'),5);
  add_action('uart_daily_learner_reminders',array($this,'send_learner_reminders'));
  add_action('init',array($this,'replace_shortcode'),99);
  add_action('admin_menu',array($this,'admin_menu'),30);
  add_action('admin_post_uart_save_stories',array($this,'save_stories'));
 }
 private function trainer_url(){
  $custom=esc_url_raw(get_option('uart_canonical_url',''));
  if($custom)return $custom;
  $id=absint(get_option('ua_reels_trainer_page_id'));$url=$id?get_permalink($id):'';
  return $url?:home_url('/');
 }
 private function frontend_language(){
  $header=sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE']??''));
  return preg_match('/^en(?:[-,;]|$)/i',$header)?'en':'uk';
 }
 private function defaults(){return require UA_REELS_TRAINER_DIR.'includes/default-stories.php';}
 private function stories($direction='uk-en'){
  if($direction==='en-uk')return require UA_REELS_TRAINER_DIR.'includes/default-stories-en-uk.php';
  $s=get_option(self::OPTION,array());
  if(is_array($s)&&$s){$first=reset($s);if(is_array($first)&&!empty($first['text']))return $s;}
  return $this->defaults();
 }
 public function send_verification_email($uid){
  if(!$uid)return;
  $redirect_raw=wp_unslash($_REQUEST['redirect_to']??'');
  $redirect_query=wp_parse_url($redirect_raw,PHP_URL_QUERY);$redirect_args=array();if($redirect_query)parse_str($redirect_query,$redirect_args);
  if(empty($redirect_args['uart_trainer_register']))return;
  update_user_meta($uid,'_uart_email_verified','0');
  $token=wp_generate_password(48,false,false);
  update_user_meta($uid,'_uart_email_verify_hash',wp_hash_password($token));
  $user=get_user_by('id',$uid);if(!$user)return;
  $redirect=isset($_REQUEST['redirect_to'])?wp_validate_redirect(wp_unslash($_REQUEST['redirect_to']),$this->trainer_url()):$this->trainer_url();
  update_user_meta($uid,'_uart_after_verify_redirect',$redirect);
  $url=add_query_arg(array('uart_verify_email'=>$uid,'token'=>$token),$this->trainer_url());
  $subject='Підтвердження email — UA Reels Trainer';
  $message="Вітаємо! Щоб підтвердити email та почати навчання, відкрийте посилання:\n\n".$url."\n\nЯкщо ви не реєструвалися, проігноруйте цей лист.";
  wp_mail($user->user_email,$subject,$message);
 }
 public function verify_email_link(){
  if(empty($_GET['uart_verify_email'])||empty($_GET['token']))return;
  $uid=absint($_GET['uart_verify_email']);$token=sanitize_text_field(wp_unslash($_GET['token']));
  $hash=(string)get_user_meta($uid,'_uart_email_verify_hash',true);
  if($uid&&$hash&&wp_check_password($token,$hash)){
   update_user_meta($uid,'_uart_email_verified','1');delete_user_meta($uid,'_uart_email_verify_hash');
   if(!get_user_meta($uid,'_ua_reels_trial_used',true)&&!get_user_meta($uid,'_ua_reels_trial_started',true)){update_user_meta($uid,'_ua_reels_trial_started',time());update_user_meta($uid,'_ua_reels_trial_used',1);}
   $redirect=get_user_meta($uid,'_uart_after_verify_redirect',true);delete_user_meta($uid,'_uart_after_verify_redirect');
   $redirect=$redirect?wp_validate_redirect($redirect,$this->trainer_url()):$this->trainer_url();$redirect=remove_query_arg('uart_trainer_register',$redirect);
   wp_set_current_user($uid);wp_set_auth_cookie($uid,true);
   wp_safe_redirect(add_query_arg('email_verified','1',$redirect));exit;
  }
  wp_die('Посилання підтвердження недійсне або вже використане.', 'UA Reels Trainer', array('response'=>400));
 }
 public function schedule_reminders(){
  if(!wp_next_scheduled('uart_daily_learner_reminders'))wp_schedule_event(time()+HOUR_IN_SECONDS,'daily','uart_daily_learner_reminders');
 }
 public function send_learner_reminders(){
  $users=get_users(array('number'=>500,'fields'=>array('ID','user_email')));
  foreach($users as $user){
   $uid=(int)$user->ID;$email=$user->user_email;if(!$email||get_user_meta($uid,'_uart_email_verified',true)==='0')continue;
   $paid=get_user_meta($uid,'_ua_reels_client_access',true);
   if(is_array($paid)&&!empty($paid['lifetime']))continue;
   if(is_array($paid)&&!empty($paid['expires'])){
    $expiry=(int)$paid['expires'];$key=(string)$expiry;
    if($expiry>time()&&$expiry-time()<=3*DAY_IN_SECONDS&&get_user_meta($uid,'_uart_paid_reminder_sent',true)!==$key){
     wp_mail($email,'Твій доступ UA Reels Trainer скоро завершиться',"Нагадуємо: доступ завершується ".wp_date('d.m.Y',$expiry).". Обери наступний пакет, щоб продовжити навчання: ". $this->trainer_url());
     update_user_meta($uid,'_uart_paid_reminder_sent',$key);
    }elseif($expiry<=time()&&get_user_meta($uid,'_uart_paid_expired_notice_sent',true)!==$key){
     wp_mail($email,'Термін доступу UA Reels Trainer завершився',"Твій доступ завершився. Акаунт і прогрес збережені. Обери новий пакет, щоб продовжити: ". $this->trainer_url());
     update_user_meta($uid,'_uart_paid_expired_notice_sent',$key);
    }
    continue;
   }
   $start=(int)get_user_meta($uid,'_ua_reels_trial_started',true);if(!$start)continue;
   $billing=get_option('uart_client_billing',array());$trial_days=min(5,max(1,absint($billing['trial_days']??5)));$expiry=$start+$trial_days*DAY_IN_SECONDS;$key=(string)$expiry;
   if($expiry>time()&&$expiry-time()<=3*DAY_IN_SECONDS&&get_user_meta($uid,'_uart_trial_reminder_sent',true)!==$key){
    wp_mail($email,'Твій trial UA Reels Trainer скоро завершиться',"Нагадуємо: ".$trial_days."-денний пробний доступ завершується ".wp_date('d.m.Y',$expiry).". Обери пакет у тренажері, щоб не переривати навчання: ". $this->trainer_url());
    update_user_meta($uid,'_uart_trial_reminder_sent',$key);
   }elseif($expiry<=time()&&get_user_meta($uid,'_uart_trial_expired_notice_sent',true)!==$key){
    wp_mail($email,'Твій trial UA Reels Trainer завершився',"Пробний період завершився. Акаунт і прогрес збережені. Обери пакет, щоб продовжити навчання: ". $this->trainer_url());
    update_user_meta($uid,'_uart_trial_expired_notice_sent',$key);
   }
  }
 }
 public function replace_shortcode(){
  remove_shortcode('ua_reels_trainer');
  add_shortcode('ua_reels_trainer',array($this,'shortcode'));
 }
 private function paid_access($uid){
  $a=get_user_meta($uid,'_ua_reels_client_access',true);
  return is_array($a)&&($a['status']??'')==='active'&&(!empty($a['lifetime'])||(int)($a['expires']??0)>time());
 }
 public function available_story_text($uid,$direction,$scene){
  if(!in_array($direction,array('uk-en','en-uk'),true))return false;
  $stories=$this->stories($direction);
  $user=get_userdata($uid);$billing=get_option('uart_client_billing',array());$white=is_array($billing['whitelist_emails']??null)?array_map('strtolower',$billing['whitelist_emails']):array();
  $whitelisted=$user&&in_array(strtolower($user->user_email),$white,true);
  $paid=$whitelisted||$this->paid_access($uid);
  if(!$paid&&!$this->has_access($uid))return false;
  if(!$paid)$stories=array_slice($stories,0,5,true);
  if(!isset($stories[$scene]['text']))return false;
  return sanitize_textarea_field($stories[$scene]['text']);
 }
 private function has_access($uid){
  $user=get_user_by('id',$uid);
  $billing=get_option('uart_client_billing',array());
  $whitelist=is_array($billing['whitelist_emails']??null)?$billing['whitelist_emails']:array();
  if($user&&in_array(strtolower($user->user_email),array_map('strtolower',$whitelist),true))return true;
  if($this->paid_access($uid))return true;
  $start=(int)get_user_meta($uid,'_ua_reels_trial_started',true);
  if(!$start){if(get_user_meta($uid,'_ua_reels_trial_used',true))return false;$start=time();update_user_meta($uid,'_ua_reels_trial_started',$start);update_user_meta($uid,'_ua_reels_trial_used',1);}
  $settings=get_option('uart_client_billing',array());$days=5;
  return $days>0&&(time()-$start)<$days*DAY_IN_SECONDS;
 }
 public function shortcode(){
  $lang=$this->frontend_language();$en=$lang==='en';
  $direction=sanitize_key(wp_unslash($_GET['uart_direction']??'uk-en'));
  if(!in_array($direction,array('uk-en','en-uk'),true))$direction='uk-en';
  $stories=$this->stories($direction);
  $uid=get_current_user_id();
  if($uid&&get_user_meta($uid,'_uart_email_verified',true)==='0')return '<div class="uart-reader-locked"><h2>'.($en?'Confirm your email':'Підтверди email').'</h2><p>'.($en?'We sent you a confirmation link. Check your inbox and spam folder, then refresh this page.':'Ми надіслали лист із посиланням для підтвердження адреси. Перевір пошту та папку «Спам», а потім онови сторінку.').'</p></div>';
  $billing_access=get_option('uart_client_billing',array());$whitelist=is_array($billing_access['whitelist_emails']??null)?array_map('strtolower',$billing_access['whitelist_emails']):array();$user=$uid?get_userdata($uid):false;$whitelisted=$user&&in_array(strtolower($user->user_email),$whitelist,true);
  $paid=$uid?($this->paid_access($uid)||$whitelisted):false;
  $can_learn=$uid&&($this->has_access($uid));
  $trial_active=$can_learn&&!$paid;
  $is_expired=$uid&&!$can_learn;
  $visible=$trial_active?array_slice($stories,0,5,true):$stories;
  if(!is_user_logged_in()||!$can_learn){
   wp_enqueue_style('uart-reader',UA_REELS_TRAINER_URL.'assets/reader.css',array(),UA_REELS_TRAINER_VERSION);
   wp_enqueue_script('uart-reader',UA_REELS_TRAINER_URL.'assets/reader.js',array(),UA_REELS_TRAINER_VERSION,true);
   $public=array();
   foreach($visible as $key=>$story){
    $text=sanitize_textarea_field($story['text']??'');if($text==='')continue;
    $public[$key]=array('title'=>sanitize_text_field($story['title']??$key),'theme'=>sanitize_key($story['theme']??'city'),'description'=>sanitize_text_field($story['description']??''),'text'=>$text);
   }
   wp_localize_script('uart-reader','UARtReader',array(
    'scenes'=>$public,'direction'=>$direction,'startScene'=>sanitize_key(wp_unslash($_GET['uart_scene']??'')),'guest'=>true,'accessState'=>$is_expired?'expired':'visitor',
    'registerUrl'=>wp_registration_url(),'loginUrl'=>wp_login_url(),
    'assessment'=>array('ajaxUrl'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('uart_assessment'))
   ));
   ob_start(); ?>
   <div class="uart-reader-app uart-guest-app" data-ua-reels-reader data-guest="1" style="--uart-reader-font-size:<?php echo absint(get_option('uart_reader_font_size',30)); ?>px">
    <header class="uart-reader-head"><span class="uart-reader-kicker">UA REELS TRAINER <small class="uart-version">v<?php echo esc_html(UA_REELS_TRAINER_VERSION); ?></small></span><h2><?php echo $en?'Read. Listen. Remember.':'Читай. Слухай. Запам’ятовуй.'; ?></h2><p><?php echo $direction==='uk-en'?($en?'Ukrainian-led mixed stories with English vocabulary.':'Історії з українською основою та English словами.') : ($en?'English-led mixed stories with Ukrainian vocabulary.':'Історії з англійською основою та українськими словами.'); ?></p></header>
   <?php if($trial_active): ?><p class="uart-trial-note uart-trial-top"><?php echo $trial_welcome?($en?'Welcome! Your 5-day free trial is active. You can explore 5 topics and use all learning features.':'Вітаємо! Твій безкоштовний trial діє 5 днів. Доступні 5 тем і всі навчальні функції.') : ($en?'5-day trial · 5 topics · all learning features':'Trial 5 днів · 5 тем · усі навчальні функції'); ?> <?php echo $en?'Plans are below.':'Тарифи — нижче.'; ?></p><?php endif; ?>
    <nav class="uart-direction-nav" aria-label="Learning direction"><a class="<?php echo $direction==='uk-en'?'is-active':''; ?>" href="<?php echo esc_url(add_query_arg('uart_direction','uk-en',remove_query_arg('uart_scene'))); ?>">🇺🇦 → 🇬🇧</a><a class="<?php echo $direction==='en-uk'?'is-active':''; ?>" href="<?php echo esc_url(add_query_arg('uart_direction','en-uk',remove_query_arg('uart_scene'))); ?>">🇬🇧 → 🇺🇦</a></nav>
    <div class="uart-story-list">
    <?php foreach($public as $key=>$story): ?><button type="button" class="uart-story-card uart-theme-<?php echo esc_attr($story['theme']); ?>" data-scene="<?php echo esc_attr($key); ?>"><span class="uart-card-shade"></span><span class="uart-card-copy"><strong><?php echo esc_html($story['title']); ?></strong><small><?php echo esc_html($story['description']); ?></small><span class="uart-card-open"><?php echo $en?'Open story':'Відкрити історію'; ?> ↗</span></span></button><?php endforeach; ?>
    </div>
    <section class="uart-reader" hidden>
     <div class="uart-reader-toolbar"><button type="button" class="uart-reader-back"><?php echo $en?'← All stories':'← Усі історії'; ?></button><span class="uart-reader-kicker">MIXED LANGUAGE STORY</span></div>
     <article class="uart-scene"><div class="uart-scene-overlay"></div><div class="uart-scene-content"><h3 class="uart-reader-title"></h3><p class="uart-scene-description"></p><div class="uart-mixed-text" aria-live="polite"></div></div><div class="uart-reader-actions"><button type="button" class="uart-listen"><?php echo $en?'▶ Listen':'▶ Прослухати'; ?></button><button type="button" class="uart-stop" hidden><?php echo $en?'■ Stop':'■ Зупинити'; ?></button><button type="button" class="uart-assessment-gate" hidden><?php echo $en?'Check understanding':'Перевірити знання'; ?></button></div></article>
    </section>
    <p class="uart-reader-footnote"><?php echo $en?'Tap an underlined word to hear it separately.':'Натисни на підкреслене слово, щоб прослухати його окремо.'; ?></p>
    <div class="uart-auth-gate" hidden role="dialog" aria-modal="true" aria-labelledby="uart-auth-title"><div class="uart-auth-gate-card"><button type="button" class="uart-auth-close" aria-label="Close">×</button><h3 id="uart-auth-title"><?php echo $is_expired?($en?'Your free trial has ended':'Твій пробний період завершився'):($en?'Create your free account':'Зареєструйся, щоб почати навчання'); ?></h3><p><?php echo $is_expired?($en?'Reading remains free. Choose a package to unlock listening, word audio, AI assessment and saved learning progress.':'Читання залишається безкоштовним. Обери пакет, щоб відкрити прослуховування, озвучення слів, AI-перевірку та збереження навчального прогресу.'):($en?'Create a free account to unlock a 5-day trial with 5 topics and all learning features.':'Створи безкоштовний акаунт, щоб отримати 5 днів trial із 5 темами та всіма навчальними функціями.'); ?></p><a class="uart-button uart-auth-register" href="<?php echo esc_url(wp_registration_url()); ?>" <?php echo $is_expired?'hidden':''; ?>><?php echo $en?'Create account':'Зареєструватися'; ?></a><a class="uart-button uart-button-light uart-auth-login" href="<?php echo esc_url(wp_login_url()); ?>" <?php echo $is_expired?'hidden':''; ?>><?php echo $en?'Log in':'Увійти'; ?></a><a class="uart-button uart-expired-plans" href="#uart-access-plans" hidden><?php echo $en?'View access plans':'Переглянути тарифи'; ?></a></div></div>
   </div>
   <?php if($uid&&class_exists('UA_Reels_Trainer_Client_Billing')): ?><details id="uart-access-plans" class="uart-account-accordion uart-plan-offer"><summary><?php echo $en?'Access plans':'Тарифи та можливості'; ?></summary><div class="uart-accordion-content"><p><?php echo $en?'Reading is always free. A package unlocks all learning features and all topics.':'Читання завжди безкоштовне. Пакет відкриває всі навчальні функції та всі теми.'; ?></p><?php echo UA_Reels_Trainer_Client_Billing::instance()->render_plans(); ?></div></details><?php endif; ?>
  <?php if($uid&&class_exists('UA_Reels_Trainer_Partners')): ?><details class="uart-account-accordion uart-partner-accordion"><summary><?php echo $en?'Partner programme':'Партнерська програма'; ?></summary><div class="uart-accordion-content"><?php echo UA_Reels_Trainer_Partners::instance()->dashboard_html(); ?></div></details><?php endif; ?>
   <?php return ob_get_clean();
  }
  $has_access=true;
  $trial_start=(int)get_user_meta(get_current_user_id(),'_ua_reels_trial_started',true);
  $billing=get_option('uart_client_billing',array());$trial_days=5;
  $trial_expiry=$trial_start?($trial_start+$trial_days*DAY_IN_SECONDS):0;
  $trial_welcome=$trial_active&&!empty($_GET['email_verified'])&&!get_user_meta($uid,'_uart_trial_welcome_shown',true);
  if($trial_welcome)update_user_meta($uid,'_uart_trial_welcome_shown',1);
  wp_enqueue_style('uart-reader',UA_REELS_TRAINER_URL.'assets/reader.css',array(),UA_REELS_TRAINER_VERSION);
  wp_enqueue_script('uart-reader',UA_REELS_TRAINER_URL.'assets/reader.js',array(),UA_REELS_TRAINER_VERSION,true);
  $public=array();
  foreach($visible as $key=>$s){
   $text=sanitize_textarea_field($s['text']??'');if($text==='')continue;
   $public[$key]=array('title'=>sanitize_text_field($s['title']??$key),'theme'=>sanitize_key($s['theme']??'city'),'description'=>sanitize_text_field($s['description']??''),'text'=>$text);
  }
  wp_localize_script('uart-reader','UARtReader',array('scenes'=>$public,'direction'=>$direction,'startScene'=>sanitize_key(wp_unslash($_GET['uart_scene']??'')),'assessment'=>UA_Reels_Trainer_Assessment::instance()->frontend_data($uid,$direction),'labels'=>array('play'=>'Прослухати','pause'=>'Пауза','stop'=>'Зупинити')));
  ob_start(); ?>
  <?php if(!$has_access): ?>
  <div class="uart-reader-locked">
   <h2><?php echo $en?'Your learning access has ended':'Доступ до навчання завершився'; ?></h2>
   <p><?php echo $en?'Choose an access package to continue. Your account and learning progress are kept.':'Щоб продовжити навчання, обери пакет доступу. Акаунт і твій навчальний прогрес зберігаються.'; ?></p>
   <details class="uart-account-accordion uart-plan-offer"><summary><?php echo $en?'Access plans':'Пакети доступу'; ?></summary><div class="uart-accordion-content"><?php echo class_exists('UA_Reels_Trainer_Client_Billing')?UA_Reels_Trainer_Client_Billing::instance()->render_plans():''; ?></div></details>
  </div>
  <?php else: ?>
  <div class="uart-reader-app" data-ua-reels-reader style="--uart-reader-font-size:<?php echo absint(get_option('uart_reader_font_size',30)); ?>px">
   <header class="uart-reader-head"><span class="uart-reader-kicker">UA REELS TRAINER <small class="uart-version">v<?php echo esc_html(UA_REELS_TRAINER_VERSION); ?></small></span><h2><?php echo $en?'Read. Listen. Remember.':'Читай. Слухай. Запам’ятовуй.'; ?></h2><p><?php echo $direction==='uk-en'?($en?'Ukrainian-led mixed stories with English vocabulary.':'Історії з українською основою та English словами.') : ($en?'English-led mixed stories with Ukrainian vocabulary.':'Історії з англійською основою та українськими словами.'); ?></p></header>
   <?php if($trial_active): ?><p class="uart-trial-note uart-trial-top"><?php echo $trial_welcome?($en?'Welcome! Your 5-day free trial is active. You can explore 5 topics and use all learning features.':'Вітаємо! Твій безкоштовний trial діє 5 днів. Доступні 5 тем і всі навчальні функції.') : ($en?'5-day trial · 5 topics · all learning features':'Trial 5 днів · 5 тем · усі навчальні функції'); ?> <?php echo $en?'Plans are below.':'Тарифи — нижче.'; ?></p><?php endif; ?>
   <nav class="uart-direction-nav" aria-label="Learning direction"><a class="<?php echo $direction==='uk-en'?'is-active':''; ?>" href="<?php echo esc_url(add_query_arg('uart_direction','uk-en',remove_query_arg('uart_scene'))); ?>">🇺🇦 → 🇬🇧</a><a class="<?php echo $direction==='en-uk'?'is-active':''; ?>" href="<?php echo esc_url(add_query_arg('uart_direction','en-uk',remove_query_arg('uart_scene'))); ?>">🇬🇧 → 🇺🇦</a></nav>
   <p class="uart-progress" data-completed="<?php echo absint(UA_Reels_Trainer_Assessment::instance()->frontend_data($uid,$direction)['completed']); ?>" data-total="<?php echo count($public); ?>"><?php echo $en?'Completed stories: ':'Пройдено історій: '; ?><strong><?php echo absint(UA_Reels_Trainer_Assessment::instance()->frontend_data($uid,$direction)['completed']); ?>/<?php echo count($public); ?></strong></p>
   <div class="uart-story-list">
   <?php foreach($public as $key=>$s): ?><button type="button" class="uart-story-card uart-theme-<?php echo esc_attr($s['theme']); ?>" data-scene="<?php echo esc_attr($key); ?>"><span class="uart-card-shade"></span><span class="uart-card-copy"><strong><?php echo esc_html($s['title']); ?></strong><small><?php echo esc_html($s['description']); ?></small><span class="uart-card-open"><?php echo $en?'Read story ↗':'Читати історію ↗'; ?></span></span></button><?php endforeach; ?>
   
   </div>
   <section class="uart-reader" hidden>
    <div class="uart-reader-toolbar"><button type="button" class="uart-reader-back"><?php echo $en?'← All stories':'← Усі історії'; ?></button><span class="uart-reader-kicker">MIXED LANGUAGE STORY</span></div>
    <article class="uart-scene"><div class="uart-scene-overlay"></div><div class="uart-scene-content"><h3 class="uart-reader-title"></h3><p class="uart-scene-description"></p><div class="uart-mixed-text" aria-live="polite"></div></div><div class="uart-reader-actions"><button type="button" class="uart-listen"><?php echo $en?'▶ Listen':'▶ Прослухати'; ?></button><button type="button" class="uart-stop"><?php echo $en?'■ Stop':'■ Зупинити'; ?></button></div>
    <section class="uart-assessment" aria-label="Перевірка знань">
     <h3><?php echo $en?'Check your understanding':'Перевір себе'; ?></h3>
     <p><?php echo $direction==='uk-en'?($en?'Retell the story in Ukrainian.':'Переказуй історію українською.') : ($en?'Retell the story in English.':'Переказуй історію англійською.'); ?></p>
     <textarea class="uart-assessment-answer" rows="5" placeholder="<?php echo esc_attr($en?'Write or dictate your retelling…':'Напиши або надиктуй свій переказ…'); ?>"></textarea>
     <div class="uart-assessment-controls"><button type="button" class="uart-assessment-mic"><?php echo $en?'🎙 Dictate':'🎙 Надиктувати'; ?></button><button type="button" class="uart-assessment-submit"><?php echo $en?'Check my answer':'Перевірити відповідь'; ?></button><button type="button" class="uart-mark-complete"><?php echo $en?'Mark lesson complete':'Позначити урок пройденим'; ?></button></div>
     <p class="uart-assessment-status" aria-live="polite"></p><div class="uart-assessment-result" hidden></div>
    </section></article>
   </section>
   <p class="uart-reader-footnote"><?php echo $en?'Tap an underlined English word to hear it separately. Voice quality depends on voices available on your device.':'Натисни на підкреслене англійське слово, щоб прослухати його окремо. Якість голосу залежить від голосів, доступних на пристрої.'; ?></p>
   <?php if($trial_expiry && !$paid): ?><p class="uart-trial-note"><?php echo $en?'Trial access active until ':'Пробний доступ активний до '; ?><?php echo esc_html(wp_date('d.m.Y',$trial_expiry)); ?>.</p><?php endif; ?>
  </div>
  <details class="uart-account-accordion uart-plan-offer"><summary><?php echo $en?'Access plans':'Пакети доступу'; ?></summary><div class="uart-accordion-content"><p><?php echo $en?'Choose a one-time access package. Your current progress will be kept.':'Обери одноразовий пакет доступу. Твій прогрес збережеться.'; ?></p><?php echo class_exists('UA_Reels_Trainer_Client_Billing')?UA_Reels_Trainer_Client_Billing::instance()->render_plans():''; ?></div></details>
  <?php endif; ?>
  <?php if(class_exists('UA_Reels_Trainer_Partners')): ?><details class="uart-account-accordion uart-partner-accordion"><summary><?php echo $en?'Partner programme':'Партнерська програма'; ?></summary><div class="uart-accordion-content"><?php echo UA_Reels_Trainer_Partners::instance()->dashboard_html(); ?></div></details><?php endif; ?>
  <?php return ob_get_clean();
 }
 public function admin_menu(){add_submenu_page('ua-reels-trainer','Змішані історії','Історії (10 сцен)','manage_options','uart-reading-library',array($this,'admin_page'));}
 public function admin_page(){
  if(!current_user_can('manage_options'))return;$stories=$this->stories(); ?>
  <div class="wrap"><h1>10 змішаних історій</h1><p>Текст має бути природним міксом українських та English слів в одному реченні. Наприклад: «в данну minute твій brain запам’ятав already 5 new слів». Озвучення читає кожен фрагмент голосом відповідної мови.</p>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="uart_save_stories"><?php wp_nonce_field('uart_save_stories'); ?>
  <?php foreach($stories as $key=>$s): ?><details open style="background:#fff;border:1px solid #ccd0d4;padding:14px;margin:12px 0"><summary><strong><?php echo esc_html($s['title']??$key); ?></strong></summary>
   <p><label>Назва<br><input class="regular-text" name="stories[<?php echo esc_attr($key); ?>][title]" value="<?php echo esc_attr($s['title']??''); ?>"></label>
   <label>Тема фону<br><select name="stories[<?php echo esc_attr($key); ?>][theme]"><?php foreach(array('city','travel','cafe','work','shopping','tech','nature','friends','kitchen','weekend') as $theme): ?><option value="<?php echo esc_attr($theme); ?>" <?php selected($s['theme']??'city',$theme); ?>><?php echo esc_html($theme); ?></option><?php endforeach; ?></select></label></p>
   <p><label>Короткий опис<br><input class="large-text" name="stories[<?php echo esc_attr($key); ?>][description]" value="<?php echo esc_attr($s['description']??''); ?>"></label></p>
   <p><label>Змішаний текст (саме так він відображатиметься й озвучуватиметься)<br><textarea class="large-text" rows="6" name="stories[<?php echo esc_attr($key); ?>][text]"><?php echo esc_textarea($s['text']??''); ?></textarea></label></p>
  </details><?php endforeach; ?>
  <?php submit_button('Зберегти історії та налаштування'); ?></form><p>Shortcode: <code>[ua_reels_trainer]</code></p></div>
 <?php }
 public function save_stories(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_save_stories');
  $input=wp_unslash($_POST['stories']??array());$clean=array();
  foreach((array)$input as $key=>$s){$key=sanitize_key($key);$text=sanitize_textarea_field($s['text']??'');if(!$key||$text==='')continue;
   $clean[$key]=array('title'=>sanitize_text_field($s['title']??$key),'theme'=>sanitize_key($s['theme']??'city'),'description'=>sanitize_text_field($s['description']??''),'text'=>$text);
  }
  if($clean)update_option(self::OPTION,$clean,false);
  wp_safe_redirect(admin_url('admin.php?page=uart-reading-library&saved=1'));exit;
 }
}

<?php
if (!defined('ABSPATH')) exit;

/**
 * Learner progress and semantic assessment.
 * API credentials are stored only in WordPress options and never exposed to JS.
 */
final class UA_Reels_Trainer_Assessment {
 const OPTION='uart_ai_assessment';
 private static $instance;
 public static function instance(){if(!self::$instance)self::$instance=new self();return self::$instance;}
 private function __construct(){
  add_action('admin_menu',array($this,'menu'),110);
  add_action('init',array($this,'serve_pwa_resources'),0);
  add_action('send_headers',array($this,'public_reader_cache_header'),20);
  add_action('wp_head',array($this,'pwa_manifest_link'),2);
  add_action('wp_footer',array($this,'pwa_install_ui'),100);
  add_action('admin_post_uart_ai_settings',array($this,'save_settings'));
  add_action('wp_ajax_uart_save_progress',array($this,'save_progress'));
  add_action('wp_ajax_uart_assess_answer',array($this,'assess_answer'));
 }
 public static function defaults(){return array('enabled'=>0,'provider'=>'openai','endpoint'=>'https://api.openai.com/v1/chat/completions','model'=>'gpt-4.1-mini','api_key'=>'');}
 public function menu(){add_submenu_page('ua-reels-trainer','Налаштування тренажера','Налаштування','manage_options','uart-ai-assessment',array($this,'settings_page'));}
 public function settings_page(){
  if(!current_user_can('manage_options'))return;
  $s=wp_parse_args(get_option(self::OPTION,array()),self::defaults());
  echo '<div class="wrap"><h1>Налаштування — AI-перевірка знань та прогрес <small>v'.esc_html(UA_REELS_TRAINER_VERSION).'</small></h1><p>Цей модуль аналізує переказ історії, виставляє оцінку зі 100 балів, показує сильні сторони, пропущені деталі та рекомендації. Прогрес і результати зберігаються окремо для кожного користувача та мовного напряму. API-ключ зберігається тільки у WordPress і ніколи не передається в браузер або ZIP.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_ai_settings">';
  wp_nonce_field('uart_ai_settings');
  echo '<p><label><input type="checkbox" name="enabled" value="1" '.checked(!empty($s['enabled']),true,false).'> Увімкнути AI-перевірку</label></p>';
  echo '<p>Провайдер<br><select name="provider"><option value="openai" '.selected($s['provider'],'openai',false).'>OpenAI</option><option value="openrouter" '.selected($s['provider'],'openrouter',false).'>OpenRouter</option><option value="custom" '.selected($s['provider'],'custom',false).'>Custom OpenAI-compatible</option></select></p>';
  echo '<p>API endpoint<br><input class="large-text" name="endpoint" value="'.esc_attr($s['endpoint']).'"></p><p>Model<br><input class="regular-text" name="model" value="'.esc_attr($s['model']).'"></p>';
  echo '<p>API key<br><input type="password" autocomplete="new-password" class="large-text" name="api_key" value="" placeholder="API key збережено — залиш порожнім, щоб не змінювати"></p>';
  echo '<div class="notice notice-info inline"><p><strong>Де отримати API-ключ:</strong><br>OpenAI: <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">створити API key</a> у своєму акаунті OpenAI.<br>OpenRouter: <a href="https://openrouter.ai/keys" target="_blank" rel="noopener noreferrer">створити ключ OpenRouter</a>. Після створення скопіюй ключ і встав у поле API key вище.<br><br><strong>Рекомендовані налаштування:</strong> OpenAI → endpoint <code>https://api.openai.com/v1/chat/completions</code> → модель <code>gpt-4.1-mini</code>; або OpenRouter → endpoint <code>https://openrouter.ai/api/v1/chat/completions</code> → обрана сумісна модель. Використання API може бути платним і тарифікується провайдером окремо.</p></div><p><small>API key не додається до GitHub або ZIP. Якщо ключ уже збережений, залиш поле порожнім, щоб не змінювати його.</small></p>';
  echo '<hr><h2>Інтерфейс і PWA</h2><p><label><strong>Розмір основного тексту історії (px)</strong><br><input type="number" name="reader_font_size" min="18" max="40" value="'.absint(get_option('uart_reader_font_size',30)).'"> <small>18–40 px, стандартно 30 px. Застосовується на смартфонах і комп’ютерах.</small></label></p>';
  echo '<p><label><strong>Канонічна адреса тренажера</strong><br><input type="url" class="large-text" name="canonical_url" value="'.esc_attr(get_option('uart_canonical_url','')).'" placeholder="'.esc_attr(home_url('/')).'"></label><br><small>Вкажи адресу сторінки з shortcode, наприклад https://example.com/ert/. Має бути той самий домен, що й WordPress. Порожнє поле використовує основну сторінку плагіна; ця адреса використовується для PWA, партнерських посилань і листів.</small></p>';
  submit_button('Зберегти налаштування');echo '</form><h2>Як це працює</h2><ol><li>Учень відкриває історію та читає або слухає її.</li><li>Переказує зміст текстом або диктує відповідь.</li><li>AI оцінює розуміння за шкалою 0–100 і пояснює, що вдалося, що пропущено та що варто повторити.</li><li>Результат додається до особистої історії прогресу окремо для кожного напряму.</li></ol><p>Для диктування браузер використовує Web Speech API, якщо пристрій його підтримує. Аудіозапис не надсилається й не зберігається.</p></div>';
 }
 public function save_settings(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_ai_settings');
  $old=wp_parse_args(get_option(self::OPTION,array()),self::defaults());
  $provider=sanitize_key($_POST['provider']??'openai');if(!in_array($provider,array('openai','openrouter','custom'),true))$provider='openai';
  $endpoint=esc_url_raw(wp_unslash($_POST['endpoint']??''));$model=sanitize_text_field(wp_unslash($_POST['model']??''));
  $key=sanitize_text_field(wp_unslash($_POST['api_key']??''));
  update_option(self::OPTION,array('enabled'=>empty($_POST['enabled'])?0:1,'provider'=>$provider,'endpoint'=>$endpoint?:self::defaults()['endpoint'],'model'=>$model?:'gpt-4.1-mini','api_key'=>$key!==''?$key:$old['api_key']),false);
  $font=max(18,min(40,absint($_POST['reader_font_size']??30)));update_option('uart_reader_font_size',$font,false);
  $canonical=esc_url_raw(wp_unslash($_POST['canonical_url']??''));
  if($canonical&&wp_parse_url($canonical,PHP_URL_HOST)===wp_parse_url(home_url('/'),PHP_URL_HOST))update_option('uart_canonical_url',$canonical,false);
  elseif($canonical==='')delete_option('uart_canonical_url');
  wp_safe_redirect(admin_url('admin.php?page=uart-ai-assessment&saved=1'));exit;
 }
 private function valid_request(){
  if(!is_user_logged_in())wp_send_json_error(array('message'=>'Увійдіть у свій акаунт.'),401);
  check_ajax_referer('uart_assessment','nonce');
  $billing=get_option('uart_client_billing',array());$user=get_userdata(get_current_user_id());
  if(get_user_meta(get_current_user_id(),'_uart_email_verified',true)==='0')wp_send_json_error(array('message'=>'Спочатку підтверди email.'),403);
  $white=is_array($billing['whitelist_emails']??null)?array_map('strtolower',$billing['whitelist_emails']):array();
  $access=get_user_meta(get_current_user_id(),'_ua_reels_client_access',true);
  $paid=is_array($access)&&($access['status']??'')==='active'&&(!empty($access['lifetime'])||(int)($access['expires']??0)>time());
  $trial=(int)get_user_meta(get_current_user_id(),'_ua_reels_trial_started',true);
  $days=5;
  if(!$user||(!in_array(strtolower($user->user_email),$white,true)&&!$paid&&(!$trial||time()-$trial>=$days*DAY_IN_SECONDS)))wp_send_json_error(array('message'=>'Потрібен активний доступ до навчання.'),403);
  return get_current_user_id();
 }
 public function save_progress(){
  $uid=$this->valid_request();
  $direction=sanitize_key($_POST['direction']??'uk-en');$scene=sanitize_key($_POST['scene']??'');
  $event=sanitize_key($_POST['event']??'opened');
  if(!in_array($direction,array('uk-en','en-uk'),true)||!$scene||!in_array($event,array('opened','completed'),true))wp_send_json_error(array('message'=>'Некоректні дані.'),400);
  $all=get_user_meta($uid,'_uart_learning_progress',true);if(!is_array($all))$all=array();
  if(empty($all[$direction])||!is_array($all[$direction]))$all[$direction]=array();
  if(empty($all[$direction][$scene])||!is_array($all[$direction][$scene]))$all[$direction][$scene]=array('opened_at'=>time(),'completed_at'=>0,'opens'=>0);
  $all[$direction][$scene]['opens']=(int)$all[$direction][$scene]['opens']+($event==='opened'?1:0);
  if($event==='completed')$all[$direction][$scene]['completed_at']=time();
  $all[$direction][$scene]['updated_at']=time();
  update_user_meta($uid,'_uart_learning_progress',$all);
  wp_send_json_success(array('progress'=>$all[$direction]));
 }
 public function assess_answer(){
  $uid=$this->valid_request();
  $direction=sanitize_key($_POST['direction']??'uk-en');$scene=sanitize_key($_POST['scene']??'');
  $story=sanitize_textarea_field(wp_unslash($_POST['story']??''));$answer=sanitize_textarea_field(wp_unslash($_POST['answer']??''));
  if(!in_array($direction,array('uk-en','en-uk'),true)||!$scene||strlen($story)<30||strlen($answer)<20||strlen($answer)>24000)wp_send_json_error(array('message'=>'Додай змістовний переказ уроку текстом або через диктування.'),400);
  $s=wp_parse_args(get_option(self::OPTION,array()),self::defaults());
  if(empty($s['enabled'])||empty($s['api_key'])||empty($s['endpoint'])||empty($s['model']))wp_send_json_error(array('message'=>'AI-перевірка ще не налаштована адміністратором. Текст відповіді не оцінювався.'),503);
  $answer_language=$direction==='uk-en'?'Ukrainian':'English';
  $prompt='You are a careful language-learning assessor. The learner retells the complete mixed-language story in '.$answer_language.'. Do not require literal translation. Accept natural paraphrase if meaning is preserved. Score exactly: meaning/content accuracy 40, completeness/key details 30, meaning of key words/constructions 20, coherence/clarity 10. Return ONLY valid JSON with keys score (integer 0-100), strengths (array of short strings), omissions (array of short strings), recommendations (array of short strings), breakdown (object with meaning, completeness, vocabulary, coherence integer subscores whose maximums are 40,30,20,10). Do not award points for length alone. Story:\n'.$story.'\nLearner retelling:\n'.$answer;
  $response=wp_remote_post($s['endpoint'],array('timeout'=>45,'headers'=>array('Authorization'=>'Bearer '.$s['api_key'],'Content-Type'=>'application/json','HTTP-Referer'=>home_url('/'),'X-Title'=>'UA Reels Trainer'),'body'=>wp_json_encode(array('model'=>$s['model'],'temperature'=>0.1,'max_tokens'=>1400,'messages'=>array(array('role'=>'system','content'=>'Return strict JSON only.'),array('role'=>'user','content'=>$prompt))))));
  if(is_wp_error($response))wp_send_json_error(array('message'=>'Не вдалося зв’язатися з AI-провайдером. Спробуй пізніше.'),502);
  $status=(int)wp_remote_retrieve_response_code($response);$body=json_decode(wp_remote_retrieve_body($response),true);
  if($status<200||$status>=300||empty($body['choices'][0]['message']['content']))wp_send_json_error(array('message'=>'AI-провайдер повернув помилку (HTTP '.$status.'). Перевір endpoint, модель і API key.'),502);
  $raw_result=trim((string)$body['choices'][0]['message']['content']);$raw_result=preg_replace('/^```(?:json)?\\s*|\\s*```$/i','',$raw_result);$result=json_decode($raw_result,true);
  if(!is_array($result)||!isset($result['score'],$result['breakdown'])||!is_array($result['breakdown']))wp_send_json_error(array('message'=>'AI повернув відповідь у неочікуваному форматі. Оцінку не збережено.'),502);
  $caps=array('meaning'=>40,'completeness'=>30,'vocabulary'=>20,'coherence'=>10);$sum=0;$breakdown=array();
  foreach($caps as $k=>$cap){$v=max(0,min($cap,(int)($result['breakdown'][$k]??0)));$breakdown[$k]=$v;$sum+=$v;}
  $saved=array('score'=>$sum,'breakdown'=>$breakdown,'strengths'=>array_slice(array_map('sanitize_text_field',(array)($result['strengths']??array())),0,8),'omissions'=>array_slice(array_map('sanitize_text_field',(array)($result['omissions']??array())),0,8),'recommendations'=>array_slice(array_map('sanitize_text_field',(array)($result['recommendations']??array())),0,8),'direction'=>$direction,'scene'=>$scene,'created_at'=>time());
  $history=get_user_meta($uid,'_uart_assessment_history',true);if(!is_array($history))$history=array();
  if(empty($history[$direction])||!is_array($history[$direction]))$history[$direction]=array();
  if(empty($history[$direction][$scene])||!is_array($history[$direction][$scene]))$history[$direction][$scene]=array();
  array_unshift($history[$direction][$scene],$saved);$history[$direction][$scene]=array_slice($history[$direction][$scene],0,10);
  update_user_meta($uid,'_uart_assessment_history',$history);
  wp_send_json_success(array('result'=>$saved));
 }
 public function frontend_data($uid,$direction){
  $p=get_user_meta($uid,'_uart_learning_progress',true);$p=is_array($p)?($p[$direction]??array()):array();
  $done=0;foreach((array)$p as $v)if(!empty($v['completed_at']))$done++;
  return array('progress'=>$p,'completed'=>$done,'total'=>10,'ajaxUrl'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('uart_assessment'));
 }
 public function serve_pwa_resources(){
  if(isset($_GET['uart_manifest'])){
   header('Content-Type: application/manifest+json; charset=utf-8');
   header('Cache-Control: public, max-age=3600');
   $page_id=absint(get_option('ua_reels_trainer_page_id'));$start=esc_url_raw(get_option('uart_canonical_url',''));if(!$start)$start=$page_id?get_permalink($page_id):home_url('/');
   echo wp_json_encode(array('id'=>$start,'name'=>'UA Reels Trainer','short_name'=>'Reels Trainer','description'=>'Mixed-language reading and listening practice','start_url'=>$start,'scope'=>home_url('/'),'display'=>'standalone','background_color'=>'#101827','theme_color'=>'#101827','lang'=>'uk','icons'=>array(array('src'=>UA_REELS_TRAINER_URL.'assets/icon.svg','sizes'=>'any','type'=>'image/svg+xml','purpose'=>'any maskable'))));
   exit;
  }
  if(isset($_GET['uart_pwa_sw'])){
   header('Content-Type: application/javascript; charset=utf-8');
   header('Service-Worker-Allowed: '.home_url('/'));
   header('Cache-Control: no-cache, no-store, must-revalidate');
   $base=UA_REELS_TRAINER_URL;
   echo 'const CACHE="uart-shell-'.esc_js(UA_REELS_TRAINER_VERSION).'";const PAGE_CACHE=CACHE+"-pages";const ASSETS='.wp_json_encode(array($base.'assets/reader.css?ver='.UA_REELS_TRAINER_VERSION,$base.'assets/reader.js?ver='.UA_REELS_TRAINER_VERSION,$base.'assets/icon.svg')).';self.addEventListener("install",e=>e.waitUntil(caches.open(CACHE).then(c=>c.addAll(ASSETS)).then(()=>self.skipWaiting())));self.addEventListener("activate",e=>e.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k.startsWith("uart-shell-")&&k!==CACHE&&k!==PAGE_CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim())));self.addEventListener("fetch",e=>{const r=e.request;if(r.method!=="GET")return;const u=new URL(r.url);if(u.origin!==self.location.origin)return;if(r.mode==="navigate"){e.respondWith(fetch(r).then(resp=>{if(resp.ok&&resp.headers.get("X-UART-Public-Reader")==="1")caches.open(PAGE_CACHE).then(c=>c.put(r,resp.clone()));return resp;}).catch(()=>caches.match(r).then(hit=>hit||new Response("<!doctype html><meta charset=utf-8><meta name=viewport content=width=device-width,initial-scale=1><title>UA Reels Trainer</title><main style=font-family:system-ui;padding:2rem><h1>UA Reels Trainer</h1><p>Offline reading is available after you have opened the trainer while connected to the internet.</p></main>",{headers:{"Content-Type":"text/html; charset=utf-8"}}))));return;}if(u.pathname.includes("wp-admin")||u.pathname.includes("wp-json")||u.search.includes("rest_route")||u.pathname.includes("admin-ajax.php"))return;if(!ASSETS.some(a=>new URL(a).href===u.href))return;e.respondWith(caches.match(r).then(hit=>hit||fetch(r)));});';self.addEventListener("install",e=>e.waitUntil(caches.open(CACHE).then(c=>c.addAll(ASSETS)).then(()=>self.skipWaiting())));self.addEventListener("activate",e=>e.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k.startsWith("uart-shell-")&&k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim())));self.addEventListener("fetch",e=>{const r=e.request;if(r.method!=="GET")return;const u=new URL(r.url);if(u.origin!==self.location.origin||r.mode==="navigate"||u.pathname.includes("wp-admin")||u.pathname.includes("wp-json")||u.search.includes("rest_route")||u.pathname.includes("admin-ajax.php"))return;if(!ASSETS.some(a=>new URL(a).href===u.href))return;e.respondWith(caches.match(r).then(hit=>hit||fetch(r)));});';
   exit;
  }
 }
 private function has_trainer_shortcode(){
  if(!is_singular())return false;$post=get_post();return $post&&has_shortcode($post->post_content,'ua_reels_trainer');
 }
 public function public_reader_cache_header(){
  if(!is_user_logged_in()&&$this->has_trainer_shortcode())header('X-UART-Public-Reader: 1');
 }
 public function pwa_manifest_link(){
  if(!$this->has_trainer_shortcode())return;
  echo '<link rel="manifest" href="'.esc_url(add_query_arg('uart_manifest','1',home_url('/'))).'">'."\n";
  echo '<meta name="theme-color" content="#101827">'."\n";
 }
 public function pwa_install_ui(){
  if(!$this->has_trainer_shortcode())return;
  echo '<div class="uart-pwa-install" hidden><button type="button" class="uart-pwa-install-button">Встановити застосунок</button><span class="uart-pwa-ios-help" hidden>На iPhone: натисни «Поділитися» → «На початковий екран».</span></div>';
  echo '<script>(function(){if("serviceWorker" in navigator){navigator.serviceWorker.register("'.esc_js(add_query_arg('uart_pwa_sw','1',home_url('/'))). '",{scope:"'.esc_js(home_url('/')).'"}).catch(function(){});}var box=document.querySelector(".uart-pwa-install"),btn=box&&box.querySelector("button"),ios=box&&box.querySelector(".uart-pwa-ios-help"),promptEvent=null;if(!box)return;if((window.matchMedia&&window.matchMedia("(display-mode: standalone)").matches)||window.navigator.standalone){box.hidden=true;return;}window.addEventListener("beforeinstallprompt",function(e){e.preventDefault();promptEvent=e;box.hidden=false;});if(/iphone|ipad|ipod/i.test(navigator.userAgent)&&!window.navigator.standalone){box.hidden=false;ios.hidden=false;btn.hidden=true;}if(btn)btn.addEventListener("click",function(){if(!promptEvent)return;promptEvent.prompt();promptEvent.userChoice.finally(function(){promptEvent=null;box.hidden=true;});});window.addEventListener("appinstalled",function(){box.hidden=true;});})();</script>';
 }

}

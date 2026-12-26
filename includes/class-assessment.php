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
  add_action('admin_post_uart_ai_settings',array($this,'save_settings'));
  add_action('wp_ajax_uart_save_progress',array($this,'save_progress'));
  add_action('wp_ajax_uart_assess_answer',array($this,'assess_answer'));
 }
 public static function defaults(){return array('enabled'=>0,'provider'=>'openai','endpoint'=>'https://api.openai.com/v1/chat/completions','model'=>'gpt-4.1-mini','api_key'=>'');}
 public function menu(){add_submenu_page('ua-reels-trainer','AI-перевірка та прогрес','AI та прогрес','manage_options','uart-ai-assessment',array($this,'settings_page'));}
 public function settings_page(){
  if(!current_user_can('manage_options'))return;
  $s=wp_parse_args(get_option(self::OPTION,array()),self::defaults());
  echo '<div class="wrap"><h1>AI-перевірка знань та прогрес</h1><p>AI оцінює переказ уроку за змістом. API ключ зберігається лише на сервері WordPress і не передається браузеру.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="uart_ai_settings">';
  wp_nonce_field('uart_ai_settings');
  echo '<p><label><input type="checkbox" name="enabled" value="1" '.checked(!empty($s['enabled']),true,false).'> Увімкнути AI-перевірку</label></p>';
  echo '<p>Провайдер<br><select name="provider"><option value="openai" '.selected($s['provider'],'openai',false).'>OpenAI</option><option value="openrouter" '.selected($s['provider'],'openrouter',false).'>OpenRouter</option><option value="custom" '.selected($s['provider'],'custom',false).'>Custom OpenAI-compatible</option></select></p>';
  echo '<p>API endpoint<br><input class="large-text" name="endpoint" value="'.esc_attr($s['endpoint']).'"></p><p>Model<br><input class="regular-text" name="model" value="'.esc_attr($s['model']).'"></p>';
  echo '<p>API key<br><input type="password" autocomplete="new-password" class="large-text" name="api_key" value="'.esc_attr($s['api_key']).'"></p>';
  echo '<p><small>Приклади endpoint: OpenAI https://api.openai.com/v1/chat/completions; OpenRouter https://openrouter.ai/api/v1/chat/completions. Ключ не додається до GitHub або ZIP.</small></p>';
  submit_button('Зберегти налаштування AI');echo '</form><h2>Зберігання</h2><p>Прогрес і результати перевірок зберігаються окремо для кожного користувача та напрямку. Аудіозапис не надсилається і не зберігається.</p></div>';
 }
 public function save_settings(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_ai_settings');
  $old=wp_parse_args(get_option(self::OPTION,array()),self::defaults());
  $provider=sanitize_key($_POST['provider']??'openai');if(!in_array($provider,array('openai','openrouter','custom'),true))$provider='openai';
  $endpoint=esc_url_raw(wp_unslash($_POST['endpoint']??''));$model=sanitize_text_field(wp_unslash($_POST['model']??''));
  $key=sanitize_text_field(wp_unslash($_POST['api_key']??''));
  update_option(self::OPTION,array('enabled'=>empty($_POST['enabled'])?0:1,'provider'=>$provider,'endpoint'=>$endpoint?:self::defaults()['endpoint'],'model'=>$model?:'gpt-4.1-mini','api_key'=>$key!==''?$key:$old['api_key']),false);
  wp_safe_redirect(admin_url('admin.php?page=uart-ai-assessment&saved=1'));exit;
 }
 private function valid_request(){
  if(!is_user_logged_in())wp_send_json_error(array('message'=>'Увійдіть у свій акаунт.'),401);
  check_ajax_referer('uart_assessment','nonce');
  $billing=get_option('uart_client_billing',array());$user=get_userdata(get_current_user_id());
  $white=is_array($billing['whitelist_emails']??null)?array_map('strtolower',$billing['whitelist_emails']):array();
  $access=get_user_meta(get_current_user_id(),'_ua_reels_client_access',true);
  $paid=is_array($access)&&($access['status']??'')==='active'&&(!empty($access['lifetime'])||(int)($access['expires']??0)>time());
  $trial=(int)get_user_meta(get_current_user_id(),'_ua_reels_trial_started',true);
  $days=min(30,max(1,absint($billing['trial_days']??5)));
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
  if(!in_array($direction,array('uk-en','en-uk'),true)||!$scene||mb_strlen($story)<30||mb_strlen($answer)<20||mb_strlen($answer)>12000)wp_send_json_error(array('message'=>'Додай змістовний переказ уроку текстом або через диктування.'),400);
  $s=wp_parse_args(get_option(self::OPTION,array()),self::defaults());
  if(empty($s['enabled'])||empty($s['api_key'])||empty($s['endpoint'])||empty($s['model']))wp_send_json_error(array('message'=>'AI-перевірка ще не налаштована адміністратором. Текст відповіді не оцінювався.'),503);
  $answer_language=$direction==='uk-en'?'Ukrainian':'English';
  $prompt='You are a careful language-learning assessor. The learner retells the complete mixed-language story in '.$answer_language.'. Do not require literal translation. Accept natural paraphrase if meaning is preserved. Score exactly: meaning/content accuracy 40, completeness/key details 30, meaning of key words/constructions 20, coherence/clarity 10. Return ONLY valid JSON with keys score (integer 0-100), strengths (array of short strings), omissions (array of short strings), recommendations (array of short strings), breakdown (object with meaning, completeness, vocabulary, coherence integer subscores whose maximums are 40,30,20,10). Do not award points for length alone. Story:\n'.$story.'\nLearner retelling:\n'.$answer;
  $response=wp_remote_post($s['endpoint'],array('timeout'=>45,'headers'=>array('Authorization'=>'Bearer '.$s['api_key'],'Content-Type'=>'application/json','HTTP-Referer'=>home_url('/'),'X-Title'=>'UA Reels Trainer'),'body'=>wp_json_encode(array('model'=>$s['model'],'temperature'=>0.1,'response_format'=>array('type'=>'json_object'),'messages'=>array(array('role'=>'system','content'=>'Return strict JSON only.'),array('role'=>'user','content'=>$prompt))))));
  if(is_wp_error($response))wp_send_json_error(array('message'=>'Не вдалося зв’язатися з AI-провайдером. Спробуй пізніше.'),502);
  $status=(int)wp_remote_retrieve_response_code($response);$body=json_decode(wp_remote_retrieve_body($response),true);
  if($status<200||$status>=300||empty($body['choices'][0]['message']['content']))wp_send_json_error(array('message'=>'AI-провайдер повернув помилку (HTTP '.$status.'). Перевір endpoint, модель і API key.'),502);
  $result=json_decode($body['choices'][0]['message']['content'],true);
  if(!is_array($result)||!isset($result['score'],$result['breakdown'])||!is_array($result['breakdown']))wp_send_json_error(array('message'=>'AI повернув відповідь у неочікуваному форматі. Оцінку не збережено.'),502);
  $caps=array('meaning'=>40,'completeness'=>30,'vocabulary'=>20,'coherence'=>10);$sum=0;$breakdown=array();
  foreach($caps as $k=>$cap){$v=max(0,min($cap,(int)($result['breakdown'][$k]??0)));$breakdown[$k]=$v;$sum+=$v;}
  $saved=array('score'=>$sum,'breakdown'=>$breakdown,'strengths'=>array_slice(array_map('sanitize_text_field',(array)($result['strengths']??array())),0,8),'omissions'=>array_slice(array_map('sanitize_text_field',(array)($result['omissions']??array())),0,8),'recommendations'=>array_slice(array_map('sanitize_text_field',(array)($result['recommendations']??array())),0,8),'direction'=>$direction,'scene'=>$scene,'created_at'=>time());
  $history=get_user_meta($uid,'_uart_assessment_history',true);if(!is_array($history))$history=array();array_unshift($history,$saved);update_user_meta($uid,'_uart_assessment_history',array_slice($history,0,50));
  wp_send_json_success(array('result'=>$saved));
 }
 public function frontend_data($uid,$direction){
  $p=get_user_meta($uid,'_uart_learning_progress',true);$p=is_array($p)?($p[$direction]??array()):array();
  $done=0;foreach((array)$p as $v)if(!empty($v['completed_at']))$done++;
  return array('progress'=>$p,'completed'=>$done,'total'=>10,'ajaxUrl'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('uart_assessment'));
 }
}

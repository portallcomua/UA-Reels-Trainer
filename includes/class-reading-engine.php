<?php
if (!defined('ABSPATH')) exit;

/**
 * Reading-first learning engine inspired by the Ilya Frank reading approach.
 * Guided fragments are stored separately from the uninterrupted original text.
 */
final class UA_Reels_Trainer_Reader {
 const OPTION='uart_reading_stories';
 private static $instance;
 public static function instance(){if(!self::$instance)self::$instance=new self();return self::$instance;}
 private function __construct(){
  add_action('init',array($this,'replace_shortcode'),99);
  add_action('admin_menu',array($this,'admin_menu'),30);
  add_action('admin_post_uart_save_stories',array($this,'save_stories'));
 }
 private function defaults(){return require UA_REELS_TRAINER_DIR.'includes/default-stories.php';}
 private function stories(){
  $s=get_option(self::OPTION,array());
  return is_array($s)&&$s?$s:$this->defaults();
 }
 public function replace_shortcode(){
  remove_shortcode('ua_reels_trainer');
  add_shortcode('ua_reels_trainer',array($this,'shortcode'));
 }
 private function pro_access($uid){
  $a=get_user_meta($uid,'_ua_reels_client_access',true);
  if(is_array($a)&&($a['status']??'')==='active'&&(!empty($a['lifetime'])||(int)($a['expires']??0)>time()))return true;
  $start=(int)get_user_meta($uid,'_ua_reels_trial_started',true);
  if(!$start){$start=time();update_user_meta($uid,'_ua_reels_trial_started',$start);}
  $settings=get_option('uart_client_billing',array());$days=isset($settings['trial_days'])?absint($settings['trial_days']):30;
  return $days>0&&(time()-$start)<$days*DAY_IN_SECONDS;
 }
 public function shortcode(){
  if(!is_user_logged_in())return '<div class="uart-login"><h2>Читання англійською</h2><p>Увійдіть або зареєструйтеся, щоб читати навчальні історії.</p><a class="uart-button" href="'.esc_url(wp_login_url(get_permalink())).'">Увійти</a> <a class="uart-button uart-button-light" href="'.esc_url(wp_registration_url()).'">Реєстрація</a></div>';
  $stories=$this->stories();$pro=$this->pro_access(get_current_user_id());$visible=$pro?$stories:array_slice($stories,0,1,true);
  wp_enqueue_style('uart-reader',UA_REELS_TRAINER_URL.'assets/reader.css',array(),UA_REELS_TRAINER_VERSION);
  wp_enqueue_script('uart-reader',UA_REELS_TRAINER_URL.'assets/reader.js',array(),UA_REELS_TRAINER_VERSION,true);
  $public=array();
  foreach($visible as $key=>$story){
   $fragments=array();
   foreach((array)($story['fragments']??array()) as $f){
    $en=sanitize_text_field($f['en']??'');$uk=sanitize_text_field($f['uk']??'');$note=sanitize_text_field($f['note']??'');
    if($en!=='')$fragments[]=array('en'=>$en,'uk'=>$uk,'note'=>$note);
   }
   if(!$fragments)continue;
   $public[$key]=array('title'=>sanitize_text_field($story['title']??$key),'level'=>sanitize_text_field($story['level']??''),'category'=>sanitize_text_field($story['category']??''),'description'=>sanitize_text_field($story['description']??''),'fragments'=>$fragments);
  }
  wp_localize_script('uart-reader','UARtReader',array('stories'=>$public));
  ob_start(); ?>
  <div class="uart-reader-app" data-ua-reels-reader>
   <header class="uart-reader-head"><span class="uart-reader-kicker">UA READING TRAINER</span><h2>Читай і розумій англійською</h2><p>Спочатку з перекладом і поясненнями. Потім — той самий текст без підказок.</p></header>
   <div class="uart-story-list">
   <?php foreach($public as $key=>$story): ?>
    <button type="button" class="uart-story-card" data-story="<?php echo esc_attr($key); ?>"><strong><?php echo esc_html($story['title']); ?></strong><small><?php echo esc_html($story['level'].' · '.$story['category']); ?></small><p><?php echo esc_html($story['description']); ?></p><small><?php echo count($story['fragments']); ?> фрагментів</small></button>
   <?php endforeach; ?>
   <?php if(!$pro): ?><div class="uart-story-card"><strong>Більше історій у PRO</strong><p>Відкрийте повну бібліотеку читання.</p><?php echo UA_Reels_Trainer_Client_Billing::instance()->render_plans(); ?></div><?php endif; ?>
   </div>
   <section class="uart-reader" hidden>
    <div class="uart-reader-toolbar"><button type="button" class="uart-reader-back">← Усі історії</button><button type="button" data-reader-mode="guided" aria-pressed="true">Обидва варіанти</button><button type="button" data-reader-mode="clean" aria-pressed="false">Лише чистий текст</button></div>
    <h3 class="uart-reader-title"></h3><div class="uart-reader-level"></div>
    <div class="uart-guided"></div><div class="uart-clean" hidden></div>
    <div class="uart-reader-actions"><button type="button" class="uart-prev">← Попередній фрагмент</button><button type="button" class="uart-listen">🔊 Прослухати фрагмент</button><button type="button" class="uart-stop">Зупинити</button><button type="button" class="uart-next">Наступний фрагмент →</button></div>
   </section>
  </div>
  <?php return ob_get_clean();
 }
 public function admin_menu(){add_submenu_page('ua-reels-trainer','Бібліотека читання','Бібліотека читання','manage_options','uart-reading-library',array($this,'admin_page'));}
 public function admin_page(){
  if(!current_user_can('manage_options'))return;$stories=$this->stories(); ?>
  <div class="wrap"><h1>Бібліотека читання — метод із підказками та чистим текстом</h1>
  <p>Кожен рядок — один логічний фрагмент. Формат: <code>Англійське речення || дослівний переклад || коротке пояснення</code>. Чистий текст формується з англійських речень автоматично, у тому самому порядку.</p>
  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="uart_save_stories"><?php wp_nonce_field('uart_save_stories'); ?>
  <?php foreach($stories as $key=>$story): ?><details open style="background:#fff;border:1px solid #ccd0d4;padding:14px;margin:12px 0"><summary><strong><?php echo esc_html($story['title']??$key); ?></strong></summary>
   <p><label>Назва<br><input class="regular-text" name="stories[<?php echo esc_attr($key); ?>][title]" value="<?php echo esc_attr($story['title']??''); ?>"></label></p>
   <p><label>Рівень (A1, A2, B1...)<br><input name="stories[<?php echo esc_attr($key); ?>][level]" value="<?php echo esc_attr($story['level']??''); ?>"></label>
   <label>Категорія<br><input name="stories[<?php echo esc_attr($key); ?>][category]" value="<?php echo esc_attr($story['category']??''); ?>"></label></p>
   <p><label>Короткий опис<br><input class="large-text" name="stories[<?php echo esc_attr($key); ?>][description]" value="<?php echo esc_attr($story['description']??''); ?>"></label></p>
   <p><label>Фрагменти — один рядок на речення<br><textarea class="large-text" rows="10" name="stories[<?php echo esc_attr($key); ?>][fragments]"><?php $lines=array();foreach((array)($story['fragments']??array()) as $f)$lines[]=($f['en']??'').' || '.($f['uk']??'').' || '.($f['note']??'');echo esc_textarea(implode("\n",$lines)); ?></textarea></label></p>
   <p><label><input type="checkbox" name="stories[<?php echo esc_attr($key); ?>][delete]" value="1"> Видалити історію</label></p>
  </details><?php endforeach; ?>
  <h2>Додати нову історію</h2><p><label>Ключ латиницею<br><input name="new_story[key]" pattern="[a-z0-9_-]+" placeholder="a-small-adventure"></label></p>
  <p><label>Назва<br><input class="regular-text" name="new_story[title]"></label> <label>Рівень<br><input name="new_story[level]" placeholder="A2"></label> <label>Категорія<br><input name="new_story[category]"></label></p>
  <p><label>Опис<br><input class="large-text" name="new_story[description]"></label></p>
  <p><label>Фрагменти (формат: English || український переклад || пояснення)<br><textarea class="large-text" rows="8" name="new_story[fragments]"></textarea></label></p>
  <?php submit_button('Зберегти бібліотеку історій'); ?></form>
  <p>Shortcode залишається без змін: <code>[ua_reels_trainer]</code>. Безкоштовна версія відкриває першу історію, PRO — усю бібліотеку.</p></div>
 <?php }
 private function parse_fragments($raw){
  $out=array();foreach(preg_split('/\r\n|\r|\n/',(string)$raw) as $line){$line=trim($line);if($line==='')continue;$p=array_map('trim',explode('||',$line,3));$en=sanitize_text_field($p[0]??'');if($en==='')continue;$out[]=array('en'=>$en,'uk'=>sanitize_text_field($p[1]??''),'note'=>sanitize_text_field($p[2]??''));}return array_slice($out,0,200);
 }
 public function save_stories(){
  if(!current_user_can('manage_options'))wp_die('Forbidden',403);check_admin_referer('uart_save_stories');
  $input=wp_unslash($_POST['stories']??array());$clean=array();
  foreach((array)$input as $key=>$s){$key=sanitize_key($key);if(!$key||!empty($s['delete']))continue;$fr=$this->parse_fragments($s['fragments']??'');if(!$fr)continue;
   $clean[$key]=array('title'=>sanitize_text_field($s['title']??$key),'level'=>sanitize_text_field($s['level']??''),'category'=>sanitize_text_field($s['category']??''),'description'=>sanitize_text_field($s['description']??''),'fragments'=>$fr);
  }
  $n=wp_unslash($_POST['new_story']??array());$key=sanitize_key($n['key']??'');$fr=$this->parse_fragments($n['fragments']??'');
  if($key&&!isset($clean[$key])&&$fr)$clean[$key]=array('title'=>sanitize_text_field($n['title']??$key),'level'=>sanitize_text_field($n['level']??''),'category'=>sanitize_text_field($n['category']??''),'description'=>sanitize_text_field($n['description']??''),'fragments'=>$fr);
  if($clean)update_option(self::OPTION,$clean,false);
  wp_safe_redirect(admin_url('admin.php?page=uart-reading-library&saved=1'));exit;
 }
}

<?php
/**
 * Plugin Name: UA Reels Trainer
 * Description: Вертикальний тренажер англійської з озвученням фраз у стилі Reels.
 * Version: 1.0.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * Update URI: https://github.com/portallcomua/UA-Reels-Trainer
 * Text Domain: ua-reels-trainer
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
define( 'UA_REELS_TRAINER_VERSION', '1.0.0' );
define( 'UA_REELS_TRAINER_FILE', __FILE__ );
define( 'UA_REELS_TRAINER_DIR', plugin_dir_path( __FILE__ ) );
define( 'UA_REELS_TRAINER_URL', plugin_dir_url( __FILE__ ) );
if ( ! defined( 'UA_REELS_TRAINER_EDITION' ) ) { define( 'UA_REELS_TRAINER_EDITION', 'free' ); }

final class UA_Reels_Trainer {
	const SLUG = 'ua-reels-trainer';
	const STATS = 'ua_reels_trainer_stats';
	private static $instance;
	private $defaults = array();

	public static function instance() {
		if ( ! self::$instance ) { self::$instance = new self(); }
		return self::$instance;
	}
	private function __construct() {
		$this->defaults = require UA_REELS_TRAINER_DIR . 'includes/default-topics.php';
		add_shortcode( 'ua_reels_trainer', array( $this, 'shortcode' ) );
		add_filter( 'gettext', array( $this, 'translate_strings' ), 10, 3 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_ua_reels_save_topics', array( $this, 'save_topics' ) );
		add_action( 'wp_ajax_ua_reels_event', array( $this, 'track_event' ) );
		add_action( 'admin_footer', array( $this, 'admin_ad' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );
		add_action( 'rest_api_init', array( $this, 'rest_routes' ) );
		add_action( 'plugins_loaded', array( 'UA_Reels_Trainer_Updater', 'init' ), 30 );
	}
	public static function activate() {
		$page = get_page_by_path( 'english-reels-trainer' );
		if ( ! $page ) {
			$id = wp_insert_post( array( 'post_title' => 'Тренажер англійської', 'post_name' => 'english-reels-trainer', 'post_status' => 'publish', 'post_type' => 'page', 'post_content' => '[ua_reels_trainer]' ) );
			if ( $id && ! is_wp_error( $id ) ) { update_option( 'ua_reels_trainer_page_id', (int) $id ); }
		} else { update_option( 'ua_reels_trainer_page_id', (int) $page->ID ); }
		self::add_to_menu();
	}
	private static function add_to_menu() {
		$page_id = absint( get_option( 'ua_reels_trainer_page_id' ) );
		$locations = get_nav_menu_locations();
		if ( ! $page_id || ! $locations ) { return; }
		$menu_id = absint( reset( $locations ) );
		if ( ! $menu_id ) { return; }
		foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
			if ( (int) $item->object_id === $page_id && 'page' === $item->object ) { return; }
		}
		wp_update_nav_menu_item( $menu_id, 0, array( 'menu-item-title' => 'Тренажер англійської', 'menu-item-object' => 'page', 'menu-item-object-id' => $page_id, 'menu-item-type' => 'post_type', 'menu-item-status' => 'publish' ) );
	}
	public function assets() {
		wp_register_style( 'ua-reels-trainer', UA_REELS_TRAINER_URL . 'assets/trainer.css', array(), UA_REELS_TRAINER_VERSION );
		wp_register_script( 'ua-reels-trainer', UA_REELS_TRAINER_URL . 'assets/trainer.js', array(), UA_REELS_TRAINER_VERSION, true );
	}
	private function topics() {
		$saved = get_option( 'ua_reels_trainer_topics', array() );
		return is_array( $saved ) && $saved ? $saved : $this->defaults;
	}
	private function domain() {
		return strtolower( preg_replace( '/^www\\./i', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}
	private function site_pro() {
		$host = $this->domain();
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || '.local' === substr( $host, -6 ) || '.test' === substr( $host, -5 ) ) { return true; }
		$cached = get_transient( 'ua_reels_trainer_site_license' );
		if ( is_array( $cached ) ) { return ! empty( $cached['valid'] ); }
		$url = add_query_arg( array( 'service' => 'ua-reels-trainer', 'domain' => $host ), 'https://uaserver.pp.ua/wp-json/upb/v1/status' );
		$r = wp_safe_remote_get( $url, array( 'timeout' => 8, 'redirection' => 2, 'headers' => array( 'Accept' => 'application/json', 'User-Agent' => 'UA-Reels-Trainer/' . UA_REELS_TRAINER_VERSION ) ) );
		$d = array();
		if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) { $d = json_decode( wp_remote_retrieve_body( $r ), true ); }
		$valid = is_array( $d ) && ( ! empty( $d['valid'] ) || ! empty( $d['premium'] ) );
		set_transient( 'ua_reels_trainer_site_license', array( 'valid' => $valid ), 15 * MINUTE_IN_SECONDS );
		return $valid;
	}
	private function trial_active( $uid ) {
		$start = (int) get_user_meta( $uid, '_ua_reels_trial_started', true );
		if ( ! $start ) { $start = time(); update_user_meta( $uid, '_ua_reels_trial_started', $start ); }
		return ( time() - $start ) < 30 * DAY_IN_SECONDS;
	}
	private function client_paid( $uid ) {
		$a = get_user_meta( $uid, '_ua_reels_client_access', true );
		if ( is_array( $a ) && 'active' === ( $a['status'] ?? '' ) ) {
			return ! empty( $a['lifetime'] ) || ( ! empty( $a['expires'] ) && (int) $a['expires'] > time() );
		}
		return (bool) apply_filters( 'ua_reels_trainer_client_access', false, $uid, get_current_blog_id() );
	}
	private function client_pro( $uid ) { return $this->trial_active( $uid ) || $this->client_paid( $uid ); }
	private function client_service() {
		$cached = get_transient( 'ua_reels_trainer_clients_service' );
		if ( is_array( $cached ) && ! empty( $cached['slug'] ) ) { return $cached; }
		$url = add_query_arg( array( 'service' => 'ua-reels-trainer-clients', 'locale' => determine_locale() ), 'https://uaserver.pp.ua/wp-json/upb/v1/service' );
		$r = wp_safe_remote_get( $url, array( 'timeout' => 8, 'redirection' => 2, 'headers' => array( 'Accept' => 'application/json', 'User-Agent' => 'UA-Reels-Trainer/' . UA_REELS_TRAINER_VERSION ) ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) { return array(); }
		$d = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $d ) || 'ua-reels-trainer-clients' !== sanitize_title( $d['slug'] ?? '' ) ) { return array(); }
		set_transient( 'ua_reels_trainer_clients_service', $d, 10 * MINUTE_IN_SECONDS );
		return $d;
	}

	public function translate_strings( $translated, $original, $domain ) {
		if ( 'ua-reels-trainer' !== $domain || 0 === strpos( determine_locale(), 'uk' ) ) { return $translated; }
		$map = array(
			'Тренажер англійської' => 'English listening trainer',
			'Увійдіть або зареєструйтеся, щоб почати заняття.' => 'Log in or register to start practising.',
			'Увійти' => 'Log in', 'Реєстрація' => 'Register',
			'Англійська на слух' => 'English listening practice',
			'Слухайте. Повторюйте. Запам’ятовуйте.' => 'Listen. Repeat. Remember.',
			'фраз' => 'phrases', 'Ще 5 тематичних наборів' => '5 more topic collections',
			'Доступ надається після активації підписки' => 'Access is available with an active subscription',
			'Теми' => 'Topics', 'Прослухайте фразу та повторіть уголос' => 'Listen to the phrase and repeat it aloud',
			'Приховати текст' => 'Hide text', 'Показати текст' => 'Show text',
			'Слухати' => 'Listen', 'Пауза' => 'Pause', 'Повторити' => 'Repeat',
			'Наступна фраза' => 'Next phrase',
			'Озвучення використовує голоси вашого браузера або пристрою. Наявність англійського голосу залежить від системи.' => 'Speech uses voices available in your browser or device. English voice availability depends on your system.',
			'Редагуйте готові тематичні набори англійських фраз. Перекладу та особистих словників у плагіні немає.' => 'Manage the ready-made English phrase collections. The plugin does not include translation or personal dictionaries.',
			'Запуски' => 'Sessions started', 'Завершення' => 'Completions', 'Унікальні відвідувачі (за днями)' => 'Unique visitors (daily)', 'Теми' => 'Topics',
			'Навчальні набори' => 'Learning collections', 'Назва' => 'Title', 'Іконка' => 'Icon',
			'Фрази англійською — кожна з нового рядка' => 'English phrases — one per line',
			'Зберегти набори' => 'Save collections', 'Налаштування' => 'Settings',
			'Клієнтський сервіс UAPM:' => 'UAPM client service:',
			'Видалити цю тему' => 'Delete this topic', 'Додати нову тему' => 'Add a new topic', 'Додати тему' => 'Add topic',
			'Оформити доступ' => 'Get access',
			'Ліцензія самого плагіна перевіряється окремо від підписки учня:' => 'The plugin license is checked separately from a learner subscription:',
			'Активна' => 'Active',
			'Не активна / не додано до whitelist' => 'Inactive / not whitelisted',
		);
		return isset( $map[ $original ] ) ? $map[ $original ] : $translated;
	}
	
	public function shortcode() {
		if ( ! is_user_logged_in() ) {
			return '<div class="uart-login"><h2>' . esc_html__( 'Тренажер англійської', 'ua-reels-trainer' ) . '</h2><p>' . esc_html__( 'Увійдіть або зареєструйтеся, щоб почати заняття.', 'ua-reels-trainer' ) . '</p><a class="uart-button" href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Увійти', 'ua-reels-trainer' ) . '</a> <a class="uart-button uart-button-light" href="' . esc_url( wp_registration_url() ) . '">' . esc_html__( 'Реєстрація', 'ua-reels-trainer' ) . '</a></div>';
		}
		$uid = get_current_user_id();
		$paid = $this->client_paid( $uid );
		$trial = $paid ? false : $this->trial_active( $uid );
		$pro = $trial || $paid;
		$topics = $this->topics();
		$visible = $pro ? $topics : array_slice( $topics, 0, 5, true );
		$client_service = $this->client_service();
		$checkout_url = $client_service['checkout_url'] ?? $client_service['url'] ?? '';
		wp_enqueue_style( 'ua-reels-trainer' );
		wp_enqueue_script( 'ua-reels-trainer' );
		wp_localize_script( 'ua-reels-trainer', 'UARtData', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'ua_reels_event' ), 'topics' => $visible,
			'labels' => array( 'play' => __( 'Слухати', 'ua-reels-trainer' ), 'pause' => __( 'Пауза', 'ua-reels-trainer' ), 'repeat' => __( 'Повторити', 'ua-reels-trainer' ), 'show' => __( 'Показати текст', 'ua-reels-trainer' ), 'hide' => __( 'Приховати текст', 'ua-reels-trainer' ) ),
		) );
		ob_start(); ?>
		<div class="uart-app" data-ua-reels-app>
			<?php $this->frontend_ad(); ?>
			<div class="uart-shell">
				<header class="uart-heading"><span class="uart-kicker">UA REELS TRAINER</span><h2><?php esc_html_e( 'Англійська на слух', 'ua-reels-trainer' ); ?></h2><p><?php esc_html_e( 'Слухайте. Повторюйте. Запам’ятовуйте.', 'ua-reels-trainer' ); ?></p></header>
				<div class="uart-topic-grid">
				<?php foreach ( $visible as $key => $topic ) : ?>
					<button class="uart-topic" type="button" data-topic="<?php echo esc_attr( $key ); ?>"><span class="uart-topic-icon"><?php echo esc_html( $topic['icon'] ?? '▶' ); ?></span><strong><?php echo esc_html( $topic['title'] ?? $key ); ?></strong><small><?php echo esc_html( count( $topic['phrases'] ?? array() ) ); ?> <?php esc_html_e( 'фраз', 'ua-reels-trainer' ); ?></small></button>
				<?php endforeach; ?>
				<?php if ( ! $pro ) : ?><div class="uart-pro-tile"><strong>PRO</strong><span><?php esc_html_e( 'Ще 5 тематичних наборів', 'ua-reels-trainer' ); ?></span><small><?php esc_html_e( 'Доступ надається після активації підписки', 'ua-reels-trainer' ); ?></small><?php if ( $checkout_url && wp_http_validate_url( $checkout_url ) ) : ?><a class="uart-button" href="<?php echo esc_url( $checkout_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Оформити доступ', 'ua-reels-trainer' ); ?></a><?php endif; ?></div><?php endif; ?>
				</div>
				<div class="uart-player" hidden><div class="uart-scene">
					<div class="uart-player-top"><button type="button" class="uart-back">← <?php esc_html_e( 'Теми', 'ua-reels-trainer' ); ?></button><span class="uart-counter">1 / 1</span></div>
					<div class="uart-player-content"><span class="uart-topic-label"></span><div class="uart-phrase" aria-live="polite"></div><p class="uart-hint"><?php esc_html_e( 'Прослухайте фразу та повторіть уголос', 'ua-reels-trainer' ); ?></p><button type="button" class="uart-reveal"><?php esc_html_e( 'Приховати текст', 'ua-reels-trainer' ); ?></button></div>
					<div class="uart-player-controls"><button type="button" class="uart-control uart-play">▶ <?php esc_html_e( 'Слухати', 'ua-reels-trainer' ); ?></button><button type="button" class="uart-control uart-repeat">↻ <?php esc_html_e( 'Повторити', 'ua-reels-trainer' ); ?></button><button type="button" class="uart-control uart-next"><?php esc_html_e( 'Наступна фраза', 'ua-reels-trainer' ); ?> →</button></div>
				</div></div>
				<p class="uart-footnote"><?php esc_html_e( 'Озвучення використовує голоси вашого браузера або пристрою. Наявність англійського голосу залежить від системи.', 'ua-reels-trainer' ); ?></p>
			</div>
		</div><?php
		return ob_get_clean();
	}
	public function track_event() {
		check_ajax_referer( 'ua_reels_event', 'nonce' );
		if ( ! is_user_logged_in() ) { wp_send_json_error( array( 'message' => 'login_required' ), 401 ); }
		$type = sanitize_key( wp_unslash( $_POST['event'] ?? '' ) );
		$topic = sanitize_key( wp_unslash( $_POST['topic'] ?? '' ) );
		if ( ! in_array( $type, array( 'start', 'complete' ), true ) ) { wp_send_json_error( array( 'message' => 'invalid_event' ), 400 ); }
		$stats = get_option( self::STATS, array() ); $day = gmdate( 'Y-m-d' );
		if ( empty( $stats[ $day ] ) ) { $stats[ $day ] = array( 'starts' => 0, 'completions' => 0, 'topics' => array(), 'visitors' => array() ); }
		if ( empty( $stats[ $day ]['visitors'] ) || ! is_array( $stats[ $day ]['visitors'] ) ) { $stats[ $day ]['visitors'] = array(); }
		$visitor_hash = hash_hmac( 'sha256', (string) get_current_user_id(), wp_salt( 'auth' ) );
		$stats[ $day ]['visitors'][ $visitor_hash ] = 1;
		$key = 'start' === $type ? 'starts' : 'completions'; $stats[ $day ][ $key ]++;
		if ( $topic ) { $stats[ $day ]['topics'][ $topic ] = (int) ( $stats[ $day ]['topics'][ $topic ] ?? 0 ) + 1; }
		update_option( self::STATS, $stats, false ); wp_send_json_success();
	}
	public function menu() { add_menu_page( 'UA Reels Trainer', 'UA Reels Trainer', 'manage_options', self::SLUG, array( $this, 'admin_page' ), 'dashicons-format-video', 58 ); }
	public function admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$topics = $this->topics(); $stats = get_option( self::STATS, array() ); $starts = 0; $done = 0; $visitors = 0;
		foreach ( $stats as $d ) { $starts += (int) ( $d['starts'] ?? 0 ); $done += (int) ( $d['completions'] ?? 0 ); $visitors += count( $d['visitors'] ?? array() ); }
		?>
		<div class="wrap"><h1>UA Reels Trainer</h1><p><?php esc_html_e( 'Редагуйте готові тематичні набори англійських фраз. Перекладу та особистих словників у плагіні немає.', 'ua-reels-trainer' ); ?></p>
		<div style="display:flex;gap:14px;flex-wrap:wrap"><div class="card"><h2><?php echo esc_html( $starts ); ?></h2><p><?php esc_html_e( 'Запуски', 'ua-reels-trainer' ); ?></p></div><div class="card"><h2><?php echo esc_html( $done ); ?></h2><p><?php esc_html_e( 'Завершення', 'ua-reels-trainer' ); ?></p></div><div class="card"><h2><?php echo esc_html( $visitors ); ?></h2><p><?php esc_html_e( 'Унікальні відвідувачі (за днями)', 'ua-reels-trainer' ); ?></p></div><div class="card"><h2><?php echo esc_html( count( $topics ) ); ?></h2><p><?php esc_html_e( 'Теми', 'ua-reels-trainer' ); ?></p></div></div>
		<h2><?php esc_html_e( 'Навчальні набори', 'ua-reels-trainer' ); ?></h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="ua_reels_save_topics"><?php wp_nonce_field( 'ua_reels_save_topics' ); ?>
		<?php foreach ( $topics as $key => $topic ) : ?><details style="background:#fff;border:1px solid #dcdcde;padding:12px;margin:10px 0"><summary><strong><?php echo esc_html( ( $topic['icon'] ?? '' ) . ' ' . ( $topic['title'] ?? $key ) ); ?></strong></summary><p><label><input type="checkbox" name="topics[<?php echo esc_attr( $key ); ?>][delete]" value="1"> <?php esc_html_e( 'Видалити цю тему', 'ua-reels-trainer' ); ?></label></p>
		<p><label><?php esc_html_e( 'Назва', 'ua-reels-trainer' ); ?><br><input class="regular-text" name="topics[<?php echo esc_attr( $key ); ?>][title]" value="<?php echo esc_attr( $topic['title'] ?? '' ); ?>"></label></p>
		<p><label><?php esc_html_e( 'Іконка', 'ua-reels-trainer' ); ?><br><input name="topics[<?php echo esc_attr( $key ); ?>][icon]" value="<?php echo esc_attr( $topic['icon'] ?? '' ); ?>"></label></p>
		<p><label><?php esc_html_e( 'Фрази англійською — кожна з нового рядка', 'ua-reels-trainer' ); ?><br><textarea class="large-text" rows="7" name="topics[<?php echo esc_attr( $key ); ?>][phrases]"><?php echo esc_textarea( implode( "\n", $topic['phrases'] ?? array() ) ); ?></textarea></label></p></details><?php endforeach; ?>
		<?php submit_button( __( 'Зберегти набори', 'ua-reels-trainer' ) ); ?></form>
		<h2><?php esc_html_e( 'Додати нову тему', 'ua-reels-trainer' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="ua_reels_save_topics"><?php wp_nonce_field( 'ua_reels_save_topics' ); ?>
		<p><label>Key (latin)<br><input name="new_topic[key]" class="regular-text" pattern="[a-z0-9_-]+" placeholder="home-life"></label></p>
		<p><label><?php esc_html_e( 'Назва теми', 'ua-reels-trainer' ); ?><br><input name="new_topic[title]" class="regular-text"></label></p>
		<p><label><?php esc_html_e( 'Іконка', 'ua-reels-trainer' ); ?><br><input name="new_topic[icon]" maxlength="8"></label></p>
		<p><label><?php esc_html_e( 'Фрази англійською — кожна з нового рядка', 'ua-reels-trainer' ); ?><br><textarea name="new_topic[phrases]" rows="6" class="large-text"></textarea></label></p>
		<?php submit_button( __( 'Додати тему', 'ua-reels-trainer' ) ); ?></form><p>Shortcode: <code>[ua_reels_trainer]</code></p>
		<p><?php esc_html_e( 'Клієнтський сервіс UAPM:', 'ua-reels-trainer' ); ?> <code>ua-reels-trainer-clients</code></p><p><?php esc_html_e( 'Ліцензія самого плагіна перевіряється окремо від підписки учня:', 'ua-reels-trainer' ); ?> <strong><?php echo $this->site_pro() ? esc_html__( 'Активна', 'ua-reels-trainer' ) : esc_html__( 'Не активна / не додано до whitelist', 'ua-reels-trainer' ); ?></strong></p></div><?php
	}
	public function save_topics() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Forbidden', 403 ); }
		check_admin_referer( 'ua_reels_save_topics' );
		$raw = isset( $_POST['topics'] ) && is_array( $_POST['topics'] ) ? wp_unslash( $_POST['topics'] ) : array(); $clean = array();
		foreach ( $raw as $key => $topic ) {
			$key = sanitize_key( $key );
			if ( ! empty( $topic['delete'] ) ) { continue; }
			$title = sanitize_text_field( $topic['title'] ?? '' ); $icon = sanitize_text_field( $topic['icon'] ?? '' );
			$lines = preg_split( '/\r\n|\r|\n/', (string) ( $topic['phrases'] ?? '' ) ); $phrases = array();
			foreach ( $lines as $line ) { $line = sanitize_text_field( $line ); if ( $line !== '' ) { $phrases[] = $line; } }
			if ( $key && $title && $phrases ) { $clean[ $key ] = array( 'title' => $title, 'icon' => $icon, 'phrases' => array_slice( $phrases, 0, 100 ) ); }
		}
		if ( ! isset( $_POST['topics'] ) ) { $clean = $this->topics(); }
		$new = isset( $_POST['new_topic'] ) && is_array( $_POST['new_topic'] ) ? wp_unslash( $_POST['new_topic'] ) : array();
		$new_key = sanitize_key( $new['key'] ?? '' ); $new_title = sanitize_text_field( $new['title'] ?? '' ); $new_icon = sanitize_text_field( $new['icon'] ?? '' );
		$new_lines = preg_split( '/\\r\\n|\\r|\\n/', (string) ( $new['phrases'] ?? '' ) ); $new_phrases = array();
		foreach ( $new_lines as $line ) { $line = sanitize_text_field( $line ); if ( $line !== '' ) { $new_phrases[] = $line; } }
		if ( $new_key && $new_title && $new_phrases && ! isset( $clean[ $new_key ] ) ) { $clean[ $new_key ] = array( 'title' => $new_title, 'icon' => $new_icon, 'phrases' => array_slice( $new_phrases, 0, 100 ) ); }
		if ( $clean ) { update_option( 'ua_reels_trainer_topics', $clean, false ); }
		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=' . self::SLUG ) ) ); exit;
	}
	private function frontend_ad() {
		$r = wp_safe_remote_get( 'https://uaserver.pp.ua/wp-json/uapm/v1/ad/ua-reels-trainer-clients', array( 'timeout' => 4, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) { return; }
		$a = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $a['active'] ) || empty( $a['html'] ) ) { return; }
		echo '<div class="uart-ad-slot">' . wp_kses_post( $a['html'] ) . '</div>';
	}
	public function admin_ad() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || ! function_exists( 'get_current_screen' ) ) { return; }
		$s = get_current_screen(); if ( ! $s || false === strpos( (string) $s->id, self::SLUG ) ) { return; }
		$r = wp_safe_remote_get( 'https://uaserver.pp.ua/wp-json/uapm/v1/ad/ua-reels-trainer', array( 'timeout' => 6, 'headers' => array( 'Accept' => 'application/json', 'User-Agent' => 'UA-Reels-Trainer/' . UA_REELS_TRAINER_VERSION ) ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) { return; }
		$a = json_decode( wp_remote_retrieve_body( $r ), true ); if ( empty( $a['active'] ) || empty( $a['html'] ) ) { return; }
		echo '<div style="margin:18px 20px 24px 0;padding:14px;background:#fff;border:1px solid #dcdcde;border-radius:8px;text-align:center">' . wp_kses_post( $a['html'] ) . '</div>';
	}
	public function action_links( $links ) { array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Налаштування', 'ua-reels-trainer' ) . '</a>' ); return $links; }
	public function rest_routes() {
		register_rest_route( 'ua-reels-trainer/v1', '/client-access', array( 'methods' => 'POST', 'callback' => array( $this, 'sync_client_access' ), 'permission_callback' => function() { return current_user_can( 'manage_options' ); } ) );
	}
	public function sync_client_access( $request ) {
		$uid = absint( $request->get_param( 'user_id' ) ); if ( ! $uid || ! get_user_by( 'id', $uid ) ) { return new WP_Error( 'invalid_user', 'Unknown user', array( 'status' => 404 ) ); }
		$status = sanitize_key( $request->get_param( 'status' ) ); if ( ! in_array( $status, array( 'active', 'cancelled', 'expired' ), true ) ) { return new WP_Error( 'invalid_status', 'Invalid status', array( 'status' => 400 ) ); }
		update_user_meta( $uid, '_ua_reels_client_access', array( 'status' => $status, 'expires' => absint( $request->get_param( 'expires' ) ), 'lifetime' => (bool) $request->get_param( 'lifetime' ), 'updated' => time(), 'source' => 'uapm' ) );
		return rest_ensure_response( array( 'success' => true, 'user_id' => $uid, 'status' => $status ) );
	}
}
register_activation_hook( __FILE__, array( 'UA_Reels_Trainer', 'activate' ) );
UA_Reels_Trainer::instance();

final class UA_Reels_Trainer_Updater {
	const REPO = 'portallcomua/UA-Reels-Trainer';
	const CACHE = 'ua_reels_trainer_release';
	const PLUGIN = 'ua-reels-trainer/ua-reels-trainer.php';
	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'native_update' ), 10, 4 );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject' ) );
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'inject' ), 20 );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 );
		add_action( 'load-plugins.php', array( __CLASS__, 'refresh' ), 1 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_dir' ), 10, 4 );
	}
	private static function release() {
		$c = get_transient( self::CACHE ); if ( is_array( $c ) && ! empty( $c['tag_name'] ) ) { return $c; }
		$r = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest', array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'UA-Reels-Trainer-Updater' ) ) );
		$d = array(); if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) { $d = json_decode( wp_remote_retrieve_body( $r ), true ); }
		if ( empty( $d['tag_name'] ) ) { return array(); } set_transient( self::CACHE, $d, 15 * MINUTE_IN_SECONDS ); return $d;
	}
	private static function version( $r ) { return empty( $r['tag_name'] ) ? '' : ltrim( sanitize_text_field( $r['tag_name'] ), 'vV' ); }
	private static function package( $r ) {
		$n = ( defined( 'UA_REELS_TRAINER_EDITION' ) && 'pro' === UA_REELS_TRAINER_EDITION ) ? 'ua-reels-trainer-pro.zip' : 'ua-reels-trainer-free.zip';
		foreach ( (array) ( $r['assets'] ?? array() ) as $a ) { if ( strtolower( $a['name'] ?? '' ) === $n && ! empty( $a['browser_download_url'] ) ) { return esc_url_raw( $a['browser_download_url'] ); } } return '';
	}
	private static function update_object( $r ) {
		$v = self::version( $r ); $p = self::package( $r ); if ( ! $v || ! $p ) { return false; }
		return (object) array( 'id' => 'https://github.com/' . self::REPO, 'slug' => 'ua-reels-trainer', 'plugin' => self::PLUGIN, 'new_version' => $v, 'url' => $r['html_url'] ?? 'https://github.com/' . self::REPO . '/releases/latest', 'package' => $p, 'tested' => get_bloginfo( 'version' ) );
	}
	public static function native_update( $update, $data, $plugin, $locales = array() ) {
		$uri = $data['UpdateURI'] ?? $data['Update URI'] ?? ''; if ( ! $uri || false === strpos( $uri, 'github.com/' . self::REPO ) ) { return $update; }
		$r = self::release(); if ( ! version_compare( self::version( $r ), $data['Version'] ?? UA_REELS_TRAINER_VERSION, '>' ) ) { return $update; } return self::update_object( $r ) ?: $update;
	}
	public static function inject( $t ) {
		if ( ! is_object( $t ) ) { return $t; } $r = self::release();
		if ( ! version_compare( self::version( $r ), UA_REELS_TRAINER_VERSION, '>' ) ) { return $t; }
		$o = self::update_object( $r ); if ( $o ) { if ( ! isset( $t->response ) || ! is_array( $t->response ) ) { $t->response = array(); } $t->response[ self::PLUGIN ] = $o; } return $t;
	}
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || 'ua-reels-trainer' !== $args->slug ) { return $result; } $r = self::release(); if ( ! $r ) { return $result; }
		return (object) array( 'name' => 'UA Reels Trainer', 'slug' => 'ua-reels-trainer', 'version' => self::version( $r ), 'author' => '<a href="https://uaserver.pp.ua/">UAServer</a>', 'homepage' => 'https://github.com/' . self::REPO, 'download_link' => self::package( $r ), 'sections' => array( 'description' => 'English listening practice in a vertical Reels-style player.', 'changelog' => wp_kses_post( $r['body'] ?? '' ) ) );
	}
	public static function refresh() { if ( current_user_can( 'update_plugins' ) ) { delete_transient( self::CACHE ); if ( function_exists( 'wp_update_plugins' ) ) { wp_update_plugins(); } } }
	public static function fix_dir( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( empty( $hook_extra['plugin'] ) || self::PLUGIN !== $hook_extra['plugin'] ) { return $source; } $expected = trailingslashit( $remote_source ) . 'ua-reels-trainer/'; return is_dir( $expected ) ? $expected : $source;
	}
}

<?php
/**
 * Plugin Name: Ovalino OV Halte Importer
 * Description: Importeer CHB-, PassengerStopAssignment- en NeTEx-bestanden via upload of servermap en toon lijnen en bestemmingen per halte.
 * Version: 1.7.28
 * Author: Kevin van der Laan
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
	exit;
}

class OV_Halte_Importer {
	const VERSION = '1.7.28';
	const OPTION_IMPORT_INFO = 'ovhi_import_info';
	const OPTION_SERVER_IMPORT_JOB = 'ovhi_server_import_job';
	const SERVER_IMPORT_STEP_LOCK = 'ovhi_server_import_step_lock';
	const OPTION_LIVE_DELAY_SETTINGS = 'ovhi_live_delay_settings';
	const OPTION_LIVE_DELAY_LAST_SYNC = 'ovhi_live_delay_last_sync';
	const OPTION_TRAIN_COMPOSITION_SCHEMA_VERSION = 'ovhi_train_composition_schema_version';
	const TRAIN_COMPOSITION_SCHEMA_VERSION = '1';
	const OPTION_ROUTE_SHAPE_SCHEMA_VERSION = 'ovhi_route_shape_schema_version';
	const ROUTE_SHAPE_SCHEMA_VERSION = '1';
	const DELAY_RETENTION_SECONDS = 7200; // automatische cleanup voor realtime vertragingen (2 uur)
	const NONCE_ACTION = 'ovhi_upload_datasets';
	const NONCE_SERVER_IMPORT = 'ovhi_import_server_datasets';
	const NONCE_REALTIME_IMPORT = 'ovhi_realtime_import';
	const NONCE_SAVE_LIVE_SETTINGS = 'ovhi_save_live_delay_settings';
	const FRONTEND_STYLE = 'ovhi-frontend';
	const FRONTEND_SCRIPT = 'ovhi-frontend-script';
	const FALLBACK_COLOR = '#861121';
	private static $runtime_table_prefix = '';

	public static function init() {
		register_activation_hook(__FILE__, array(__CLASS__, 'activate'));
		add_action('admin_menu', array(__CLASS__, 'admin_menu'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_server_import_progress'));
		add_action('admin_post_ovhi_upload', array(__CLASS__, 'handle_upload'));
		add_action('admin_post_ovhi_server_import', array(__CLASS__, 'handle_server_import'));
		add_action('wp_ajax_ovhi_process_server_import_step', array(__CLASS__, 'ajax_process_server_import_step'));
		add_action('admin_post_ovhi_realtime_upload', array(__CLASS__, 'handle_realtime_upload'));
		add_action('admin_post_ovhi_save_live_settings', array(__CLASS__, 'handle_live_settings_save'));
		add_action('admin_post_ovhi_manual_sync', array(__CLASS__, 'handle_manual_sync'));
		add_action('admin_post_ovhi_test_ns_virtual_train', array(__CLASS__, 'handle_ns_virtual_train_test'));
		add_action('rest_api_init', array(__CLASS__, 'register_ns_virtual_train_image_route'));
		add_action('plugins_loaded', array(__CLASS__, 'maybe_upgrade_schema'));
		add_action('template_redirect', array(__CLASS__, 'maybe_sync_remote_realtime_delays'));
		add_action('ovhi_cron_sync_realtime_delays', array(__CLASS__, 'fetch_remote_realtime_delays'));
		add_action('init', array(__CLASS__, 'handle_async_sync_request'));
		add_filter('cron_schedules', array(__CLASS__, 'add_cron_intervals'));
		add_shortcode('ov_halte', array(__CLASS__, 'render_shortcode_safely'));
		add_action('admin_init', array(__CLASS__, 'maybe_cleanup_legacy_db_transients'));
	}

	public static function activate() {
		self::create_tables();
		self::migrate_tables();
		self::mark_train_composition_schema_current();
		self::mark_route_shape_schema_current();
	}

	public static function maybe_upgrade_schema() {
		$train_table = self::table('train_compositions');
		if (get_option(self::OPTION_TRAIN_COMPOSITION_SCHEMA_VERSION) !== self::TRAIN_COMPOSITION_SCHEMA_VERSION
			|| !self::table_exists($train_table)) {
			self::create_train_compositions_table();
			self::mark_train_composition_schema_current();
		}

		$route_shape_table = self::table('route_shapes');
		if (get_option(self::OPTION_ROUTE_SHAPE_SCHEMA_VERSION) !== self::ROUTE_SHAPE_SCHEMA_VERSION
			|| !self::table_exists($route_shape_table)) {
			self::create_route_shape_table();
			self::mark_route_shape_schema_current();
		}
	}

	private static function mark_train_composition_schema_current() {
		global $wpdb;
		$table = self::table('train_compositions');
		$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
		if ($table_exists !== $table) {
			error_log('OV Halte Importer: tabel voor treinsamenstellingen kon niet worden aangemaakt.');
			return;
		}

		update_option(self::OPTION_TRAIN_COMPOSITION_SCHEMA_VERSION, self::TRAIN_COMPOSITION_SCHEMA_VERSION, false);
	}

	private static function mark_route_shape_schema_current() {
		global $wpdb;
		$table = self::table('route_shapes');
		$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
		if ($table_exists !== $table) {
			error_log('OV Halte Importer: tabel voor routelijnen kon niet worden aangemaakt.');
			return;
		}

		update_option(self::OPTION_ROUTE_SHAPE_SCHEMA_VERSION, self::ROUTE_SHAPE_SCHEMA_VERSION, false);
	}

	private static function table($suffix) {
		return self::table_for_prefix($suffix, self::$runtime_table_prefix);
	}

	private static function table_for_prefix($suffix, $prefix = '') {
		global $wpdb;
		$prefix = sanitize_key((string) $prefix);
		$prefix = $prefix !== '' ? $prefix . '_' : '';
		return $wpdb->prefix . 'ovhi_' . $prefix . $suffix;
	}

	private static function set_runtime_table_prefix($prefix) {
		self::$runtime_table_prefix = sanitize_key((string) $prefix);
	}

	private static function clear_runtime_table_prefix() {
		self::$runtime_table_prefix = '';
	}

	private static function encode_import_blob(array $data) {
		$json = function_exists('wp_json_encode')
			? wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
			: json_encode($data);

		return is_string($json) ? $json : '[]';
	}

	private static function decode_import_blob($blob) {
		if (!is_string($blob) || trim($blob) === '') {
			return array();
		}

		$data = json_decode($blob, true);
		return is_array($data) ? $data : array();
	}

	/**
	 * Load cancel-normalization settings.
	 * Priority: WP option 'ovhi_cancel_normalization_settings' (array) -> JSON file next to plugin -> defaults
	 */
	private static function get_cancel_normalization_settings() {
		$defaults = array(
			'enabled' => true,
			'coverage_threshold' => 0.5,
			'merge_tolerance_seconds' => 120,
		);

		// Try WP option first (admin can set via settings page later)
		if (function_exists('get_option')) {
			$opt = get_option('ovhi_cancel_normalization_settings', null);
			if (!empty($opt) && is_array($opt)) {
				return array_merge($defaults, $opt);
			}
		}

		// Fallback: JSON file beside the plugin for environments without WP option access
		$config_file = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'ovhi_normalization_config.json';
		if (file_exists($config_file)) {
			$raw = @file_get_contents($config_file);
			if ($raw !== false) {
				$parsed = json_decode($raw, true);
				if (is_array($parsed)) {
					return array_merge($defaults, $parsed);
				}
			}
		}

		return $defaults;
	}

	private static function get_table_suffixes() {
		return array('stopplaces', 'quays', 'scheduled_stops', 'assignments', 'lines', 'stop_lines', 'stop_line_patterns', 'availability', 'journeys', 'stop_offsets', 'route_shapes', 'notices', 'notice_assignments');
	}

	private static function drop_tables_for_prefix($prefix) {
		global $wpdb;

		foreach (self::get_table_suffixes() as $suffix) {
			$table_name = self::table_for_prefix($suffix, $prefix);
			$wpdb->query('DROP TABLE IF EXISTS ' . $table_name);
		}
	}

	private static function table_exists($table_name) {
		global $wpdb;

		$like = method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($table_name) : addcslashes($table_name, '_%\\');
		$sql = $wpdb->prepare('SHOW TABLES LIKE %s', $like);

		return !empty($wpdb->get_var($sql));
	}

	private static function swap_tables_from_prefix($source_prefix) {
		global $wpdb;

		$source_prefix = sanitize_key((string) $source_prefix);
		if ($source_prefix === '') {
			throw new RuntimeException('Tijdelijke importprefix ontbreekt.');
		}

		$backup_prefix = 'backup_' . wp_generate_password(10, false, false);
		$rename_pairs = array();

		foreach (self::get_table_suffixes() as $suffix) {
			$source_table = self::table_for_prefix($suffix, $source_prefix);
			$live_table = self::table_for_prefix($suffix);

			if (!self::table_exists($source_table)) {
				throw new RuntimeException('Tijdelijke importtabel ontbreekt: ' . $suffix);
			}

			if (self::table_exists($live_table)) {
				$backup_table = self::table_for_prefix($suffix, $backup_prefix);
				$rename_pairs[] = $live_table . ' TO ' . $backup_table;
			}

			$rename_pairs[] = $source_table . ' TO ' . $live_table;
		}

		$result = $wpdb->query('RENAME TABLE ' . implode(', ', $rename_pairs));
		if ($result === false || $wpdb->last_error !== '') {
			throw new RuntimeException('Kon importtabellen niet omzetten: ' . $wpdb->last_error);
		}

		self::drop_tables_for_prefix($backup_prefix);
	}

	private static function cleanup_import_workspace($temp_dir = '', $stage_prefix = '') {
		self::clear_runtime_table_prefix();
		if ($stage_prefix !== '') {
			self::drop_tables_for_prefix($stage_prefix);
		}
		if ($temp_dir !== '' && is_dir($temp_dir)) {
			self::delete_directory($temp_dir);
		}
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$sql = array();

		$sql[] = "CREATE TABLE " . self::table('stopplaces') . " (
			stopplace_code varchar(50) NOT NULL,
			stopplace_name varchar(255) NOT NULL default '',
			town varchar(255) NOT NULL default '',
			latitude decimal(9, 6) NOT NULL default 0,
			longitude decimal(9, 6) NOT NULL default 0,
			PRIMARY KEY  (stopplace_code)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('quays') . " (
			quay_code varchar(50) NOT NULL,
			stopplace_code varchar(50) NOT NULL default '',
			quay_name varchar(255) NOT NULL default '',
			latitude decimal(9, 6) NOT NULL default 0,
			longitude decimal(9, 6) NOT NULL default 0,
			wheelchair_access varchar(20) NOT NULL default 'unknown',
			step_free_access varchar(20) NOT NULL default 'unknown',
			shelter tinyint(1) NOT NULL default 0,
			bicycle_parking tinyint(1) NOT NULL default 0,
			toilet_available tinyint(1) NOT NULL default 0,
			PRIMARY KEY  (quay_code),
			KEY stopplace_code (stopplace_code)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('scheduled_stops') . " (
			scheduled_stop_point_ref varchar(100) NOT NULL,
			user_stop_code varchar(50) NOT NULL default '',
			stop_name varchar(255) NOT NULL default '',
			stop_area_ref varchar(100) NOT NULL default '',
			PRIMARY KEY  (scheduled_stop_point_ref),
			KEY user_stop_code (user_stop_code)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('assignments') . " (
			scheduled_stop_point_ref varchar(100) NOT NULL,
			quay_code varchar(50) NOT NULL default '',
			PRIMARY KEY  (scheduled_stop_point_ref),
			KEY quay_code (quay_code)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('lines') . " (
			line_ref varchar(100) NOT NULL,
			public_code varchar(50) NOT NULL default '',
			line_name varchar(255) NOT NULL default '',
			colour varchar(7) NOT NULL default '',
			text_colour varchar(7) NOT NULL default '',
			transport_mode varchar(20) NOT NULL default 'bus',
			PRIMARY KEY  (line_ref),
			KEY public_code (public_code),
			KEY transport_mode (transport_mode)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('stop_lines') . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			quay_code varchar(50) NOT NULL default '',
			line_ref varchar(100) NOT NULL default '',
			direction_type varchar(20) NOT NULL default '',
			destination varchar(255) NOT NULL default '',
			PRIMARY KEY  (id),
			UNIQUE KEY quay_line_direction_destination (quay_code, line_ref, direction_type, destination),
			KEY quay_code (quay_code),
			KEY line_ref (line_ref)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('stop_line_patterns') . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			quay_code varchar(50) NOT NULL default '',
			line_ref varchar(100) NOT NULL default '',
			direction_type varchar(20) NOT NULL default '',
			destination_raw varchar(255) NOT NULL default '',
			destination_display varchar(255) NOT NULL default '',
			destination_hash char(32) NOT NULL default '',
			service_journey_pattern_ref varchar(100) NOT NULL default '',
			PRIMARY KEY  (id),
			UNIQUE KEY pattern_quay_destination (destination_hash, service_journey_pattern_ref, quay_code),
			KEY quay_line_direction (quay_code, line_ref, direction_type),
			KEY service_journey_pattern_ref (service_journey_pattern_ref)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('availability') . " (
			availability_ref varchar(100) NOT NULL,
			from_date date NOT NULL,
			to_date date NOT NULL,
			valid_day_bits longtext NOT NULL,
			PRIMARY KEY  (availability_ref),
			KEY date_range (from_date, to_date)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('journeys') . " (
			journey_signature varchar(64) NOT NULL,
			journey_ref varchar(120) NOT NULL default '',
			journey_number varchar(20) NOT NULL default '',
			service_journey_pattern_ref varchar(100) NOT NULL default '',
			time_demand_type_ref varchar(100) NOT NULL default '',
			availability_ref varchar(100) NOT NULL default '',
			availability_from_date date NOT NULL default '1970-01-01',
			departure_seconds int(11) NOT NULL default 0,
			PRIMARY KEY  (journey_signature),
			KEY journey_ref (journey_ref),
			KEY journey_number (journey_number),
			KEY pattern_time (service_journey_pattern_ref, time_demand_type_ref),
			KEY availability_ref (availability_ref),
			KEY availability_from_date (availability_from_date),
			KEY departure_seconds (departure_seconds)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('stop_offsets') . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			service_journey_pattern_ref varchar(100) NOT NULL default '',
			time_demand_type_ref varchar(100) NOT NULL default '',
			scheduled_stop_point_ref varchar(100) NOT NULL default '',
			line_ref varchar(100) NOT NULL default '',
			direction_type varchar(20) NOT NULL default '',
			offset_seconds int(11) NOT NULL default 0,
			stop_order int(11) NOT NULL default 0,
			for_boarding tinyint(1) NOT NULL default 1,
			for_alighting tinyint(1) NOT NULL default 1,
			PRIMARY KEY  (id),
			UNIQUE KEY pattern_time_stop (service_journey_pattern_ref, time_demand_type_ref, scheduled_stop_point_ref),
			KEY stop_line_direction (scheduled_stop_point_ref, line_ref, direction_type),
			KEY pattern_time (service_journey_pattern_ref, time_demand_type_ref),
			KEY line_ref_dir (line_ref, direction_type)
		) $charset;";

		$sql[] = self::route_shape_table_sql($charset);

		$sql[] = "CREATE TABLE " . self::table('realtime_delays') . " (
			journey_ref varchar(120) NOT NULL default '',
			stop_code varchar(100) NOT NULL default '',
			delay_seconds int(11) NOT NULL default 0,
			is_cancelled tinyint(1) NOT NULL default 0,
			expected_time datetime NULL default NULL,
			service_date varchar(10) NULL default NULL,
			change_type int(11) NOT NULL default 0,
			is_extra_train tinyint(1) NOT NULL default 0,
			arrival_cancelled tinyint(1) NULL default NULL,
			departure_cancelled tinyint(1) NULL default NULL,
			planned_platform varchar(8) NULL default NULL,
			actual_platform varchar(8) NULL default NULL,
			platform_changed tinyint(1) NOT NULL default 0,
			route_display varchar(1000) NOT NULL default '',
			updated_at datetime NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (journey_ref, stop_code),
			KEY stop_code (stop_code),
			KEY service_date (service_date)
		) $charset;";

		$sql[] = self::train_compositions_table_sql($charset);

		$sql[] = "CREATE TABLE " . self::table('notices') . " (
			notice_id varchar(100) NOT NULL,
			notice_text text NOT NULL,
			PRIMARY KEY  (notice_id)
		) $charset;";

		$sql[] = "CREATE TABLE " . self::table('notice_assignments') . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			notice_ref varchar(100) NOT NULL default '',
			noticed_object_ref varchar(120) NOT NULL default '',
			name_of_ref_class varchar(50) NOT NULL default '',
			PRIMARY KEY  (id),
			UNIQUE KEY notice_object (notice_ref, noticed_object_ref),
			KEY noticed_object_ref (noticed_object_ref)
		) $charset;";


		foreach ($sql as $statement) {
			dbDelta($statement);
		}
	}

	private static function create_route_shape_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(self::route_shape_table_sql($wpdb->get_charset_collate()));
	}

	private static function create_train_compositions_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(self::train_compositions_table_sql($wpdb->get_charset_collate()));
	}

	private static function route_shape_table_sql($charset) {
		return "CREATE TABLE " . self::table('route_shapes') . " (
			route_ref varchar(191) NOT NULL,
			line_ref varchar(100) NOT NULL default '',
			direction_type varchar(20) NOT NULL default '',
			transport_mode varchar(20) NOT NULL default 'bus',
			min_lat decimal(9, 6) NOT NULL default 0,
			max_lat decimal(9, 6) NOT NULL default 0,
			min_lon decimal(9, 6) NOT NULL default 0,
			max_lon decimal(9, 6) NOT NULL default 0,
			geometry_json longtext NOT NULL,
			PRIMARY KEY  (route_ref),
			KEY line_direction (line_ref, direction_type),
			KEY min_lat (min_lat),
			KEY min_lon (min_lon)
		) $charset;";
	}

	private static function train_compositions_table_sql($charset) {
		return "CREATE TABLE " . self::table('train_compositions') . " (
			service_date varchar(10) NOT NULL,
			train_number varchar(20) NOT NULL,
			station_code varchar(100) NOT NULL default '',
			composition_json text NOT NULL,
			updated_at datetime NOT NULL default CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (service_date, train_number, station_code),
			KEY board_lookup (service_date, station_code, train_number)
		) $charset;";
	}

	private static function migrate_tables() {
		global $wpdb;

		// Migrate stopplaces table
		$table_stopplaces = self::table('stopplaces');
		$columns = $wpdb->get_results("DESCRIBE $table_stopplaces");
		$column_names = wp_list_pluck($columns, 'Field');

		if (!in_array('latitude', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_stopplaces ADD COLUMN latitude decimal(9, 6) NOT NULL default 0 AFTER town");
		}
		if (!in_array('longitude', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_stopplaces ADD COLUMN longitude decimal(9, 6) NOT NULL default 0 AFTER latitude");
		}

		// Migrate quays table
		$table_quays = self::table('quays');
		$columns = $wpdb->get_results("DESCRIBE $table_quays");
		$column_names = wp_list_pluck($columns, 'Field');

		if (!in_array('latitude', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN latitude decimal(9, 6) NOT NULL default 0 AFTER quay_name");
		}
		if (!in_array('longitude', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN longitude decimal(9, 6) NOT NULL default 0 AFTER latitude");
		}
		if (!in_array('wheelchair_access', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN wheelchair_access varchar(20) NOT NULL default 'unknown' AFTER longitude");
		}
		if (!in_array('step_free_access', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN step_free_access varchar(20) NOT NULL default 'unknown' AFTER wheelchair_access");
		}
		if (!in_array('shelter', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN shelter tinyint(1) NOT NULL default 0 AFTER step_free_access");
		}
		if (!in_array('bicycle_parking', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN bicycle_parking tinyint(1) NOT NULL default 0 AFTER shelter");
		}
		if (!in_array('toilet_available', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table_quays ADD COLUMN toilet_available tinyint(1) NOT NULL default 0 AFTER bicycle_parking");
		}

		// Migrate stop_offsets table indexes
		$table_stop_offsets = self::table('stop_offsets');
		$indexes = $wpdb->get_results("SHOW INDEX FROM $table_stop_offsets");
		$index_names = wp_list_pluck($indexes, 'Key_name');
		if (!in_array('line_ref_dir', $index_names, true)) {
			$wpdb->query("ALTER TABLE $table_stop_offsets ADD INDEX line_ref_dir (line_ref, direction_type)");
		}

		// Migrate journeys table: add journey_number, gevuld uit het NeTEx
		// <PrivateCode type="JourneyNumber"> veld op ServiceJourney-niveau.
		// Dit vervangt het gokken naar het ritnummer op basis van de opbouw
		// van het lange journey_ref/id (wat alleen toevallig klopte voor
		// vervoerders wier ID-structuur op Qbuzz's exportformaat leek).
		$table_journeys = self::table('journeys');
		$journey_columns = $wpdb->get_results("DESCRIBE $table_journeys");
		$journey_column_names = wp_list_pluck($journey_columns, 'Field');
		if (!in_array('journey_number', $journey_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_journeys ADD COLUMN journey_number varchar(20) NOT NULL default '' AFTER journey_ref");
			$wpdb->query("ALTER TABLE $table_journeys ADD INDEX journey_number (journey_number)");
		}

		// Migrate lines table: add transport_mode, gevuld uit het NeTEx <TransportMode>
		// veld op Line-niveau (bv. "bus" of "water"). Dit maakt het mogelijk om
		// bus- en bootdiensten (bv. Ovalino Boot / WPD-veerdiensten) uit dezelfde
		// gedeelde dataset te filteren. Ontbreekt het veld in de bron (zoals bij
		// de meeste bestaande busexports), dan valt dit terug op 'bus' zodat het
		// bestaande gedrag van OV Lijn Dienstregeling ongewijzigd blijft.
		$table_lines = self::table('lines');
		$lines_columns = $wpdb->get_results("DESCRIBE $table_lines");
		$lines_column_names = wp_list_pluck($lines_columns, 'Field');
		if (!in_array('transport_mode', $lines_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_lines ADD COLUMN transport_mode varchar(20) NOT NULL default 'bus' AFTER text_colour");
			$wpdb->query("ALTER TABLE $table_lines ADD INDEX transport_mode (transport_mode)");
		}

		// Migrate realtime_delays table: live train events keep separate arrival
		// and departure cancellation states; WT=32 and WT=39 are not a whole-stop cancellation.
		$table_realtime = self::table('realtime_delays');
		$realtime_columns = $wpdb->get_results("DESCRIBE $table_realtime");
		$realtime_column_names = wp_list_pluck($realtime_columns, 'Field');
		if (!in_array('expected_time', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN expected_time datetime NULL default NULL AFTER is_cancelled");
		}
		if (!in_array('service_date', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN service_date varchar(10) NULL default NULL AFTER expected_time");
			$wpdb->query("ALTER TABLE $table_realtime ADD INDEX service_date (service_date)");
		}
		if (!in_array('change_type', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN change_type int(11) NOT NULL default 0 AFTER service_date");
		}
		if (!in_array('is_extra_train', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN is_extra_train tinyint(1) NOT NULL default 0 AFTER change_type");
		}
		if (!in_array('arrival_cancelled', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN arrival_cancelled tinyint(1) NULL default NULL AFTER is_extra_train");
		}
		if (!in_array('departure_cancelled', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN departure_cancelled tinyint(1) NULL default NULL AFTER arrival_cancelled");
		}
		if (!in_array('planned_platform', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN planned_platform varchar(8) NULL default NULL AFTER is_extra_train");
		}
		if (!in_array('actual_platform', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN actual_platform varchar(8) NULL default NULL AFTER planned_platform");
		}
		if (!in_array('platform_changed', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN platform_changed tinyint(1) NOT NULL default 0 AFTER actual_platform");
		}
		if (!in_array('route_display', $realtime_column_names, true)) {
			$wpdb->query("ALTER TABLE $table_realtime ADD COLUMN route_display varchar(1000) NOT NULL default '' AFTER platform_changed");
		}
	}

	public static function admin_menu() {
		// Registreer het hoofdmenu 'Ovalino' in de backend zijbalk
		add_menu_page(
			'Ovalino',
			'Ovalino',
			'manage_options',
			'ovalino-menu',
			array(__CLASS__, 'render_admin_page'),
			'dashicons-transport',
			30
		);

		// Voeg OV Halte Importer toe als eerste submenu pagina
		add_submenu_page(
			'ovalino-menu',
			'OV Halte Importer',
			'OV Halte Importer',
			'manage_options',
			'ov-halte-importer',
			array(__CLASS__, 'render_admin_page')
		);

		remove_submenu_page('ovalino-menu', 'ovalino-menu');
	}

	public static function enqueue_server_import_progress($hook_suffix) {
		if (!current_user_can('manage_options')) {
			return;
		}
		$job = get_option(self::OPTION_SERVER_IMPORT_JOB, array());
		if (!is_array($job) || !isset($job['status']) || $job['status'] !== 'running') {
			return;
		}

		$handle = 'ovhi-server-import-progress';
		wp_register_script($handle, false, array(), self::VERSION, true);
		wp_enqueue_script($handle);
		wp_add_inline_script($handle, "(function(){function start(){var panel=document.getElementById('ovhi-server-import-progress');if(!panel){return;}var message=panel.querySelector('.ovhi-server-import-message');var progress=panel.querySelector('.ovhi-server-import-progress');function step(){var body=new URLSearchParams({action:'ovhi_process_server_import_step',_ajax_nonce:panel.getAttribute('data-nonce')});fetch(panel.getAttribute('data-ajax-url'),{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:body.toString()}).then(function(response){return response.json().catch(function(){throw new Error('HTTP '+response.status);});}).then(function(payload){if(!payload.success){throw new Error(payload.data&&payload.data.message?payload.data.message:'De importstap is mislukt.');}var result=payload.data;if(message){message.textContent=result.message||'Importstap verwerkt...';}if(progress){progress.max=result.totalSteps||1;progress.value=result.completedSteps||0;}if(result.busy){window.setTimeout(step,result.retryAfter||3000);return;}if(result.status==='complete'){window.location.href=panel.getAttribute('data-complete-url');return;}window.setTimeout(step,200);}).catch(function(error){panel.classList.remove('notice-info');panel.classList.add('notice-error');if(message){message.textContent='De server heeft geen geldige respons gegeven. Herlaad deze pagina om de importstatus opnieuw op te vragen. ('+error.message+')';}});}step();}if(document.readyState==='loading'){document.addEventListener('DOMContentLoaded',start);}else{start();}})();");
	}

	public static function render_admin_page() {
		global $wpdb;

		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om deze pagina te bekijken.', 'ovhi'));
		}

		self::create_tables();
		self::migrate_tables();
		$info = get_option(self::OPTION_IMPORT_INFO, array());
		$debug_counts = self::get_debug_counts();
		$notice = isset($_GET['ovhi_notice']) ? sanitize_text_field(wp_unslash($_GET['ovhi_notice'])) : '';
		$message = isset($_GET['ovhi_message']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['ovhi_message']))) : '';
		$server_import_job = get_option(self::OPTION_SERVER_IMPORT_JOB, array());
		$server_import_running = is_array($server_import_job) && isset($server_import_job['status']) && $server_import_job['status'] === 'running';
		$logo_url = plugins_url('ovalinologo.png', __FILE__);
		$server_import_error = '';
		try {
			$server_import_files = self::get_server_import_files();
		} catch (RuntimeException $exception) {
			$server_import_files = array('chb' => array(), 'psa' => array(), 'netex' => array());
			$server_import_error = $exception->getMessage();
		}
		?>
		<div class="wrap">
			<div style="display:flex; align-items:center; gap: 20px; margin-bottom: 20px; margin-top: 10px;">
				<img src="<?php echo esc_url($logo_url); ?>" alt="Ovalino Logo" style="height: 50px; width: auto;" />
				<h1 style="margin:0;">OV Halte Importer</h1>
			</div>

			<?php if ($notice === 'success') : ?>
				<div class="notice notice-success"><p>Import voltooid. Oude datasets zijn volledig verwijderd en vervangen.</p></div>
			<?php elseif ($notice === 'server_import_started') : ?>
				<div class="notice notice-info"><p>De serverimport wordt nu in stappen uitgevoerd. Laat deze pagina open of kom later terug om de voortgang te bekijken.</p></div>
			<?php elseif ($notice === 'error') : ?>
				<div class="notice notice-error"><p><?php echo $message ? esc_html($message) : 'De import is mislukt. Controleer de bestanden en probeer opnieuw.'; ?></p></div>
			<?php elseif ($notice === 'live_settings_saved') : ?>
				<div class="notice notice-success"><p>Ovalino Live-instellingen opgeslagen.</p></div>
			<?php elseif ($notice === 'manual_sync_complete') : ?>
				<div class="notice notice-success"><p><?php echo esc_html($message); ?></p></div>
			<?php elseif ($notice === 'ns_api_test_success') : ?>
				<div class="notice notice-success"><p><?php echo esc_html($message); ?></p></div>
			<?php elseif ($notice === 'ns_api_test_warning') : ?>
				<div class="notice notice-warning"><p><?php echo esc_html($message); ?></p></div>
			<?php endif; ?>

			<p>Upload hier de drie benodigde bronbestanden. Bij elke nieuwe import worden oude datasetbestanden direct verwijderd.</p>
			<p>Het NeTEx-veld accepteert meerdere bestanden tegelijk.</p>

			<h2>Importeren vanaf de server (SFTP)</h2>
			<p>Plaats de bestanden via SFTP in <code><?php echo esc_html(self::server_import_dir()); ?></code>. De importer gebruikt precies één <code>ExportCHB*.xml</code> (eventueel <code>.gz</code>), één <code>PassengerStopAssignmentExportCHB*.xml</code> (eventueel <code>.gz</code>) en alle <code>NeTEx*.xml</code>-bestanden (eventueel <code>.gz</code>) in deze map. Verwijder oude bestanden voordat je een nieuwe set uploadt.</p>
			<?php if ($server_import_error !== '') : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html($server_import_error); ?></p></div>
			<?php else : ?>
				<p>
					Gevonden: ExportCHB <?php echo esc_html((string) count($server_import_files['chb'])); ?>,
					PassengerStopAssignment <?php echo esc_html((string) count($server_import_files['psa'])); ?>,
					NeTEx <?php echo esc_html((string) count($server_import_files['netex'])); ?>.
				</p>
				<?php if ($server_import_running) : ?>
					<div id="ovhi-server-import-progress"
						class="notice notice-info inline"
						data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
						data-nonce="<?php echo esc_attr(wp_create_nonce('ovhi_server_import_progress')); ?>"
						data-complete-url="<?php echo esc_url(add_query_arg(array('page' => 'ov-halte-importer', 'ovhi_notice' => 'success'), admin_url('admin.php'))); ?>">
						<p><strong>Serverimport bezig</strong></p>
						<p class="ovhi-server-import-message"><?php echo esc_html(isset($server_import_job['message']) ? $server_import_job['message'] : 'Import voorbereiden...'); ?></p>
						<progress class="ovhi-server-import-progress" max="<?php echo esc_attr((string) max(1, isset($server_import_job['total_steps']) ? (int) $server_import_job['total_steps'] : 1)); ?>" value="<?php echo esc_attr((string) (isset($server_import_job['completed_steps']) ? (int) $server_import_job['completed_steps'] : 0)); ?>"></progress>
					</div>
				<?php elseif (is_array($server_import_job) && isset($server_import_job['status']) && $server_import_job['status'] === 'error') : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html(isset($server_import_job['error']) ? $server_import_job['error'] : 'De serverimport is mislukt.'); ?></p></div>
				<?php endif; ?>
				<?php if (!empty($server_import_files['chb']) || !empty($server_import_files['psa']) || !empty($server_import_files['netex'])) : ?>
					<ul>
						<?php foreach (array_merge($server_import_files['chb'], $server_import_files['psa'], $server_import_files['netex']) as $server_file) : ?>
							<li><code><?php echo esc_html($server_file); ?></code></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<input type="hidden" name="action" value="ovhi_server_import" />
					<?php wp_nonce_field(self::NONCE_SERVER_IMPORT); ?>
					<?php submit_button(
						'Serverbestanden importeren',
						'secondary',
						'submit',
						false,
						count($server_import_files['chb']) !== 1 || count($server_import_files['psa']) !== 1 || empty($server_import_files['netex'])
							|| $server_import_running
							? 'disabled="disabled"'
							: ''
					); ?>
				</form>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="ovhi_upload" />
				<?php wp_nonce_field(self::NONCE_ACTION); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ovhi_chb_file">ExportCHB</label></th>
						<td><input type="file" id="ovhi_chb_file" name="ovhi_chb_file" accept=".xml,.gz,.xml.gz" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_psa_file">PassengerStopAssignmentExportCHB</label></th>
						<td><input type="file" id="ovhi_psa_file" name="ovhi_psa_file" accept=".xml,.gz,.xml.gz" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_netex_file">NeTEx</label></th>
						<td><input type="file" id="ovhi_netex_file" name="ovhi_netex_file[]" accept=".xml,.gz,.xml.gz" multiple required /></td>
					</tr>
				</table>
				<?php submit_button(
					'Datasets uploaden en importeren',
					'primary',
					'submit',
					true,
					$server_import_running ? 'disabled="disabled"' : ''
				); ?>
			</form>

			<?php if (!empty($info)) : ?>
				<h2>Laatste import</h2>
				<table class="widefat striped" style="max-width: 900px;">
					<tbody>
						<tr>
							<td><strong>Datum</strong></td>
							<td><?php echo !empty($info['imported_at']) ? esc_html($info['imported_at']) : '-'; ?></td>
						</tr>
						<tr>
							<td><strong>StopPlaces</strong></td>
							<td><?php echo isset($info['counts']['stopplaces']) ? esc_html((string) $info['counts']['stopplaces']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Quays</strong></td>
							<td><?php echo isset($info['counts']['quays']) ? esc_html((string) $info['counts']['quays']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Lijnen</strong></td>
							<td><?php echo isset($info['counts']['lines']) ? esc_html((string) $info['counts']['lines']) : '0'; ?></td>
						</tr>
						<tr>
							<td>&nbsp;&nbsp;<strong>waarvan bus</strong></td>
							<td><?php echo isset($info['counts']['bus_lines']) ? esc_html((string) $info['counts']['bus_lines']) : '0'; ?></td>
						</tr>
						<tr>
							<td>&nbsp;&nbsp;<strong>waarvan boot</strong> <span title="TransportMode = water">🚤</span></td>
							<td><?php echo isset($info['counts']['boat_lines']) ? esc_html((string) $info['counts']['boat_lines']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Halte-lijn combinaties</strong></td>
							<td><?php echo isset($info['counts']['stop_lines']) ? esc_html((string) $info['counts']['stop_lines']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Halte-lijn patronen</strong></td>
							<td><?php echo isset($info['counts']['stop_line_patterns']) ? esc_html((string) $info['counts']['stop_line_patterns']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Routelijnen</strong></td>
							<td><?php echo isset($info['counts']['route_shapes']) ? esc_html((string) $info['counts']['route_shapes']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Ritten</strong></td>
							<td><?php echo isset($info['counts']['journeys']) ? esc_html((string) $info['counts']['journeys']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Notices (Voetnoten)</strong></td>
							<td><?php echo isset($info['counts']['notices']) ? esc_html((string) $info['counts']['notices']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Notice-koppelingen</strong></td>
							<td><?php echo isset($info['counts']['notice_assignments']) ? esc_html((string) $info['counts']['notice_assignments']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Halte-tijd offsets</strong></td>
							<td><?php echo isset($info['counts']['stop_offsets']) ? esc_html((string) $info['counts']['stop_offsets']) : '0'; ?></td>
						</tr>
						<tr>
							<td><strong>Bestanden</strong></td>
							<td>
								<?php
								if (!empty($info['files']) && is_array($info['files'])) {
									echo esc_html(implode(', ', $info['files']));
								} else {
									echo '-';
								}
								?>
							</td>
						</tr>
					</tbody>
				</table>
			<?php endif; ?>

			<h2>Debug</h2>
			<table class="widefat striped" style="max-width: 900px;">
				<tbody>
					<tr>
						<td><strong>Assignments</strong></td>
						<td><?php echo esc_html((string) $debug_counts['assignments']); ?></td>
					</tr>
					<tr>
						<td><strong>Scheduled stops</strong></td>
						<td><?php echo esc_html((string) $debug_counts['scheduled_stops']); ?></td>
					</tr>
					<tr>
						<td><strong>Stop lines</strong></td>
						<td><?php echo esc_html((string) $debug_counts['stop_lines']); ?></td>
					</tr>
					<tr>
						<td><strong>Stop line patterns</strong></td>
						<td><?php echo esc_html((string) $debug_counts['stop_line_patterns']); ?></td>
					</tr>
					<tr>
						<td><strong>Availability</strong></td>
						<td><?php echo esc_html((string) $debug_counts['availability']); ?></td>
					</tr>
					<tr>
						<td><strong>Journeys</strong></td>
						<td><?php echo esc_html((string) $debug_counts['journeys']); ?></td>
					</tr>
					<tr>
						<td><strong>Notices</strong></td>
						<td><?php echo esc_html((string) $debug_counts['notices']); ?></td>
					</tr>
					<tr>
						<td><strong>Notice assignments</strong></td>
						<td><?php echo esc_html((string) $debug_counts['notice_assignments']); ?></td>
					</tr>
					<tr>
						<td><strong>Stop offsets</strong></td>
						<td><?php echo esc_html((string) $debug_counts['stop_offsets']); ?></td>
					</tr>
					<tr>
						<td><strong>Realtime vertragingen</strong></td>
						<td><?php echo esc_html((string) $debug_counts['realtime_delays']); ?></td>
					</tr>
				</tbody>
			</table>

			<h2>Realtime koppelingen</h2>
			<?php $live_settings = self::get_live_delay_settings(); ?>
			<p>Stel hier Ovalino Live in voor actuele vertragingen en NS Virtual Train voor treintype- en samenstellingsafbeeldingen. De NS-koppeling werkt alleen met een actieve Virtual Train API-sleutel.</p>
			<p><strong>Opmerking:</strong> realtime vertragingen ouder dan 1 uur worden automatisch uit de tabel verwijderd.</p>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="ovhi_save_live_settings" />
				<?php wp_nonce_field(self::NONCE_SAVE_LIVE_SETTINGS); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ovhi_live_enabled">Inschakelen</label></th>
						<td><input type="checkbox" id="ovhi_live_enabled" name="ovhi_live_enabled" value="1" <?php checked($live_settings['enabled'], true); ?> /> Activeer automatische synchronisatie met Ovalino Live</td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_live_endpoint">Ovalino Live endpoint</label></th>
						<td><input type="url" id="ovhi_live_endpoint" name="ovhi_live_endpoint" class="regular-text" value="<?php echo esc_attr($live_settings['endpoint']); ?>" placeholder="https://ovalino-live.example.com/api/delays" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_live_auth_token">Authenticatietoken</label></th>
						<td><input type="text" id="ovhi_live_auth_token" name="ovhi_live_auth_token" class="regular-text" value="<?php echo esc_attr($live_settings['auth_token']); ?>" placeholder="Optioneel" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_ns_virtual_train_api_key">NS API-sleutel (Virtual Train / SpoorKaart)</label></th>
						<td>
							<input type="password" id="ovhi_ns_virtual_train_api_key" name="ovhi_ns_virtual_train_api_key" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo !empty($live_settings['ns_virtual_train_api_key']) ? 'Al ingesteld; leeg laten om te behouden' : 'Ocp-Apim-Subscription-Key'; ?>" />
							<label style="display:block;margin-top:6px;"><input type="checkbox" name="ovhi_clear_ns_virtual_train_api_key" value="1" /> Verwijder opgeslagen sleutel</label>
							<p class="description">De sleutel wordt alleen server-side gebruikt voor treininfo, afbeeldingen en treinroutegeometrie op Ovalino Map; hij komt niet in de pagina of afbeeldings-URL terecht. SpoorKaart-routes vereisen toegang tot de NS SpoorKaart-API in het abonnement. <?php echo !empty($live_settings['ns_virtual_train_api_key']) ? 'Er staat momenteel een sleutel ingesteld.' : 'Na het opslaan en invullen kan de NS-treintekening worden opgehaald.'; ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_live_timeout_seconds">Timeout (seconden)</label></th>
						<td><input type="number" id="ovhi_live_timeout_seconds" name="ovhi_live_timeout_seconds" min="1" max="30" value="<?php echo esc_attr($live_settings['timeout_seconds']); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_live_poll_interval_seconds">Synchronisatie-interval</label></th>
						<td><input type="number" id="ovhi_live_poll_interval_seconds" name="ovhi_live_poll_interval_seconds" min="10" max="3600" value="<?php echo esc_attr($live_settings['poll_interval_seconds']); ?>" /> seconden</td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_infoplus_cancel_codes">InfoPlus annuleringscodes</label></th>
						<td>
							<input type="text" id="ovhi_infoplus_cancel_codes" name="ovhi_infoplus_cancel_codes" class="regular-text" value="<?php echo esc_attr(implode(', ', (array) $live_settings['infoplus_cancel_codes'])); ?>" />
						<p class="description">Komma-gescheiden lijst met codes voor een volledig vervallen stationstop. WT 32 (vervallen vertrek), WT 39 (vervallen aankomst), WT 34 (ritverkorting) en WT 30 (stopgedrag) worden apart verwerkt en gelden niet als een volledig vervallen stop.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Laatste synchronisatie</th>
						<td>
							<?php echo self::get_live_delay_last_sync() ? esc_html(date_i18n(get_option('date_format') . ' H:i:s', self::get_live_delay_last_sync())) : 'Nog niet gesynchroniseerd'; ?>
						</td>
					</tr>
				</table>
				<?php submit_button('Live instellingen opslaan'); ?>
			</form>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top: -10px; margin-bottom: 20px;">
				<input type="hidden" name="action" value="ovhi_manual_sync" />
				<?php wp_nonce_field('ovhi_manual_sync_action'); ?>
				<button type="submit" class="button button-secondary">Ovalino Live nu synchroniseren</button>
			</form>
			<h3>NS Virtual Train API testen</h3>
			<p>Sla eerst de NS API-sleutel hierboven op. Vul daarna een treinnummer, NS-stationcode (bijvoorbeeld <code>Gn</code>) en de geplande datum en tijd bij die halte in. De test gebruikt dezelfde aanvraag als de vertrektijdenweergave en controleert ook of een tekening wordt opgehaald.</p>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="ovhi_test_ns_virtual_train" />
				<?php wp_nonce_field('ovhi_test_ns_virtual_train_action'); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ovhi_test_train_number">Treinnummer</label></th>
						<td><input type="text" id="ovhi_test_train_number" name="ovhi_test_train_number" inputmode="numeric" pattern="[0-9]+" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_test_station_code">NS-stationcode</label></th>
						<td><input type="text" id="ovhi_test_station_code" name="ovhi_test_station_code" maxlength="12" placeholder="Gn" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ovhi_test_datetime">Geplande datum en tijd</label></th>
						<td><input type="datetime-local" id="ovhi_test_datetime" name="ovhi_test_datetime" value="<?php echo esc_attr(current_datetime()->format('Y-m-d\\TH:i')); ?>" required /></td>
					</tr>
				</table>
				<?php submit_button('NS Virtual Train nu testen', 'secondary'); ?>
			</form>

			<hr />

			<h2>Realtime vertragingen</h2>
			<p>Importeer actuele vertragingen en rituitval uit een JSON- of CSV-bestand in de volgende vorm: <code>[{"journey_ref":"...","stop_code":"...","delay_seconds":120,"is_cancelled":false}, ...]</code>.</p>
			<p>Gebruik deze upload wanneer een externe converter of module de NDOV-gegevens beschikbaar maakt als bruikbare ritvertragingen voor Ovalino.</p>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="ovhi_realtime_upload" />
				<?php wp_nonce_field(self::NONCE_REALTIME_IMPORT); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ovhi_realtime_file">Realtime vertragingen (JSON of CSV)</label></th>
						<td><input type="file" id="ovhi_realtime_file" name="ovhi_realtime_file" accept=".json,.csv" required /></td>
					</tr>
				</table>
				<?php submit_button('Realtime vertragingen importeren'); ?>
			</form>

			<?php if (!empty($debug_counts['realtime_delays'])) : ?>
				<p><strong>Realtime vertragingen opgeslagen:</strong> <?php echo esc_html((string) $debug_counts['realtime_delays']); ?></p>
			<?php endif; ?>

			<h2>Shortcode</h2>
			<p>Gebruik bijvoorbeeld:</p>
			<code>[ov_halte stopplace="NL:S:10006870"]</code>
			<p>Je kunt ook een specifieke haltepaal gebruiken:</p>
			<code>[ov_halte quay="NL:Q:10006870"]</code>
			<p>Of meerdere richtingcodes in één shortcode combineren:</p>
			<code>[ov_halte user_stops="10006870,10006880"]</code>
			<p>Combineer met een NS-stationscode (uit stations.dat, bijv. <code>gn</code> voor Groningen) om de komende zeven treinen te tonen:</p>
			<code>[ov_halte stopplace="NL:S:10006870" station="gn"]</code>
			<p>Optioneel kun je zelf een algemene vertreklink meegeven:</p>
			<code>[ov_halte stopplace="NL:S:10006870" departures_url="https://voorbeeld.nl/vertrektijden"]</code>
			<p>Optioneel: link naar de treindienstregeling (plugin OV Trein Dienstregeling):</p>
			<code>[ov_halte station="gn" train_schedule_url="https://voorbeeld.nl/treindienstregeling/"]</code>
			<p>Voor een havenhalte (bijv. Lauwersoog) worden veerdiensten automatisch herkend via TransportMode=water en apart getoond als "Eerstvolgende geplande boten", met een badge "Veer" en een link naar de Ovalino Boot-dienstregeling (plugin Ovalino Boot):</p>
			<code>[ov_halte stopplace="NL:S:10380001"]</code>
			<p>Optioneel: eigen basis-URL voor die link naar de veerdienstregeling (standaard <code>/veerdienstregeling/</code>):</p>
			<code>[ov_halte stopplace="NL:S:10380001" boat_schedule_url="https://voorbeeld.nl/veerdienstregeling/"]</code>
		</div>
		<?php
	}

	public static function handle_upload() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om dit uit te voeren.', 'ovhi'));
		}

		@set_time_limit(0);
		wp_raise_memory_limit('admin');

		check_admin_referer(self::NONCE_ACTION);
		$current_job = get_option(self::OPTION_SERVER_IMPORT_JOB, array());
		if (is_array($current_job) && isset($current_job['status']) && $current_job['status'] === 'running') {
			self::redirect_admin('error', 'Wacht tot de serverimport is afgerond voordat je een andere dataset importeert.');
		}

		$required_files = array(
			'ovhi_chb_file'   => 'chb',
			'ovhi_psa_file'   => 'psa',
			'ovhi_netex_file' => 'netex',
		);

		foreach ($required_files as $field => $label) {
			$uploaded_files = self::get_uploaded_files($field);
			if (empty($uploaded_files)) {
				self::redirect_admin('error', 'Bestand ontbreekt: ' . $label);
			}
			if ($label !== 'netex' && count($uploaded_files) > 1) {
				self::redirect_admin('error', 'Meerdere bestanden niet toegestaan voor ' . $label);
			}
		}

		$temp_dir = trailingslashit(self::dataset_dir()) . 'tmp-' . gmdate('YmdHis') . '-' . wp_generate_password(8, false, false);
		if (!wp_mkdir_p($temp_dir) && !is_dir($temp_dir)) {
			wp_die(esc_html__('Kon tijdelijke uploadmap niet aanmaken.', 'ovhi'));
		}
		$saved_files = array(
			'chb' => '',
			'psa' => '',
			'netex' => array(),
		);

		try {
			foreach ($required_files as $field => $label) {
				$uploaded_files = self::get_uploaded_files($field);
				if (empty($uploaded_files)) {
					throw new RuntimeException('Bestand ontbreekt: ' . $label);
				}
				if ($label !== 'netex' && count($uploaded_files) > 1) {
					throw new RuntimeException('Meerdere bestanden niet toegestaan voor ' . $label);
				}

				foreach ($uploaded_files as $index => $file) {
					$filename = sanitize_file_name($file['name']);
					if ($label === 'netex' && count($uploaded_files) > 1) {
						$filename = ($index + 1) . '-' . $filename;
					}
					$destination = trailingslashit($temp_dir) . $filename;

					if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
						throw new RuntimeException('Ongeldig uploadbestand: ' . $filename);
					}

					if (!move_uploaded_file($file['tmp_name'], $destination)) {
						throw new RuntimeException('Upload mislukt voor ' . $filename);
					}

					if ($label === 'netex') {
						$saved_files['netex'][] = $destination;
					} else {
						$saved_files[$label] = $destination;
					}
				}
			}

		} catch (Throwable $exception) {
			self::cleanup_import_workspace($temp_dir);
			self::redirect_admin('error', $exception->getMessage());
		}

		self::import_datasets($saved_files, $temp_dir);
	}

	public static function handle_server_import() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om dit uit te voeren.', 'ovhi'));
		}

		check_admin_referer(self::NONCE_SERVER_IMPORT);
		$current_job = get_option(self::OPTION_SERVER_IMPORT_JOB, array());
		if (is_array($current_job) && isset($current_job['status']) && $current_job['status'] === 'running') {
			self::redirect_admin('error', 'Er wordt al een serverimport uitgevoerd.');
		}

		try {
			$files = self::get_server_import_files();
			if (count($files['chb']) !== 1 || count($files['psa']) !== 1 || empty($files['netex'])) {
				throw new RuntimeException('Zet precies één ExportCHB-bestand, één PassengerStopAssignmentExportCHB-bestand en minimaal één NeTEx-bestand in de SFTP-map.');
			}

			$server_files = array(
				'chb' => $files['chb'][0],
				'psa' => $files['psa'][0],
				'netex' => array_values($files['netex']),
			);
			foreach (array_merge(array($server_files['chb'], $server_files['psa']), $server_files['netex']) as $filename) {
				self::get_server_import_file_path($filename);
			}

			$job = array(
				'job_id' => wp_generate_password(20, false, false),
				'status' => 'running',
				'phase' => 'prepare',
				'stage_prefix' => 'stage_' . wp_generate_password(10, false, false),
				'files' => $server_files,
				'netex_index' => 0,
				'completed_steps' => 0,
				'total_steps' => count($server_files['netex']) + 3,
				'counts' => array(
					'stopplaces' => 0,
					'quays' => 0,
					'lines' => 0,
					'bus_lines' => 0,
					'boat_lines' => 0,
					'stop_lines' => 0,
					'stop_line_patterns' => 0,
					'journeys' => 0,
					'stop_offsets' => 0,
					'route_shapes' => 0,
					'notices' => 0,
					'notice_assignments' => 0,
				),
				'message' => 'Import wordt voorbereid...',
				'started_at' => current_time('mysql'),
			);
			update_option(self::OPTION_SERVER_IMPORT_JOB, $job, false);
		} catch (RuntimeException $exception) {
			self::redirect_admin('error', $exception->getMessage());
		}

		wp_safe_redirect(add_query_arg(
			array(
				'page' => 'ov-halte-importer',
				'ovhi_notice' => 'server_import_started',
			),
			admin_url('admin.php')
		));
		exit;
	}

	public static function ajax_process_server_import_step() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => 'Je hebt geen rechten om dit uit te voeren.'), 403);
		}
		check_ajax_referer('ovhi_server_import_progress');

		$job = get_option(self::OPTION_SERVER_IMPORT_JOB, array());
		if (!is_array($job) || !isset($job['status'], $job['job_id'], $job['phase'], $job['stage_prefix'], $job['files'], $job['counts'])
			|| $job['status'] !== 'running') {
			wp_send_json_error(array('message' => 'Er is geen actieve serverimport gevonden.'), 400);
		}

		$lock = get_option(self::SERVER_IMPORT_STEP_LOCK, false);
		if (is_array($lock) && isset($lock['job_id'], $lock['locked_at'])
			&& $lock['job_id'] === $job['job_id'] && time() - (int) $lock['locked_at'] < 300) {
			wp_send_json_success(array(
				'status' => 'running',
				'busy' => true,
				'retryAfter' => 3000,
				'message' => isset($job['message']) ? $job['message'] : 'Een importstap wordt al verwerkt...',
			));
		}
		if ($lock !== false) {
			delete_option(self::SERVER_IMPORT_STEP_LOCK);
		}
		$lock_data = array(
			'job_id' => $job['job_id'],
			'locked_at' => time(),
		);
		if (!add_option(self::SERVER_IMPORT_STEP_LOCK, $lock_data, '', false)) {
			wp_send_json_success(array(
				'status' => 'running',
				'busy' => true,
				'retryAfter' => 3000,
				'message' => isset($job['message']) ? $job['message'] : 'Een importstap wordt al verwerkt...',
			));
		}

		$error_message = '';
		try {
			$response = self::run_server_import_step($job);
			update_option(self::OPTION_SERVER_IMPORT_JOB, $job, false);
		} catch (Throwable $exception) {
			self::cleanup_import_workspace('', isset($job['stage_prefix']) ? $job['stage_prefix'] : '');
			$job['status'] = 'error';
			$job['error'] = $exception->getMessage();
			$job['message'] = 'De serverimport is mislukt.';
			update_option(self::OPTION_SERVER_IMPORT_JOB, $job, false);
			$error_message = $exception->getMessage();
		}
		self::clear_runtime_table_prefix();
		delete_option(self::SERVER_IMPORT_STEP_LOCK);

		if ($error_message !== '') {
			wp_send_json_error(array('message' => $error_message), 500);
		}
		wp_send_json_success($response);
	}

	private static function run_server_import_step(array &$job) {
		@set_time_limit(0);
		wp_raise_memory_limit('admin');
		self::set_runtime_table_prefix($job['stage_prefix']);

		if ($job['phase'] === 'prepare') {
			self::drop_tables_for_prefix($job['stage_prefix']);
			self::create_tables();
			self::import_psa(self::get_server_import_file_path($job['files']['psa']));
			$job['phase'] = 'netex';
			$job['completed_steps'] = 1;
			$job['message'] = 'PassengerStopAssignment verwerkt; NeTEx-import start...';
		} elseif ($job['phase'] === 'netex') {
			$index = (int) $job['netex_index'];
			$filename = isset($job['files']['netex'][$index]) ? $job['files']['netex'][$index] : '';
			if ($filename === '') {
				throw new RuntimeException('De volgende NeTEx-bestandsnaam ontbreekt in de importstatus.');
			}
			$file_counts = self::import_netex_file(self::get_server_import_file_path($filename), 'f' . $index . '_');
			foreach (array('lines', 'bus_lines', 'boat_lines', 'stop_lines', 'stop_line_patterns', 'journeys', 'stop_offsets', 'route_shapes', 'notices', 'notice_assignments') as $key) {
				if (isset($file_counts[$key])) {
					$job['counts'][$key] += (int) $file_counts[$key];
				}
			}
			$job['netex_index'] = $index + 1;
			$job['completed_steps'] = 1 + $job['netex_index'];
			if ($job['netex_index'] >= count($job['files']['netex'])) {
				$job['phase'] = 'chb';
				$job['message'] = 'Alle NeTEx-bestanden verwerkt; haltebestanden worden verwerkt...';
			} else {
				$job['message'] = sprintf(
					'NeTEx-bestand %1$d van %2$d verwerkt: %3$s',
					$job['netex_index'],
					count($job['files']['netex']),
					wp_basename($filename)
				);
			}
		} elseif ($job['phase'] === 'chb') {
			$required_quays = self::get_assigned_quay_codes();
			$chb_counts = self::import_chb(self::get_server_import_file_path($job['files']['chb']), $required_quays);
			$job['counts'] = array_merge($job['counts'], $chb_counts);
			$job['phase'] = 'finalize';
			$job['completed_steps'] = 2 + count($job['files']['netex']);
			$job['message'] = 'Haltebestanden verwerkt; nieuwe dataset wordt afgerond...';
		} elseif ($job['phase'] === 'finalize') {
			$stage_stopplaces = self::table_for_prefix('stopplaces', $job['stage_prefix']);
			if (self::table_exists($stage_stopplaces)) {
				self::swap_tables_from_prefix($job['stage_prefix']);
			} elseif (!self::table_exists(self::table_for_prefix('stopplaces'))) {
				throw new RuntimeException('De tijdelijke importtabellen ontbreken bij het afronden.');
			}
			self::clear_runtime_table_prefix();
			update_option(
				self::OPTION_IMPORT_INFO,
				array(
					'imported_at' => current_time('mysql'),
					'files' => array_merge(
						array($job['files']['chb'], $job['files']['psa']),
						$job['files']['netex']
					),
					'counts' => $job['counts'],
				),
				false
			);
			$job['status'] = 'complete';
			$job['completed_steps'] = $job['total_steps'];
			$job['message'] = 'Import voltooid.';
		} else {
			throw new RuntimeException('Onbekende fase in de serverimport.');
		}

		return array(
			'status' => $job['status'],
			'completedSteps' => (int) $job['completed_steps'],
			'totalSteps' => (int) $job['total_steps'],
			'message' => $job['message'],
		);
	}

	private static function get_server_import_file_path($filename) {
		$directory = realpath(self::server_import_dir());
		$path = $directory ? realpath(trailingslashit($directory) . wp_basename($filename)) : false;
		$directory_prefix = $directory ? rtrim(str_replace('\\', '/', $directory), '/') . '/' : '';
		$normalized_path = $path ? str_replace('\\', '/', $path) : '';
		if (!$directory || !$path || strpos($normalized_path, $directory_prefix) !== 0 || !is_file($path) || !is_readable($path)) {
			throw new RuntimeException('Serverbestand is niet leesbaar: ' . wp_basename($filename));
		}
		return $path;
	}

	private static function import_datasets(array $saved_files, $temp_dir = '') {
		$stage_prefix = 'stage_' . wp_generate_password(10, false, false);
		try {
			self::set_runtime_table_prefix($stage_prefix);
			self::drop_tables_for_prefix($stage_prefix);
			self::create_tables();

			$counts = array(
				'stopplaces' => 0,
				'quays' => 0,
				'lines' => 0,
				'bus_lines' => 0,
				'boat_lines' => 0,
				'stop_lines' => 0,
				'stop_line_patterns' => 0,
				'journeys' => 0,
				'stop_offsets' => 0,
				'route_shapes' => 0,
			);

			self::import_psa($saved_files['psa']);
			$netex_counts = self::import_netex($saved_files['netex']);
			$required_quays = self::get_assigned_quay_codes();
			$counts = array_merge($counts, self::import_chb($saved_files['chb'], $required_quays));
			$counts['lines'] = $netex_counts['lines'];
			$counts['bus_lines'] = $netex_counts['bus_lines'];
			$counts['boat_lines'] = $netex_counts['boat_lines'];
			$counts['stop_lines'] = $netex_counts['stop_lines'];
			$counts['stop_line_patterns'] = $netex_counts['stop_line_patterns'];
			$counts['journeys'] = $netex_counts['journeys'];
			$counts['stop_offsets'] = $netex_counts['stop_offsets'];
			$counts['route_shapes'] = $netex_counts['route_shapes'];
			$counts['notices'] = $netex_counts['notices'];
			$counts['notice_assignments'] = $netex_counts['notice_assignments'];

			self::clear_runtime_table_prefix();
			self::swap_tables_from_prefix($stage_prefix);

			update_option(
				self::OPTION_IMPORT_INFO,
				array(
					'imported_at' => current_time('mysql'),
					'files'       => array_merge(
						array(wp_basename($saved_files['chb']), wp_basename($saved_files['psa'])),
						array_map('wp_basename', $saved_files['netex'])
					),
					'counts'      => $counts,
				),
				false
			);

			if ($temp_dir !== '' && is_dir($temp_dir)) {
				self::delete_directory($temp_dir);
			}
		} catch (Throwable $exception) {
			self::cleanup_import_workspace($temp_dir, $stage_prefix);
			self::redirect_admin('error', $exception->getMessage());
		}

		self::redirect_admin('success');
	}

	public static function handle_realtime_upload() {
		if (!current_user_can('manage_options')) {
		wp_die(esc_html__('Je hebt geen rechten om dit uit te voeren.', 'ovhi'));
		}

		check_admin_referer(self::NONCE_REALTIME_IMPORT);

		if (empty($_FILES['ovhi_realtime_file']) || empty($_FILES['ovhi_realtime_file']['tmp_name'])) {
		self::redirect_admin('error', 'Geen bestand geüpload voor realtime vertragingen.');
		}

		$file = $_FILES['ovhi_realtime_file'];
		if (!is_uploaded_file($file['tmp_name'])) {
		self::redirect_admin('error', 'Ongeldig uploadbestand voor realtime vertragingen.');
		}

		$path = $file['tmp_name'];
		$extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

		try {
		if ($extension === 'json') {
			$entries = self::parse_realtime_delay_json_file($path);
		} elseif ($extension === 'csv') {
			$entries = self::parse_realtime_delay_csv_file($path);
		} else {
			self::redirect_admin('error', 'Ondersteund bestandstype voor realtimevertragingen is alleen JSON of CSV.');
		}

		if (empty($entries)) {
			self::redirect_admin('error', 'Er zijn geen vertragingrecords gevonden in het bestand.');
		}

		$count = self::upsert_realtime_delay_entries($entries);
		self::redirect_admin('success', 'Realtime vertragingen geïmporteerd: ' . $count);
		} catch (Throwable $exception) {
		self::redirect_admin('error', $exception->getMessage());
		}
	}

	private static function parse_realtime_delay_json_file($path) {
		$content = file_get_contents($path);
		if ($content === false) {
		throw new RuntimeException('Kon realtimebestand niet lezen.');
		}

		$data = json_decode($content, true);
		if (!is_array($data)) {
		throw new RuntimeException('Ongeldig JSON-formaat voor realtimevertragingen.');
		}

		return self::parse_realtime_delay_entries(self::extract_realtime_items($data));
	}

	private static function extract_realtime_items(array $data) {
		if (empty($data)) {
		return array();
		}

		// Handle common envelope keys used by various APIs.
		$container_keys = array('data', 'results', 'entries', 'delays', 'items', 'records');
		foreach ($container_keys as $key) {
		if (isset($data[$key]) && is_array($data[$key])) {
			return self::extract_realtime_items($data[$key]);
		}
		}

		// If the current layer already contains an indexed collection of rows,
		// return it directly.
		if (array_values($data) === $data) {
			foreach ($data as $item) {
				if (is_array($item)) {
					return $data;
				}
			}
		}

		// If the current layer looks like a single realtime record object, return
		// it as a single-item array so it can still be parsed.
		$journey_fields = array('journey_ref', 'journeyRef', 'journey', 'journey_id', 'journeyId', 'trip_id', 'tripId', 'trip', 'tripRef', 'tripref', 'train_id', 'trainId', 'trainid', 'ritid', 'train_number', 'trainNumber', 'treinnummer');
		$stop_code_fields = array('stop_code', 'stopCode', 'stop', 'stop_id', 'stopId', 'station_code', 'stationCode', 'halte_code', 'haltecode', 'quay_code', 'quayCode', 'user_stop_code', 'userStopCode', 'stop_point_ref', 'stopPointRef', 'stopPointCode', 'stop_point_code', 'stopplace_code');
		if (self::get_realtime_field_value($data, $journey_fields) !== null && self::get_realtime_field_value($data, $stop_code_fields) !== null) {
			return array($data);
		}

		// Otherwise search deeper for the first array of records.
		foreach ($data as $value) {
		if (is_array($value)) {
			$items = self::extract_realtime_items($value);
			if (!empty($items)) {
				return $items;
			}
		}
		}

		return array();
	}

	private static function get_realtime_field_value($item, array $field_names) {
		$result = self::get_realtime_field_and_key($item, $field_names);
		return $result['value'];
	}

	private static function parse_expected_time_to_timestamp($expected_time) {
		$expected_time = trim((string) $expected_time);
		if ($expected_time === '') {
			return false;
		}

		$timezone = wp_timezone();
		if (!is_object($timezone)) {
			$timezone = new DateTimeZone('UTC');
		}

		try {
			if (preg_match('/(?:[zZ]|[+\-]\d{2}:?\d{2})$/', $expected_time)) {
				$dt = new DateTimeImmutable($expected_time);
			} else {
				$dt = new DateTimeImmutable($expected_time, $timezone);
			}
			return $dt->getTimestamp();
		} catch (Exception $e) {
			return false;
		}
	}

	private static function get_realtime_field_and_key($item, array $field_names) {
		$result = array('key' => null, 'value' => null);
		if (!is_array($item)) {
		return $result;
		}

		foreach ($field_names as $field_name) {
			if (array_key_exists($field_name, $item) && $item[$field_name] !== null && $item[$field_name] !== '') {
				return array('key' => $field_name, 'value' => $item[$field_name]);
			}
		}

		foreach ($item as $key => $value) {
			if (!is_string($key)) {
				continue;
			}
			foreach ($field_names as $field_name) {
				if (strcasecmp($key, $field_name) === 0 && $value !== null && $value !== '') {
					return array('key' => $key, 'value' => $value);
				}
			}
		}

		foreach ($item as $value) {
			if (is_array($value)) {
				$nested = self::get_realtime_field_and_key($value, $field_names);
				if ($nested['value'] !== null) {
					return $nested;
				}
			}
		}

		return $result;
	}

	private static function parse_realtime_delay_csv_file($path) {
		$handle = fopen($path, 'r');
		if ($handle === false) {
		throw new RuntimeException('Kon realtimebestand niet openen.');
		}

		$rows = array();
		$headers = array();
		while (($row = fgetcsv($handle)) !== false) {
		if (empty($headers)) {
			$headers = array_map('trim', $row);
			continue;
		}
		if (count($row) !== count($headers)) {
			continue;
		}
		$rows[] = array_combine($headers, $row);
		}
		fclose($handle);

		return self::parse_realtime_delay_entries($rows);
	}

	private static function parse_realtime_delay_entries(array $items) {
		$entries = array();
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$journey_ref = '';
			$stop_code = '';
			$delay_seconds = 0;
			$is_cancelled = false;

			$field_candidates = array(
				'journey_ref' => array('journey_ref', 'journeyRef', 'journey', 'journey_id', 'journeyId', 'trip_id', 'tripId', 'trip', 'tripRef', 'tripref', 'train_id', 'trainId', 'trainid', 'ritid', 'journeyNumber', 'journey_number', 'vehicleJourneyRef', 'serviceJourneyRef'),
				'stop_code' => array('stop_code', 'stopCode', 'stop', 'stop_id', 'stopId', 'station_code', 'stationCode', 'halte_code', 'haltecode', 'quay_code', 'quayCode', 'user_stop_code', 'userStopCode', 'stop_point_ref', 'stopPointRef', 'stopPointCode', 'stop_point_code', 'stopplace_code', 'userStopCode', 'station', 'stationCode'),
				'delay_seconds' => array('delay_seconds', 'delaySeconds', 'delay', 'delay_minutes', 'delayMinutes', 'delayInSeconds', 'delay_in_seconds', 'lateness', 'lateness_seconds', 'vertrekvertraging', 'vertrekVertraging', 'vertraging'),
				'is_cancelled' => array('is_cancelled', 'isCancelled', 'cancelled', 'canceled', 'isCanceled', 'cancellationStatus'),
			);

			$journey_ref_value = self::get_realtime_field_value($item, $field_candidates['journey_ref']);
			if ($journey_ref_value !== null && trim((string) $journey_ref_value) !== '') {
				$journey_ref = trim((string) $journey_ref_value);
			}
			$actual_train_number_value = self::get_realtime_field_value($item, array('train_number', 'trainNumber', 'treinnummer', 'TreinNummer'));
			$actual_train_number = $actual_train_number_value !== null ? trim((string) $actual_train_number_value) : '';
			if ($journey_ref === '' && $actual_train_number !== '') {
				$journey_ref = $actual_train_number;
			}

			$stop_code_value = self::get_realtime_field_value($item, $field_candidates['stop_code']);
			if ($stop_code_value !== null && trim((string) $stop_code_value) !== '') {
				$stop_code = trim((string) $stop_code_value);
			}

			$delay_field = self::get_realtime_field_and_key($item, $field_candidates['delay_seconds']);
			if ($delay_field['value'] !== null && trim((string) $delay_field['value']) !== '') {
				$delay_seconds = self::normalize_delay_value($delay_field['value']);
				if ($delay_field['key'] !== null && stripos($delay_field['key'], 'minute') !== false) {
					$delay_seconds = $delay_seconds * 60;
				}
			}

			$expected_time = '';
			$expected_time_fields = array(
				'expected_time',
				'expectedTime',
				'expectedDepartureTime',
				'expectedArrivalTime',
				'expected_departure_time',
				'expected_arrival_time',
				'expectedDepartureTimestamp',
				'expectedArrivalTimestamp',
				'plannedDepartureTime',
				'plannedArrivalTime',
				'planned_departure_time',
				'planned_arrival_time',
				'scheduledDepartureTime',
				'scheduledArrivalTime',
				'scheduled_departure_time',
				'scheduled_arrival_time',
				'actualDepartureTime',
				'actualArrivalTime',
				'realTimeDeparture',
				'realTimeArrival',
				'real_time',
				'targetDepartureTime',
				'targetArrivalTime',
				'target_departure_time',
				'target_arrival_time',
				'estimatedTime',
				'estimated_time',
				'expected',
				'time',
				'tijd',
			);
			$expected_value = self::get_realtime_field_value($item, $expected_time_fields);
			if ($expected_value !== null && trim((string) $expected_value) !== '') {
				$raw = trim((string) $expected_value);
				if (preg_match('/^\d{10}(?:\d{3})?$/', $raw)) {
					$timestamp = (int) $raw;
					if (strlen($raw) === 13) {
						$timestamp = (int) round($timestamp / 1000);
					}
					if ($timestamp > 0) {
						$expected_time = (new DateTimeImmutable('@' . $timestamp))->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
					}
				} else {
					$ts = self::parse_expected_time_to_timestamp($raw);
					if ($ts !== false && $ts > 0) {
						$expected_time = (new DateTimeImmutable('@' . $ts))->setTimezone(wp_timezone())->format('Y-m-d H:i:s');
					} elseif (preg_match('/^\d{2}:\d{2}(?::\d{2})?$/', $raw)) {
						$today = date('Y-m-d');
						$expected_time = $today . ' ' . $raw . (strlen($raw) === 5 ? ':00' : '');
					}
				}
			}

			$live_settings = self::get_live_delay_settings();
			$info_cancel_codes = array();
			if (isset($live_settings['infoplus_cancel_codes']) && is_array($live_settings['infoplus_cancel_codes'])) {
				foreach ($live_settings['infoplus_cancel_codes'] as $c) {
					if (is_numeric($c)) {
						$info_cancel_codes[] = (int) $c;
					}
				}
			}
			if (empty($info_cancel_codes)) {
				// 32 and 39 cancel one event at a station (departure or arrival).
				// 34 describes a shortened journey. None of these means that the
				// complete station call is cancelled.
				$info_cancel_codes = array(25, 44);
			}
			// Older installations saved the former defaults. These are event or
			// route change types, not whole-stop cancellation codes.
			$info_cancel_codes = array_values(array_diff($info_cancel_codes, array(30, 32, 34, 39)));

			$is_cancel_field = null;
			$cancellation_code = null;
			foreach ($field_candidates['is_cancelled'] as $field) {
				$cancel_value = self::get_realtime_field_value($item, array($field));
				if ($cancel_value !== null) {
					$raw_val = trim((string) $cancel_value);
					if ($raw_val !== '' && is_numeric($raw_val)) {
						$code = (int) $raw_val;
						if (in_array($field, array('is_cancelled', 'isCancelled', 'cancelled', 'canceled', 'isCanceled'), true)) {
							$is_cancelled = self::normalize_boolean_value($raw_val);
						} elseif (in_array($code, $info_cancel_codes, true)) {
							$is_cancelled = true;
							$cancellation_code = $code;
						} elseif (in_array($code, array(32, 39), true)) {
							$cancellation_code = $code;
						}
					} else {
						$is_cancelled = self::normalize_boolean_value($raw_val);
					}
					break;
				}
			}


			$service_date = '';
			$service_date_fields = array('service_date', 'serviceDate', 'treindatum', 'trein_datum', 'TreinDatum', 'operating_day', 'date');
			$service_date_value = self::get_realtime_field_value($item, $service_date_fields);
			if ($service_date_value !== null && trim((string) $service_date_value) !== '') {
				$s_raw = trim((string) $service_date_value);
				if (preg_match('/^\d{4}-\d{2}-\d{2}/', $s_raw, $m)) {
					$service_date = $m[0];
				}
			}
			if ($service_date === '' && $expected_time !== '') {
				try {
					$exp_dt = new DateTimeImmutable($expected_time, wp_timezone());
					if ((int) $exp_dt->format('G') < 5) {
						$exp_dt = $exp_dt->modify('-1 day');
					}
					$service_date = $exp_dt->format('Y-m-d');
				} catch (Exception $e) {}
			}
			if ($service_date === '') {
				$now_dt = new DateTimeImmutable('now', wp_timezone());
				if ((int) $now_dt->format('G') < 5) {
					$now_dt = $now_dt->modify('-1 day');
				}
				$service_date = $now_dt->format('Y-m-d');
			}

			$change_type = 0;
			$change_type_fields = array('change_type', 'changeType', 'wijziging_type', 'wijzigingType', 'WijzigingType', 'wijziging');
			$change_type_val = self::get_realtime_field_value($item, $change_type_fields);
			if ($change_type_val !== null && is_numeric(trim((string) $change_type_val))) {
				$change_type = (int) trim((string) $change_type_val);
			}

			// Keep arrival and departure cancellation separate. InfoPlus WT=32
			// means the departure is cancelled; WT=39 means the arrival is
			// cancelled. Treating either as a cancelled station call incorrectly
			// marks a train that still runs through that station as "Rijdt niet".
			$arrival_cancelled = null;
			$departure_cancelled = null;
			$arrival_cancelled_value = self::get_realtime_field_value($item, array('arrival_cancelled', 'arrivalCancelled', 'aankomst_vervallen', 'aankomstVervallen', 'arrivalCanceled'));
			if ($arrival_cancelled_value !== null) {
				$arrival_cancelled = self::normalize_boolean_value($arrival_cancelled_value) ? 1 : 0;
			}
			$departure_cancelled_value = self::get_realtime_field_value($item, array('departure_cancelled', 'departureCancelled', 'vertrek_vervallen', 'vertrekVervallen', 'departureCanceled'));
			if ($departure_cancelled_value !== null) {
				$departure_cancelled = self::normalize_boolean_value($departure_cancelled_value) ? 1 : 0;
			}
			if ($change_type === 32 && $departure_cancelled === null) {
				$departure_cancelled = 1;
			} elseif ($change_type === 39 && $arrival_cancelled === null) {
				$arrival_cancelled = 1;
			}
			if ($cancellation_code === 32 && $departure_cancelled === null) {
				$departure_cancelled = 1;
			} elseif ($cancellation_code === 39 && $arrival_cancelled === null) {
				$arrival_cancelled = 1;
			}
			if (in_array($change_type, array(32, 39), true) || in_array($cancellation_code, array(32, 39), true)) {
				// Explicit whole-call cancellation booleans still take precedence.
				$explicit_whole_call = false;
				foreach (array('is_cancelled', 'isCancelled', 'cancelled', 'canceled', 'isCanceled') as $boolean_field) {
					$value = self::get_realtime_field_value($item, array($boolean_field));
					if ($value !== null) {
						$explicit_whole_call = self::normalize_boolean_value($value);
						break;
					}
				}
				if (!$explicit_whole_call) {
					$is_cancelled = false;
				}
			}

			$is_extra_train = 0;
			$extra_train_fields = array('is_extra_train', 'isExtraTrain', 'extra_train', 'is_extra', 'isExtra');
			$extra_train_val = self::get_realtime_field_value($item, $extra_train_fields);
			$replacement_number_candidate = $actual_train_number !== '' ? $actual_train_number : $journey_ref;
			$replacement_number_parts = explode(':', $replacement_number_candidate);
			$replacement_number_candidate = trim((string) end($replacement_number_parts));
			$is_replacement_number = self::extract_base_train_number($replacement_number_candidate) !== null;
			$is_extra_train = (
				in_array($change_type, array(24, 31), true) ||
				($extra_train_val !== null && self::normalize_boolean_value($extra_train_val)) ||
				$is_replacement_number
			) ? 1 : 0;
			// DVS can keep the base RitId while carrying the actual replacement number separately.
			if ($is_replacement_number) {
				$journey_ref = $replacement_number_candidate;
			}

			$planned_platform = '';
			$planned_plat_fields = array('planned_platform', 'plannedPlatform', 'gepland_spoor', 'geplandSpoor', 'TreinVertrekSpoor');
			$p_val = self::get_realtime_field_value($item, $planned_plat_fields);
			if ($p_val !== null && trim((string) $p_val) !== '') {
				$planned_platform = substr(trim((string) $p_val), 0, 8);
			}

			$actual_platform = '';
			$actual_plat_fields = array('actual_platform', 'actualPlatform', 'actueel_spoor', 'actueelSpoor', 'platform', 'spoor', 'track');
			$a_val = self::get_realtime_field_value($item, $actual_plat_fields);
			if ($a_val !== null && trim((string) $a_val) !== '') {
				$actual_platform = substr(trim((string) $a_val), 0, 8);
			}

			$platform_changed = 0;
			$plat_changed_fields = array('platform_changed', 'platformChanged', 'spoorwijziging', 'is_spoorwijziging');
			$pc_val = self::get_realtime_field_value($item, $plat_changed_fields);
			if ($pc_val !== null) {
				$platform_changed = self::normalize_boolean_value($pc_val) ? 1 : 0;
			} elseif ($change_type === 20 || $change_type === 21) {
				$platform_changed = 1;
			} elseif ($change_type !== 23 && $actual_platform !== '' && $planned_platform !== '' && strtolower($actual_platform) !== strtolower($planned_platform)) {
				$platform_changed = 1;
			}

			if ($journey_ref !== '' && $stop_code !== '') {
				$alt_journey_refs = array($journey_ref);
				if (strpos($journey_ref, ':') !== false) {
					$parts = explode(':', $journey_ref);
					$last_part = end($parts);
					if ($last_part !== '' && $last_part !== $journey_ref) {
						$alt_journey_refs[] = $last_part;
					}
				}

				$alt_stop_codes = array($stop_code);
				if (preg_match('/^NL:Q:(\d+)$/i', $stop_code, $m)) {
					$alt_stop_codes[] = $m[1];
				} elseif (preg_match('/^\d+$/', $stop_code)) {
					$alt_stop_codes[] = 'NL:Q:' . $stop_code;
				}

				foreach ($alt_journey_refs as $j_ref) {
					foreach ($alt_stop_codes as $s_code) {
						$entries[] = array(
							'journey_ref'       => $j_ref,
							'stop_code'         => $s_code,
							'delay_seconds'     => $delay_seconds,
							'is_cancelled'      => $is_cancelled ? 1 : 0,
							'expected_time'     => $expected_time,
							'service_date'      => $service_date,
							'change_type'       => $change_type,
							'is_extra_train'    => $is_extra_train,
							'arrival_cancelled' => $arrival_cancelled,
							'departure_cancelled' => $departure_cancelled,
							'planned_platform'  => $planned_platform !== '' ? $planned_platform : null,
							'actual_platform'   => $actual_platform !== '' ? $actual_platform : null,
							'platform_changed'  => $platform_changed,
						);
					}
				}
			}
		}

		return $entries;
	}

	private static function normalize_delay_value($value) {
		if (is_numeric($value)) {
			return (int) round((float) $value);
		}

		if (is_string($value)) {
			$clean = trim(strtolower($value));
			if ($clean === '') {
				return 0;
			}

			if (preg_match('/^\d{1,2}:\d{2}(?::\d{2})?$/', $clean)) {
				return self::time_to_seconds($clean);
			}

			if (preg_match('/^pt(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $clean, $matches)) {
				$hours = isset($matches[1]) && $matches[1] !== '' ? (int) $matches[1] : 0;
				$minutes = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : 0;
				$seconds = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : 0;
				return $hours * HOUR_IN_SECONDS + $minutes * MINUTE_IN_SECONDS + $seconds;
			}

			$clean = trim(str_replace(array('+', 'min', 'minutes', 'mins'), '', $clean));
			if ($clean === '') {
				return 0;
			}
			return (int) round((float) $clean);
		}

		return 0;
	}

	private static function extract_base_train_number($train_num) {
		$train_num = trim((string) $train_num);
		if (strlen($train_num) === 6 && ctype_digit($train_num)) {
			$val = (int) $train_num;
			$rest = null;
			if (($val >= 100000 && $val <= 399999) || ($val >= 700000 && $val <= 749999)) {
				$rest = substr($train_num, 1);
			} elseif ($val >= 690000 && $val <= 699999) {
				$rest = substr($train_num, 2);
			}
			if ($rest !== null) {
				$base = ltrim($rest, '0');
				if ($base !== '') {
					return $base;
				}
			}
		}
		return null;
	}

	private static function normalize_boolean_value($value) {
		if (is_bool($value)) {
			return $value;
		}

		if (is_numeric($value)) {
			return ((int) $value) !== 0;
		}

		if (is_string($value)) {
			$value = strtolower(trim($value));
			if ($value === '') {
				return false;
			}

			$truthy_values = array('1', 'true', 'yes', 'y', 'ja', 'oui', 'cancelled', 'canceled', 'vervallen', 'geannuleerd', 'rijdetniet', 'deleted');
			return in_array($value, $truthy_values, true);
		}

		return false;
	}

	/**
	 * Detect cancellation tokens in free-form text without treating numeric
	 * values like "5" as boolean true. Useful for scanning arbitrary feed
	 * fields where numbers (delays) may otherwise be misinterpreted as
	 * cancellation flags.
	 */
	private static function detect_cancel_in_text($text) {
		if (!is_string($text) || trim($text) === '') {
			return false;
		}
		$value = strtolower(trim($text));
		$cancel_tokens = array('cancelled', 'canceled', 'vervallen', 'geannuleerd', 'rijdetniet', 'deleted');
		return in_array($value, $cancel_tokens, true);
	}

	private static function detect_cancel_in_text_recursive($item) {
		if (is_string($item)) {
			return self::detect_cancel_in_text($item);
		}
		if (!is_array($item)) {
			return false;
		}
		foreach ($item as $value) {
			if (self::detect_cancel_in_text_recursive($value)) {
				return true;
			}
		}
		return false;
	}

	private static function cleanup_expired_realtime_delay_entries() {
		global $wpdb;

		$table = self::table('realtime_delays');
		$result = $wpdb->query($wpdb->prepare(
			'DELETE FROM ' . $table . ' WHERE updated_at < DATE_SUB(NOW(), INTERVAL %d SECOND) OR (expected_time IS NOT NULL AND expected_time < DATE_SUB(NOW(), INTERVAL %d SECOND) AND is_cancelled = 0)',
			self::DELAY_RETENTION_SECONDS,
			self::DELAY_RETENTION_SECONDS
		));
		if ($result === false) {
			error_log('OVHI cleanup error: ' . $wpdb->last_error);
		}
	}

	private static function upsert_realtime_delay_entries(array $rows) {
		global $wpdb;

		if (empty($rows)) {
			self::cleanup_expired_realtime_delay_entries();
			return 0;
		}

		/*
		 * The live API identifies a journey by its public, short number (for
		 * example EBS:1025). NeTEx uses the full ServiceJourney id in the
		 * timetable. Store an additional record using that exact id so every
		 * frontend can keep using its normal, exact journey lookup.
		 */
		try {
			$rows = self::add_scheduled_journey_delay_entries($rows);
		} catch (Throwable $exception) {
			// A failed timetable lookup must never block the raw live API records.
			error_log('OVHI journey matching error: ' . $exception->getMessage());
		}
		$unique_rows = array();
		$now_ts = time();
		foreach ($rows as $row) {
			$journey_ref = isset($row['journey_ref']) ? trim((string) $row['journey_ref']) : '';
			$stop_code = isset($row['stop_code']) ? trim((string) $row['stop_code']) : '';
			$journey_ref = substr($journey_ref, 0, 120);
			$stop_code = substr($stop_code, 0, 100);
			if ($journey_ref === '' || $stop_code === '') {
				continue;
			}
			// Skip station stops that were already completed >1 hour ago (except cancellations).
			// This keeps ad-hoc extra stops available to OV Trein Dienstregeling for their full display window.
			if (!empty($row['expected_time']) && empty($row['is_cancelled'])) {
				$exp_ts = self::parse_expected_time_to_timestamp($row['expected_time']);
				if ($exp_ts !== false && ($now_ts - $exp_ts) > HOUR_IN_SECONDS) {
					continue;
				}
			}
			$row['journey_ref'] = $journey_ref;
			$row['stop_code'] = $stop_code;
			$key = $journey_ref . "\0" . $stop_code;
			$unique_rows[$key] = $row;
		}
		$rows = array_values($unique_rows);
		if (empty($rows)) {
			self::cleanup_expired_realtime_delay_entries();
			return 0;
		}

		// Suppress upstream cancellations: for each journey_ref try to determine
		// the stop-order from the timetable and clear is_cancelled on any
		// upstream stops that precede the earliest cancelled stop for that journey.
		$journey_indices = array();
		foreach ($rows as $i => $r) {
			$jr = isset($r['journey_ref']) ? $r['journey_ref'] : '';
			if ($jr === '') {
				continue;
			}
			if (!isset($journey_indices[$jr])) {
				$journey_indices[$jr] = array();
			}
			$journey_indices[$jr][] = $i;
		}

		foreach ($journey_indices as $journey_ref => $indices) {
			// Sla ritten zonder uitval direct over om duizenden onnodige queries te voorkomen
			$has_cancellation = false;
			foreach ($indices as $idx) {
				if (!empty($rows[$idx]['is_cancelled'])) {
					$has_cancellation = true;
					break;
				}
			}
			if (!$has_cancellation) {
				continue;
			}

			// Determine a reliable timetable mapping by trying candidate journey_refs
			// (including short variants) and selecting the pattern with the best
			// coverage of the stop_codes present in these rows. This avoids
			// trusting a poor match that would cause upstream cancellations to be
			// incorrectly cleared (or preserved).
			$so_table = self::table('stop_offsets');
			$st_table = self::table('scheduled_stops');
			$ass_table = self::table('assignments');

			// collect unique stop codes for these indices
			$unique_stop_codes = array();
			foreach ($indices as $idx) {
				$code = isset($rows[$idx]['stop_code']) ? (string) $rows[$idx]['stop_code'] : '';
				if ($code !== '') {
					$unique_stop_codes[$code] = true;
				}
			}
			$unique_stop_codes = array_keys($unique_stop_codes);
			if (empty($unique_stop_codes)) {
				continue;
			}

			// build candidate list: explicit variants plus the raw journey_ref
			$candidates = array_unique(array_merge(array($journey_ref), self::get_realtime_journey_ref_variants($journey_ref, false)));

			$best = null;
			$best_coverage = 0;
			$best_stop_rows = array();
			$best_pattern_ref = '';
			$best_time_ref = '';
			// Load normalization settings (feature-flag, thresholds) — can be configured via WP option or JSON file
			$norm_settings = self::get_cancel_normalization_settings();
			if (empty($norm_settings) || empty($norm_settings['enabled'])) {
				// normalization disabled globally
				continue;
			}
			$coverage_threshold_ratio = isset($norm_settings['coverage_threshold']) ? (float) $norm_settings['coverage_threshold'] : 0.5;
			$merge_tolerance_seconds = isset($norm_settings['merge_tolerance_seconds']) ? (int) $norm_settings['merge_tolerance_seconds'] : 120;

			foreach ($candidates as $cand) {
				if ($cand === '') {
					continue;
				}
				$journey_row = $wpdb->get_row($wpdb->prepare('SELECT service_journey_pattern_ref, time_demand_type_ref FROM ' . self::table('journeys') . ' WHERE journey_ref = %s LIMIT 1', $cand), ARRAY_A);
				if (empty($journey_row) || empty($journey_row['service_journey_pattern_ref']) || empty($journey_row['time_demand_type_ref'])) {
					continue;
				}
				$pattern_ref = $journey_row['service_journey_pattern_ref'];
				$time_ref = $journey_row['time_demand_type_ref'];

				$query = "SELECT so.stop_order, st.user_stop_code, ass.quay_code FROM {$so_table} so LEFT JOIN {$st_table} st ON st.scheduled_stop_point_ref = so.scheduled_stop_point_ref LEFT JOIN {$ass_table} ass ON ass.scheduled_stop_point_ref = so.scheduled_stop_point_ref WHERE so.service_journey_pattern_ref = %s AND so.time_demand_type_ref = %s";
				$stop_rows = $wpdb->get_results($wpdb->prepare($query, $pattern_ref, $time_ref), ARRAY_A);
				if (empty($stop_rows)) {
					continue;
				}

				// build temporary map and compute coverage
				$stop_order_map_tmp = array();
				foreach ($stop_rows as $sr) {
					$o = isset($sr['stop_order']) ? (int) $sr['stop_order'] : null;
					if ($o === null) continue;
					if (!empty($sr['user_stop_code'])) $stop_order_map_tmp[(string) $sr['user_stop_code']] = $o;
					if (!empty($sr['quay_code'])) {
						$stop_order_map_tmp[(string) $sr['quay_code']] = $o;
						if (preg_match('/^NL:Q:(\d+)$/i', $sr['quay_code'], $m)) {
							$stop_order_map_tmp[$m[1]] = $o;
						}
					}
				}

				$coverage = 0;
				foreach ($unique_stop_codes as $usc) {
					if (isset($stop_order_map_tmp[$usc])) $coverage++;
				}

				if ($coverage > $best_coverage) {
					$best_coverage = $coverage;
					$best = $cand;
					$best_stop_rows = $stop_rows;
					$best_pattern_ref = $pattern_ref;
					$best_time_ref = $time_ref;
				}
			}

			// require sufficient coverage before using this mapping
			if ($best === null || $best_coverage < 1 || ($best_coverage / max(1, count($unique_stop_codes))) < $coverage_threshold_ratio) {
				// No reliable mapping found — skip normalization for this journey_ref
				continue;
			}

			// Build stop_order_map from best_stop_rows
			$stop_order_map = array();
			foreach ($best_stop_rows as $sr) {
				$o = isset($sr['stop_order']) ? (int) $sr['stop_order'] : null;
				if ($o === null) continue;
				if (!empty($sr['user_stop_code'])) $stop_order_map[(string) $sr['user_stop_code']] = $o;
				if (!empty($sr['quay_code'])) {
					$stop_order_map[(string) $sr['quay_code']] = $o;
					if (preg_match('/^NL:Q:(\d+)$/i', $sr['quay_code'], $m)) {
						$stop_order_map[$m[1]] = $o;
					}
				}
			}
			// Audit log: chosen mapping for this journey
			error_log(sprintf('OVHI-NORM: journey_ref=%s chosen=%s coverage=%d/%d pattern_ref=%s time_ref=%s', $journey_ref, $best, $best_coverage, max(1, count($unique_stop_codes)), $best_pattern_ref, $best_time_ref));

			// Find earliest cancelled stop order for this journey where we have a mapping
			$earliest_cancel_order = null;
			foreach ($indices as $idx) {
				if (empty($rows[$idx]['is_cancelled'])) continue;
				$code = isset($rows[$idx]['stop_code']) ? (string) $rows[$idx]['stop_code'] : '';
				if ($code === '') continue;
				if (isset($stop_order_map[$code])) {
					$o = $stop_order_map[$code];
					if ($earliest_cancel_order === null || $o < $earliest_cancel_order) $earliest_cancel_order = $o;
				} else {
					if (preg_match('/^NL:Q:(\d+)$/i', $code, $m) && isset($stop_order_map[$m[1]])) {
						$o = $stop_order_map[$m[1]];
						if ($earliest_cancel_order === null || $o < $earliest_cancel_order) $earliest_cancel_order = $o;
					} elseif (preg_match('/^\d+$/', $code) && isset($stop_order_map['NL:Q:' . $code])) {
						$o = $stop_order_map['NL:Q:' . $code];
						if ($earliest_cancel_order === null || $o < $earliest_cancel_order) $earliest_cancel_order = $o;
					}
				}
			}

			if ($earliest_cancel_order === null) {
				continue;
			}

			// Clear is_cancelled for any upstream stop (stop_order < earliest_cancel_order)
			foreach ($indices as $idx) {
				$code = isset($rows[$idx]['stop_code']) ? (string) $rows[$idx]['stop_code'] : '';
				if ($code === '') continue;
				$mapped_order = null;
				if (isset($stop_order_map[$code])) {
					$mapped_order = $stop_order_map[$code];
				} elseif (preg_match('/^NL:Q:(\d+)$/i', $code, $m) && isset($stop_order_map[$m[1]])) {
					$mapped_order = $stop_order_map[$m[1]];
				} elseif (preg_match('/^\d+$/', $code) && isset($stop_order_map['NL:Q:' . $code])) {
					$mapped_order = $stop_order_map['NL:Q:' . $code];
				}
				if ($mapped_order !== null && $mapped_order < $earliest_cancel_order && !empty($rows[$idx]['is_cancelled'])) {
					$rows[$idx]['is_cancelled'] = 0;
					if (isset($rows[$idx]['arrival_cancelled'])) {
						$rows[$idx]['arrival_cancelled'] = 0;
					}
					if (isset($rows[$idx]['departure_cancelled'])) {
						$rows[$idx]['departure_cancelled'] = 0;
					}
				}
			}
		}

		$table = self::table('realtime_delays');
		$chunks = array_chunk($rows, 250);

		foreach ($chunks as $chunk) {
			$values = array();
			$queries = array();
			foreach ($chunk as $row) {
				// expected_time, service_date, planned_platform, actual_platform may be empty strings; use NULLIF in the VALUES list
				$queries[] = "(%s, %s, %d, %d, NULLIF(%s, ''), NULLIF(%s, ''), %d, %d, NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), %d, NOW())";
				$values[] = isset($row['journey_ref']) ? $row['journey_ref'] : '';
				$values[] = isset($row['stop_code']) ? $row['stop_code'] : '';
				$values[] = isset($row['delay_seconds']) ? (int) $row['delay_seconds'] : 0;
				$values[] = isset($row['is_cancelled']) ? (int) $row['is_cancelled'] : 0;
				$values[] = isset($row['expected_time']) ? $row['expected_time'] : '';
				$values[] = isset($row['service_date']) ? $row['service_date'] : '';
				$values[] = isset($row['change_type']) ? (int) $row['change_type'] : 0;
				$values[] = isset($row['is_extra_train']) ? (int) $row['is_extra_train'] : 0;
				$values[] = isset($row['arrival_cancelled']) && $row['arrival_cancelled'] !== null ? (string) (int) $row['arrival_cancelled'] : '';
				$values[] = isset($row['departure_cancelled']) && $row['departure_cancelled'] !== null ? (string) (int) $row['departure_cancelled'] : '';
				$values[] = isset($row['planned_platform']) && $row['planned_platform'] !== null ? $row['planned_platform'] : '';
				$values[] = isset($row['actual_platform']) && $row['actual_platform'] !== null ? $row['actual_platform'] : '';
				$values[] = isset($row['platform_changed']) ? (int) $row['platform_changed'] : 0;
			}

			$sql = 'INSERT INTO ' . $table . ' (journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, change_type, is_extra_train, arrival_cancelled, departure_cancelled, planned_platform, actual_platform, platform_changed, updated_at) VALUES ' . implode(', ', $queries) . ' ON DUPLICATE KEY UPDATE delay_seconds = VALUES(delay_seconds), is_cancelled = VALUES(is_cancelled), expected_time = VALUES(expected_time), service_date = VALUES(service_date), change_type = VALUES(change_type), is_extra_train = VALUES(is_extra_train), arrival_cancelled = VALUES(arrival_cancelled), departure_cancelled = VALUES(departure_cancelled), planned_platform = VALUES(planned_platform), actual_platform = VALUES(actual_platform), platform_changed = VALUES(platform_changed), updated_at = NOW()';
			$result = $wpdb->query($wpdb->prepare($sql, $values));

			if ($result === false) {
				throw new RuntimeException('Kon realtimevertragingen niet opslaan: ' . $wpdb->last_error);
			}
		}

		self::cleanup_expired_realtime_delay_entries();
		return count($rows);
	}

	/**
	 * Splitst een korte, live-API-achtige journey_ref (bv. "EBS:1025") in
	 * vervoerdercode + ritnummer. Ritnummers zijn alleen uniek per
	 * vervoerder+lijn, niet vervoerder-breed - vandaar dat we hier de
	 * vervoerdercode apart teruggeven, zodat de matching hieronder daarop
	 * kan filteren i.p.v. alle lijnen van alle vervoerders te doorzoeken.
	 *
	 * @return array{0:string,1:string} array($operator, $journey_number) - beide
	 *         kunnen leeg zijn als ze niet uit de ref zijn te halen.
	 */
	/**
	 * Splitst een realtime journey_ref in operator, line_planning_number en journey_number.
	 * Formaten:
	 * - "OPERATOR:LINE:JOURNEY" (bv. "EBS:4301:1025" of "QBUZZ:b510:401")
	 * - "OPERATOR:JOURNEY"      (bv. "EBS:1025" of "NS:1234")
	 * - "JOURNEY"               (bv. "1025")
	 *
	 * @return array{operator:string, line:string, journey_number:string}
	 */
	private static function split_realtime_journey_ref($journey_ref) {
		$journey_ref = trim((string) $journey_ref);
		if ($journey_ref === '') {
			return array('operator' => '', 'line' => '', 'journey_number' => '');
		}
		if (strpos($journey_ref, ':') === false) {
			return array('operator' => '', 'line' => '', 'journey_number' => $journey_ref);
		}
		$parts = explode(':', $journey_ref);
		if (count($parts) >= 3) {
			$operator = trim((string) $parts[0]);
			$line = trim((string) $parts[1]);
			$journey_number = trim((string) end($parts));
			return array('operator' => $operator, 'line' => $line, 'journey_number' => $journey_number);
		}
		$operator = trim((string) $parts[0]);
		$journey_number = trim((string) $parts[1]);
		return array('operator' => $operator, 'line' => '', 'journey_number' => $journey_number);
	}

	private static function split_realtime_operator_and_number($journey_ref) {
		$info = self::split_realtime_journey_ref($journey_ref);
		return array($info['operator'], $info['journey_number']);
	}

	private static function add_scheduled_journey_delay_entries(array $rows) {
		global $wpdb;

		$operators = array();
		$journey_numbers = array();
		$stop_codes = array();
		$rows_by_key = array();
		$skipped_no_operator = 0;

		foreach ($rows as $row) {
			$journey_ref = isset($row['journey_ref']) ? trim((string) $row['journey_ref']) : '';
			$stop_code = isset($row['stop_code']) ? trim((string) $row['stop_code']) : '';
			if ($journey_ref === '' || $stop_code === '') {
				continue;
			}

			$info = self::split_realtime_journey_ref($journey_ref);
			$operator = $info['operator'];
			$line = $info['line'];
			$journey_number = $info['journey_number'];

			if ($journey_number === '') {
				continue;
			}
			if ($operator === '' || $line === '') {
				// Zonder vervoerdercode of lijnnummer kunnen we niet veilig op lijn filteren
				// (ritnummers zijn niet vervoerder-breed uniek). We matchen UITSLUITEND op
				// de OPERATOR:LINE:JOURNEY variant - bewust NOOIT op een kaal ritnummer.
				$skipped_no_operator++;
				continue;
			}

			$j_num_norm = ctype_digit($journey_number) ? strval(intval($journey_number)) : $journey_number;
			$line_norm = ($line !== '' && ctype_digit($line)) ? strval(intval($line)) : $line;

			$operators[$operator] = true;
			$journey_numbers[$j_num_norm] = true;
			if ($journey_number !== $j_num_norm) {
				$journey_numbers[$journey_number] = true;
			}

			foreach (self::get_realtime_stop_code_variants($stop_code) as $variant) {
				$stop_codes[$variant] = true;
				$rows_by_key[$operator . "\0" . $line_norm . "\0" . $j_num_norm . "\0" . $variant] = $row;
				if ($line !== $line_norm || $journey_number !== $j_num_norm) {
					$rows_by_key[$operator . "\0" . $line . "\0" . $journey_number . "\0" . $variant] = $row;
				}
			}
		}

		if ($skipped_no_operator > 0) {
			error_log('OVHI: ' . $skipped_no_operator . ' live-vertraging(en) overgeslagen voor lijnmatching wegens ontbrekende vervoerdercode in journey_ref.');
		}

		if (empty($operators) || empty($journey_numbers) || empty($stop_codes)) {
			return $rows;
		}

		$operators = array_keys($operators);
		$journey_numbers = array_keys($journey_numbers);
		$stop_codes = array_keys($stop_codes);

		$max_journey_chunk_size = 50;
		$max_rows_per_query = 1500;
		$max_total_matches = 5000;

		$journey_chunks = array_chunk($journey_numbers, $max_journey_chunk_size);
		$operator_placeholders = implode(',', array_fill(0, count($operators), '%s'));

		$extra_rows = array();
		$total_matches = 0;

		foreach ($journey_chunks as $journey_chunk) {
			if ($total_matches >= $max_total_matches) {
				error_log('OVHI: matching-limiet van ' . $max_total_matches . ' bereikt, resterende combinaties overgeslagen om geheugenuitputting te voorkomen.');
				break;
			}

			$journey_placeholders = implode(',', array_fill(0, count($journey_chunk), '%s'));

			/*
			 * Matcht op het echte journey_number (uit het NeTEx
			 * <PrivateCode type="JourneyNumber">-veld op ServiceJourney-
			 * niveau - hetzelfde veld als "JourneyNumber" in de live
			 * KV78turbo-feed) EN op de vervoerdercode die als 2e segment
			 * in stop_offsets.line_ref staat (bv. "NL:EBS:Line:4509" ->
			 * "EBS"), evenals het LinePlanningNumber (laatste segment).
			 */
			$query = '
				SELECT DISTINCT
					j.journey_ref,
					st.user_stop_code,
					COALESCE(NULLIF(j.journey_number, \'\'), SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(j.journey_ref, CHAR(58), -1), CHAR(45), -2), CHAR(45), 1)) AS journey_number,
					SUBSTRING_INDEX(SUBSTRING_INDEX(so.line_ref, CHAR(58), 2), CHAR(58), -1) AS operator,
					SUBSTRING_INDEX(so.line_ref, CHAR(58), -1) AS line_planning_number
				FROM ' . self::table('journeys') . ' j
				INNER JOIN ' . self::table('stop_offsets') . ' so
					ON so.service_journey_pattern_ref = j.service_journey_pattern_ref
					AND so.time_demand_type_ref = j.time_demand_type_ref
				INNER JOIN ' . self::table('scheduled_stops') . ' st
					ON st.scheduled_stop_point_ref = so.scheduled_stop_point_ref
				WHERE COALESCE(NULLIF(j.journey_number, \'\'), SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(j.journey_ref, CHAR(58), -1), CHAR(45), -2), CHAR(45), 1)) IN (' . $journey_placeholders . ')
					AND SUBSTRING_INDEX(SUBSTRING_INDEX(so.line_ref, CHAR(58), 2), CHAR(58), -1) IN (' . $operator_placeholders . ')
				LIMIT ' . (int) $max_rows_per_query;

			$params = array_merge($journey_chunk, $operators);
			$matches = $wpdb->get_results($wpdb->prepare($query, $params), ARRAY_A);

			if ($matches === null) {
				error_log('OVHI matching-query mislukt: ' . $wpdb->last_error);
				continue;
			}

			foreach ($matches as $match) {
				$journey_number = isset($match['journey_number']) ? trim((string) $match['journey_number']) : '';
				$operator = isset($match['operator']) ? trim((string) $match['operator']) : '';
				$line_planning_number = isset($match['line_planning_number']) ? trim((string) $match['line_planning_number']) : '';
				$stop_code = isset($match['user_stop_code']) ? trim((string) $match['user_stop_code']) : '';
				if ($journey_number === '' || $operator === '' || $stop_code === '' || empty($match['journey_ref'])) {
					continue;
				}

				$j_num_norm = ctype_digit($journey_number) ? strval(intval($journey_number)) : $journey_number;
				$line_norm = ($line_planning_number !== '' && ctype_digit($line_planning_number)) ? strval(intval($line_planning_number)) : $line_planning_number;

				$k_exact = $operator . "\0" . $line_norm . "\0" . $j_num_norm . "\0" . $stop_code;
				$k_raw_line = $operator . "\0" . $line_planning_number . "\0" . $journey_number . "\0" . $stop_code;

				$source = null;
				if (isset($rows_by_key[$k_exact])) {
					$source = $rows_by_key[$k_exact];
				} elseif (isset($rows_by_key[$k_raw_line])) {
					$source = $rows_by_key[$k_raw_line];
				}

				if ($source === null) {
					continue;
				}

				$source['journey_ref'] = (string) $match['journey_ref'];
				$source['stop_code'] = $stop_code;
				$extra_rows[] = $source;

				// The map uses the quay code from the API, while the stop timetable
				// uses user_stop_code. Preserve both exact stop-code representations.
				foreach (self::get_realtime_stop_code_variants(isset($source['stop_code']) ? $source['stop_code'] : '') as $source_stop_code) {
					$source['stop_code'] = $source_stop_code;
					$extra_rows[] = $source;
				}

				$total_matches++;
			}
			unset($matches);
		}

		return array_merge($rows, $extra_rows);
	}

	private static function get_realtime_journey_number($journey_ref) {
		$journey_ref = trim((string) $journey_ref);
		if ($journey_ref === '') {
			return '';
		}

		$parts = explode(':', $journey_ref);
		return trim((string) end($parts));
	}

	/**
	 * Bepaalt vervoerder + LinePlanningNumber + ritnummer voor een dienstregeling-
	 * journey_ref, door de bijbehorende lijn op te zoeken via stop_offsets.line_ref.
	 *
	 * BELANGRIJK (gecorrigeerd n.a.v. controle tegen de EBS/Qbuzz NeTEx-bronbestanden):
	 * we vergelijken hier met het NeTEx-veld <PrivateCode type="LinePlanningNumber">
	 * van de Line (bv. "4247" voor EBS, "b510" voor Qbuzz) - NIET met <PublicCode>
	 * (bv. "247"/"510"). Dat zijn twee verschillende velden/waarden. LinePlanningNumber
	 * is exact hetzelfde veld (zelfde naam, zelfde bron) als "LinePlanningNumber" in de
	 * live KV78turbo-feed, en staat bovendien letterlijk als leidend segment in de
	 * ServiceJourney-id zelf (bv. "NL:EBS:ServiceJourney:4247-86873-17840682" en
	 * "NL:QBUZZ:ServiceJourney:b510-20-401-333935"). We halen het daarom simpelweg uit
	 * het laatste segment van line_ref ("NL:EBS:Line:4247" -> "4247"), zonder de lines-
	 * tabel erbij te hoeven halen.
	 *
	 * Ritnummers zijn alleen uniek per vervoerder+lijn, niet vervoerder-breed. Zonder
	 * deze context kan een realtime-vertraging/uitval van lijn A per ongeluk aan lijn B
	 * worden gekoppeld zodra beide hetzelfde ritnummer gebruiken en langs dezelfde
	 * (drukke) halte komen.
	 *
	 * @return array{operator:string,line_planning_number:string,journey_number:string,raw_line_planning_number:string,raw_journey_number:string}|null
	 */
	private static function get_realtime_journey_context($journey_ref) {
		static $cache = array();

		$journey_ref = trim((string) $journey_ref);
		if ($journey_ref === '') {
			return null;
		}
		if (array_key_exists($journey_ref, $cache)) {
			return $cache[$journey_ref];
		}

		global $wpdb;
		$query = '
			SELECT COALESCE(NULLIF(j.journey_number, \'\'), SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(j.journey_ref, CHAR(58), -1), CHAR(45), -2), CHAR(45), 1)) AS journey_number,
			       so.line_ref
			FROM ' . self::table('journeys') . ' j
			INNER JOIN ' . self::table('stop_offsets') . ' so
				ON so.service_journey_pattern_ref = j.service_journey_pattern_ref
				AND so.time_demand_type_ref = j.time_demand_type_ref
			WHERE j.journey_ref = %s AND so.line_ref != \'\'
			LIMIT 1';
		$row = $wpdb->get_row($wpdb->prepare($query, $journey_ref), ARRAY_A);

		$context = null;
		if (!empty($row) && !empty($row['journey_number']) && !empty($row['line_ref'])) {
			$line_parts = explode(':', (string) $row['line_ref']);
			$operator = isset($line_parts[1]) ? $line_parts[1] : '';
			$line_planning_number = trim((string) end($line_parts));
			$journey_number = trim((string) $row['journey_number']);
			if ($operator !== '' && $line_planning_number !== '') {
				$j_norm = ctype_digit($journey_number) ? strval(intval($journey_number)) : $journey_number;
				$l_norm = ctype_digit($line_planning_number) ? strval(intval($line_planning_number)) : $line_planning_number;
				$context = array(
					'operator' => $operator,
					'line_planning_number' => $l_norm,
					'journey_number' => $j_norm,
					'raw_line_planning_number' => $line_planning_number,
					'raw_journey_number' => $journey_number,
				);
			}
		}

		$cache[$journey_ref] = $context;
		return $context;
	}

	private static function get_realtime_journey_ref_variants($journey_ref, $include_prefixed_variant = true) {
		$journey_ref = trim((string) $journey_ref);
		if ($journey_ref === '') {
			return array();
		}

		// Lijn-gekwalificeerde sleutel: "<OPERATOR>:<LINEPLANNINGNUMBER>:<RITNUMMER>".
		// Voeg ook de 3-voorvoegselvariant toe binnen dezelfde lijncontext; match
		// nooit terug op een kaal, ambigu ritnummer.
		$context = self::get_realtime_journey_context($journey_ref);
		if ($context !== null) {
			$composite = $context['operator'] . ':' . $context['line_planning_number'] . ':' . $context['journey_number'];
			$variants = array($composite, $journey_ref);
			if ($include_prefixed_variant && ctype_digit($context['journey_number'])) {
				$variants[] = $context['operator'] . ':' . $context['line_planning_number'] . ':3' . $context['journey_number'];
			}
			if ($context['raw_line_planning_number'] !== $context['line_planning_number'] || $context['raw_journey_number'] !== $context['journey_number']) {
				$variants[] = $context['operator'] . ':' . $context['raw_line_planning_number'] . ':' . $context['raw_journey_number'];
				if ($include_prefixed_variant && ctype_digit($context['raw_journey_number'])) {
					$variants[] = $context['operator'] . ':' . $context['raw_line_planning_number'] . ':3' . $context['raw_journey_number'];
				}
			}
			return array_values(array_unique($variants));
		}

		// Geen lijncontext te bepalen: UITSLUITEND matchen op de letterlijke journey_ref zelf.
		// Uitdrukkelijk GEEN fallback naar een kaal ritnummer.
		return array($journey_ref);
	}

	private static function get_realtime_stop_code_variants($stop_code) {
		$stop_code = trim((string) $stop_code);
		if ($stop_code === '') {
			return array();
		}
		if (preg_match('/^NL:Q:(\d+)$/i', $stop_code, $matches)) {
			return array($stop_code, $matches[1]);
		}
		if (preg_match('/^\d+$/', $stop_code)) {
			return array($stop_code, 'NL:Q:' . $stop_code);
		}
		return array($stop_code);
	}
	private static function redirect_admin($notice, $message = '') {
		$url = add_query_arg(
		array(
			'page' => 'ov-halte-importer',
			'ovhi_notice' => $notice,
			'ovhi_message' => rawurlencode($message),
		),
		admin_url('admin.php')
		);
		wp_safe_redirect($url);
		exit;
	}

	private static function clear_tables() {
		global $wpdb;
		$tables = array('notice_assignments', 'notices', 'route_shapes', 'stop_offsets', 'journeys', 'availability', 'stop_line_patterns', 'stop_lines', 'lines', 'assignments', 'scheduled_stops', 'quays', 'stopplaces');
		foreach ($tables as $table) {
			$wpdb->query('DELETE FROM ' . self::table($table));
		}
	}

	private static function bulk_upsert($table_suffix, array $fields, array $rows, array $update_fields = array()) {
		global $wpdb;
		if (empty($rows)) {
			return;
		}

		$table = self::table($table_suffix);
		$chunks = array_chunk($rows, 250);
		$update_fields = !empty($update_fields) ? $update_fields : $fields;

		foreach ($chunks as $chunk) {
			$queries = array();
			$values = array();

			foreach ($chunk as $row) {
				$placeholders = array();
				foreach ($fields as $field) {
					$placeholders[] = '%s';
					$values[] = isset($row[$field]) ? $row[$field] : '';
				}
				$queries[] = '(' . implode(',', $placeholders) . ')';
			}

			$fields_sql = implode(',', array_map('sanitize_key', $fields));
			$queries_sql = implode(',', $queries);

			$updates = array();
			foreach ($update_fields as $field) {
				$sanitized = sanitize_key($field);
				$updates[] = "{$sanitized} = VALUES({$sanitized})";
			}
			$updates_sql = implode(',', $updates);

			$sql = "INSERT INTO {$table} ({$fields_sql}) VALUES {$queries_sql} ON DUPLICATE KEY UPDATE {$updates_sql}";
			$wpdb->query($wpdb->prepare($sql, $values));
		}
	}

	private static function flush_bulk_rows($table_suffix, array $fields, array &$rows, array $update_fields = array()) {
		if (empty($rows)) {
			return;
		}

		self::bulk_upsert($table_suffix, $fields, $rows, $update_fields);
		$rows = array();
	}

	private static function bulk_upsert_journeys(array $rows) {
		global $wpdb;
		if (empty($rows)) {
			return;
		}

		$table = self::table('journeys');
		$chunks = array_chunk($rows, 250);

		foreach ($chunks as $chunk) {
			$queries = array();
			$values = array();

			foreach ($chunk as $row) {
				$queries[] = '(%s,%s,%s,%s,%s,%s,%s,%s)';
				$values[] = isset($row['journey_ref']) ? $row['journey_ref'] : '';
				$values[] = isset($row['journey_number']) ? $row['journey_number'] : '';
				$values[] = isset($row['journey_signature']) ? $row['journey_signature'] : '';
				$values[] = isset($row['service_journey_pattern_ref']) ? $row['service_journey_pattern_ref'] : '';
				$values[] = isset($row['time_demand_type_ref']) ? $row['time_demand_type_ref'] : '';
				$values[] = isset($row['availability_ref']) ? $row['availability_ref'] : '';
				$values[] = isset($row['availability_from_date']) ? $row['availability_from_date'] : '1970-01-01';
				$values[] = isset($row['departure_seconds']) ? $row['departure_seconds'] : 0;
			}

			$sql = "
				INSERT INTO {$table}
					(journey_ref, journey_number, journey_signature, service_journey_pattern_ref, time_demand_type_ref, availability_ref, availability_from_date, departure_seconds)
				VALUES " . implode(',', $queries) . "
				ON DUPLICATE KEY UPDATE
					journey_ref = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(journey_ref), journey_ref),
					journey_number = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(journey_number), journey_number),
					journey_signature = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(journey_signature), journey_signature),
					service_journey_pattern_ref = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(service_journey_pattern_ref), service_journey_pattern_ref),
					time_demand_type_ref = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(time_demand_type_ref), time_demand_type_ref),
					availability_ref = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(availability_ref), availability_ref),
					availability_from_date = GREATEST(availability_from_date, VALUES(availability_from_date)),
					departure_seconds = IF(VALUES(availability_from_date) >= availability_from_date, VALUES(departure_seconds), departure_seconds)
			";

			$wpdb->query($wpdb->prepare($sql, $values));
		}
	}

	private static function bulk_upsert_availability(array $rows) {
		global $wpdb;
		if (empty($rows)) {
			return;
		}

		$table = self::table('availability');
		$chunks = array_chunk($rows, 250);

		foreach ($chunks as $chunk) {
			$queries = array();
			$values = array();

			foreach ($chunk as $row) {
				$queries[] = '(%s,%s,%s,%s)';
				$values[] = isset($row['availability_ref']) ? $row['availability_ref'] : '';
				$values[] = isset($row['from_date']) ? $row['from_date'] : '1970-01-01';
				$values[] = isset($row['to_date']) ? $row['to_date'] : '1970-01-01';
				$values[] = isset($row['valid_day_bits']) ? $row['valid_day_bits'] : '';
			}

			$sql = "
				INSERT INTO {$table}
					(availability_ref, from_date, to_date, valid_day_bits)
				VALUES " . implode(',', $queries) . "
				ON DUPLICATE KEY UPDATE
					from_date = IF(VALUES(from_date) >= from_date, VALUES(from_date), from_date),
					to_date = IF(VALUES(from_date) >= from_date, VALUES(to_date), to_date),
					valid_day_bits = IF(VALUES(from_date) >= from_date, VALUES(valid_day_bits), valid_day_bits)
			";

			$wpdb->query($wpdb->prepare($sql, $values));
		}
	}
	private static function server_import_dir() {
		return trailingslashit(self::dataset_dir()) . 'incoming';
	}

	private static function get_server_import_files() {
		$directory = self::server_import_dir();
		if (!is_dir($directory)) {
			throw new RuntimeException('De SFTP-importmap bestaat nog niet. Maak deze map aan: ' . $directory);
		}

		$filenames = scandir($directory);
		if ($filenames === false) {
			throw new RuntimeException('De SFTP-importmap kan niet worden gelezen: ' . $directory);
		}

		$files = array('chb' => array(), 'psa' => array(), 'netex' => array());
		foreach ($filenames as $filename) {
			if ($filename === '.' || $filename === '..') {
				continue;
			}

			$path = trailingslashit($directory) . $filename;
			if (is_link($path) || !is_file($path)) {
				continue;
			}

			if (preg_match('/^ExportCHB.*\\.xml(?:\\.gz)?$/i', $filename)) {
				$files['chb'][] = $filename;
			} elseif (preg_match('/^PassengerStopAssignmentExportCHB.*\\.xml(?:\\.gz)?$/i', $filename)) {
				$files['psa'][] = $filename;
			} elseif (preg_match('/^NeTEx.*\\.xml(?:\\.gz)?$/i', $filename)) {
				$files['netex'][] = $filename;
			}
		}

		return $files;
	}

	private static function dataset_dir() {
		$upload = wp_upload_dir();
		return trailingslashit($upload['basedir']) . 'ov-halte-importer';
	}

	private static function delete_directory($directory) {
		if (!is_dir($directory)) {
			return;
		}

		$items = array_diff(scandir($directory), array('.', '..'));
		foreach ($items as $item) {
			$path = $directory . DIRECTORY_SEPARATOR . $item;
			if (is_dir($path)) {
				self::delete_directory($path);
			} elseif (file_exists($path)) {
				unlink($path);
			}
		}
		rmdir($directory);
	}

	private static function xml_reader($file) {
		if (!class_exists('XMLReader')) {
			throw new Exception('XMLReader is niet beschikbaar op deze server.');
		}

		if (!file_exists($file)) {
			throw new Exception('Bestand niet gevonden: ' . wp_basename($file));
		}

		$uri = self::is_gzip($file) ? 'compress.zlib://' . $file : $file;
		$reader = new XMLReader();
		$flags = 0;
		if (!$reader->open($uri, null, $flags)) {
			throw new Exception('Kon XML-bestand niet openen: ' . wp_basename($file));
		}
		return $reader;
	}

	private static function is_gzip($file) {
		return strtolower(substr($file, -3)) === '.gz';
	}

	private static function import_chb($file, array $required_quays = array()) {
		$reader = self::xml_reader($file);
		$stopplace_count = 0;
		$quay_count = 0;

		$stopplace_rows = array();
		$quay_rows = array();

		while ($reader->read()) {
			// Hoofdletterongevoelige check op de localName vanwege eventuele 'ns1:' namespaces
			if ($reader->nodeType !== XMLReader::ELEMENT || strtolower($reader->localName) !== 'stopplace') {
				continue;
			}

			$stopplace = self::parse_chb_stopplace($reader);
			if (empty($stopplace['stopplace_code'])) {
				continue;
			}

			$stopplace_rows[] = array(
				'stopplace_code' => $stopplace['stopplace_code'],
				'stopplace_name' => $stopplace['stopplace_name'],
				'town' => $stopplace['town'],
				'latitude' => $stopplace['latitude'],
				'longitude' => $stopplace['longitude'],
			);
			$stopplace_count++;

			if (!empty($stopplace['quays'])) {
				foreach ($stopplace['quays'] as $quay) {
					if (empty($quay['quay_code'])) {
						continue;
					}

					$quay_rows[] = array(
						'quay_code' => $quay['quay_code'],
						'stopplace_code' => $stopplace['stopplace_code'],
						'quay_name' => $quay['quay_name'],
						'latitude' => $quay['latitude'],
						'longitude' => $quay['longitude'],
						'wheelchair_access' => $quay['wheelchair_access'],
						'step_free_access' => $quay['step_free_access'],
						'shelter' => $quay['shelter'],
						'bicycle_parking' => $quay['bicycle_parking'],
						'toilet_available' => $quay['toilet_available'],
					);
					$quay_count++;
				}
			}
		}

    $reader->close();
    
    // Opslaan in database via bulk upsert
    self::bulk_upsert('stopplaces', array('stopplace_code', 'stopplace_name', 'town', 'latitude', 'longitude'), $stopplace_rows);
    self::bulk_upsert('quays', array('quay_code', 'stopplace_code', 'quay_name', 'latitude', 'longitude', 'wheelchair_access', 'step_free_access', 'shelter', 'bicycle_parking', 'toilet_available'), $quay_rows);
    
    return array(
        'stopplaces' => $stopplace_count,
        'quays' => $quay_count,
    );
}

	private static function rd_to_wgs84($x, $y) {
		$x = (float) $x;
		$y = (float) $y;
		if ($x == 0.0 && $y == 0.0) {
			return array('lat' => 0.0, 'lon' => 0.0);
		}
		$dx = ($x - 155000) / 100000;
		$dy = ($y - 463000) / 100000;
		
		$lat = 52.15517 + (3235.65389 * $dy - 32.58297 * pow($dx, 2) - 0.24750 * pow($dy, 2) - 0.84978 * pow($dx, 2) * $dy - 0.06550 * pow($dy, 3)) / 3600;
		$lon = 5.387206 + (5260.52916 * $dx + 105.94684 * $dx * $dy + 2.45656 * $dx * pow($dy, 2) - 0.81885 * pow($dx, 3)) / 3600;
		
		return array(
			'lat' => round($lat, 6),
			'lon' => round($lon, 6),
		);
	}

	private static function parse_chb_stopplace(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'stopplace_code' => '',
			'stopplace_name' => '',
			'town' => '',
			'latitude' => 0.0,
			'longitude' => 0.0,
			'quays' => array(),
			'matched' => false,
		);
		$rd_x = 0.0;
		$rd_y = 0.0;

    while ($reader->read()) {
        $localName = strtolower($reader->localName);

        // Sluiting van de stopplace
        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $localName === 'stopplace') {
            break;
        }

        if ($reader->nodeType !== XMLReader::ELEMENT) {
            continue;
        }

        switch ($localName) {
            case 'stopplacecode':
                $data['stopplace_code'] = trim($reader->readString());
                break;
            case 'publicname':
                $data['stopplace_name'] = trim($reader->readString());
                break;
            case 'town':
                $data['town'] = trim($reader->readString());
                break;
            case 'latitude':
                $data['latitude'] = (float) trim($reader->readString());
                break;
            case 'longitude':
                $data['longitude'] = (float) trim($reader->readString());
                break;
            case 'rd-x':
                $rd_x = (float) trim($reader->readString());
                break;
            case 'rd-y':
                $rd_y = (float) trim($reader->readString());
                break;
            case 'quay':
                // Open sub-parser voor de quay
                $quay = self::parse_chb_quay($reader);
                if (!empty($quay['quay_code'])) {
                    $data['quays'][] = $quay;
                }
                break;
        }
    }

    if ($rd_x > 0.0 && $rd_y > 0.0 && $data['latitude'] == 0.0) {
        $wgs = self::rd_to_wgs84($rd_x, $rd_y);
        $data['latitude'] = $wgs['lat'];
        $data['longitude'] = $wgs['lon'];
    }

    return $data;
}

	private static function parse_chb_quay(XMLReader $reader) {
    $depth = $reader->depth;
    $data = array(
        'quay_code' => '',
        'quay_name' => '',
        'latitude' => 0.0,
        'longitude' => 0.0,
        'wheelchair_access' => 'unknown',
        'step_free_access' => 'unknown',
        'shelter' => 0,
        'bicycle_parking' => 0,
        'toilet_available' => 0,
    );
    $rd_x = 0.0;
    $rd_y = 0.0;

    while ($reader->read()) {
        $localName = strtolower($reader->localName);

        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $localName === 'quay') {
            break;
        }

        if ($reader->nodeType !== XMLReader::ELEMENT) {
            continue;
        }

        if ($localName === 'quaycode') {
            $data['quay_code'] = trim($reader->readString());
        } elseif ($localName === 'quayname') {
            $data['quay_name'] = trim($reader->readString());
        } elseif ($localName === 'latitude') {
            $data['latitude'] = (float) trim($reader->readString());
        } elseif ($localName === 'longitude') {
            $data['longitude'] = (float) trim($reader->readString());
        } elseif ($localName === 'rd-x') {
            $rd_x = (float) trim($reader->readString());
        } elseif ($localName === 'rd-y') {
            $rd_y = (float) trim($reader->readString());
        } elseif ($localName === 'wheelchairaccess') {
            $data['wheelchair_access'] = trim($reader->readString());
        } elseif ($localName === 'stepfreeaccess') {
            $data['step_free_access'] = trim($reader->readString());
        } elseif ($localName === 'shelter') {
            $data['shelter'] = self::normalize_boolean_value($reader->readString()) ? 1 : 0;
        } elseif ($localName === 'bicycleparking') {
            $data['bicycle_parking'] = self::normalize_boolean_value($reader->readString()) ? 1 : 0;
        } elseif (in_array($localName, array('toilet', 'toilets', 'toiletavailable', 'toiletfacility', 'publictoilet'), true)) {
            $data['toilet_available'] = self::normalize_boolean_value($reader->readString()) ? 1 : 0;
        }
    }

    if ($rd_x > 0.0 && $rd_y > 0.0 && $data['latitude'] == 0.0) {
        $wgs = self::rd_to_wgs84($rd_x, $rd_y);
        $data['latitude'] = $wgs['lat'];
        $data['longitude'] = $wgs['lon'];
    }

    return $data;
}

	private static function get_assigned_quay_codes() {
		global $wpdb;

		$rows = $wpdb->get_col('SELECT DISTINCT quay_code FROM ' . self::table('assignments') . " WHERE quay_code <> ''");
		if (empty($rows)) {
			return array();
		}

		return array_values(array_unique(array_filter($rows)));
	}

	private static function get_live_delay_settings() {
		$defaults = array(
			'enabled' => false,
			'endpoint' => '',
			'auth_token' => '',
			'timeout_seconds' => 3,
			'poll_interval_seconds' => 60,
			'ns_virtual_train_api_key' => '',
			// Default InfoPlus cancellation codes (integer array)
			'infoplus_cancel_codes' => array(25, 44),
		);

		$settings = get_option(self::OPTION_LIVE_DELAY_SETTINGS, array());
		if (!is_array($settings)) {
			$settings = array();
		}

		// Ensure infoplus_cancel_codes becomes an array if stored as CSV or string
		if (isset($settings['infoplus_cancel_codes']) && is_string($settings['infoplus_cancel_codes'])) {
			$raw = trim($settings['infoplus_cancel_codes']);
			if ($raw === '') {
				$settings['infoplus_cancel_codes'] = array();
			} else {
				$parts = preg_split('/[,;\s]+/', $raw);
				$nums = array();
				foreach ($parts as $p) {
					if (is_numeric($p)) $nums[] = (int) $p;
				}
				$settings['infoplus_cancel_codes'] = $nums;
			}
		}

		return wp_parse_args($settings, $defaults);
	}

	public static function add_cron_intervals($schedules) {
		if (!is_array($schedules)) {
			$schedules = array();
		}
		if (!isset($schedules['every_minute'])) {
			$schedules['every_minute'] = array(
				'interval' => 60,
				'display'  => 'Elke minuut',
			);
		}
		return $schedules;
	}

	public static function handle_async_sync_request() {
		if (isset($_GET['ovhi_async_sync']) && !empty($_GET['ovhi_async_sync'])) {
			$token = sanitize_text_field(wp_unslash($_GET['ovhi_async_sync']));
			if (!wp_verify_nonce($token, 'ovhi_async_sync_nonce')) {
				return;
			}
			if (function_exists('fastcgi_finish_request')) {
				fastcgi_finish_request();
			}
			self::fetch_remote_realtime_delays();
			exit;
		}
	}

	private static function save_live_delay_settings(array $settings) {
		$allowed = array(
			'enabled' => isset($settings['enabled']) ? boolval($settings['enabled']) : false,
			'endpoint' => isset($settings['endpoint']) ? trim($settings['endpoint']) : '',
			'auth_token' => isset($settings['auth_token']) ? trim($settings['auth_token']) : '',
			'timeout_seconds' => max(1, (int) $settings['timeout_seconds']),
			'poll_interval_seconds' => max(10, (int) $settings['poll_interval_seconds']),
			'ns_virtual_train_api_key' => '',
			// allow passing infoplus_cancel_codes either as array or CSV string
			'infoplus_cancel_codes' => isset($settings['infoplus_cancel_codes']) ? $settings['infoplus_cancel_codes'] : array(),
		);
		$current_settings = self::get_live_delay_settings();
		$allowed['ns_virtual_train_api_key'] = !empty($settings['ns_virtual_train_api_key'])
			? sanitize_text_field($settings['ns_virtual_train_api_key'])
			: (isset($current_settings['ns_virtual_train_api_key']) ? (string) $current_settings['ns_virtual_train_api_key'] : '');
		if (!empty($settings['clear_ns_virtual_train_api_key'])) {
			$allowed['ns_virtual_train_api_key'] = '';
		}

		// Normalize infoplus_cancel_codes to array of ints
		$codes = array();
		if (is_string($allowed['infoplus_cancel_codes'])) {
			$parts = preg_split('/[,;\s]+/', $allowed['infoplus_cancel_codes']);
			foreach ($parts as $p) {
				if (is_numeric($p)) $codes[] = (int) $p;
			}
		} elseif (is_array($allowed['infoplus_cancel_codes'])) {
			foreach ($allowed['infoplus_cancel_codes'] as $p) {
				if (is_numeric($p)) $codes[] = (int) $p;
			}
		}
		$allowed['infoplus_cancel_codes'] = array_values(array_unique($codes));

		update_option(self::OPTION_LIVE_DELAY_SETTINGS, $allowed, false);

		// Also write a JSON file next to the plugin so the daemon can read the same codes
		try {
			$plugin_dir = plugin_dir_path(__FILE__);
			$file = $plugin_dir . 'infoplus_cancel_codes.json';
			@file_put_contents($file, wp_json_encode($allowed['infoplus_cancel_codes']));
		} catch (Throwable $e) {
			// ignore file write errors but log for debugging
			error_log('OVHI: kon infoplus-codes niet naar bestand schrijven: ' . $e->getMessage());
		}

		if (function_exists('wp_clear_scheduled_hook')) {
			wp_clear_scheduled_hook('ovhi_cron_sync_realtime_delays');
			if ($allowed['enabled'] && !empty($allowed['endpoint'])) {
				if (!wp_next_scheduled('ovhi_cron_sync_realtime_delays')) {
					wp_schedule_event(time(), 'every_minute', 'ovhi_cron_sync_realtime_delays');
				}
			}
		}
	}

	private static function get_live_delay_last_sync() {
		return (int) get_option(self::OPTION_LIVE_DELAY_LAST_SYNC, 0);
	}

	private static function set_live_delay_last_sync($timestamp) {
		update_option(self::OPTION_LIVE_DELAY_LAST_SYNC, (int) $timestamp, false);
	}

	private static function should_fetch_live_delays($interval_seconds) {
		$last_sync = self::get_live_delay_last_sync();
		return (time() - $last_sync) >= max(10, (int) $interval_seconds);
	}


	public static function fetch_remote_realtime_delays() {
		$settings = self::get_live_delay_settings();
		if (empty($settings['enabled']) || empty($settings['endpoint'])) {
			return 0;
		}

		$args = array(
			'timeout' => max(5, (int) $settings['timeout_seconds']),
			'sslverify' => false, // Voorkomt SSL-handshake problemen tussen servers
			'headers' => array(
				'Accept' => 'application/json',
				'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
			),
		);

		if (!empty($settings['auth_token'])) {
			$args['headers']['Authorization'] = 'Bearer ' . $settings['auth_token'];
		}

		$endpoint_url = $settings['endpoint'];
		if (strpos($endpoint_url, 'active_only') === false) {
			$endpoint_url = add_query_arg(array('active_only' => '1', 'limit' => '0'), $endpoint_url);
		}

		$response = wp_remote_get($endpoint_url, $args);
		if (is_wp_error($response)) {
			error_log('OVHI HTTP Error: ' . $response->get_error_message());
			return 0;
		}

		$code = wp_remote_retrieve_response_code($response);
		if ($code !== 200) {
			error_log('OVHI HTTP Status Code: ' . $code);
			return 0;
		}

		$body = wp_remote_retrieve_body($response);
		$data = json_decode($body, true);
		if (!is_array($data)) {
			error_log('OVHI JSON Decode Error: Geen geldige JSON ontvangen');
			return 0;
		}

		$items = self::extract_realtime_items($data);
		if (empty($items) || !is_array($items)) {
			self::set_live_delay_last_sync(time());
			return 0;
		}

		$entries = self::parse_realtime_delay_entries($items);
		if (empty($entries)) {
			error_log('OVHI Parse Error: Geen matchende velden (journey_ref/stop_code) gevonden in de JSON items.');
			self::set_live_delay_last_sync(time());
			return 0;
		}

		try {
			$count = self::upsert_realtime_delay_entries($entries);
		} catch (Throwable $exception) {
			error_log('OVHI live sync error: ' . $exception->getMessage());
			self::cleanup_expired_realtime_delay_entries();
			self::set_live_delay_last_sync(time());
			return 0;
		}
		self::set_live_delay_last_sync(time());
		return $count;
	}

	private static function sync_remote_realtime_delays_if_needed() {
		static $done = false;
		if ($done) {
			return;
		}
		$done = true;

		$settings = self::get_live_delay_settings();
		if (empty($settings['enabled']) || empty($settings['endpoint'])) {
			return;
		}

		if (!self::should_fetch_live_delays($settings['poll_interval_seconds'])) {
			return;
		}

		self::set_live_delay_last_sync(time());

		$async_url = add_query_arg('ovhi_async_sync', wp_create_nonce('ovhi_async_sync_nonce'), site_url('/'));
		wp_remote_post($async_url, array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => false,
		));
	}

	public static function maybe_sync_remote_realtime_delays() {
		if (is_admin()) {
			return;
		}

		self::sync_remote_realtime_delays_if_needed();
	}

	public static function handle_live_settings_save() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om deze instellingen op te slaan.', 'ovhi'));
		}

		check_admin_referer(self::NONCE_SAVE_LIVE_SETTINGS);

		$settings = array(
			'enabled' => isset($_POST['ovhi_live_enabled']) ? true : false,
			'endpoint' => isset($_POST['ovhi_live_endpoint']) ? sanitize_text_field(wp_unslash($_POST['ovhi_live_endpoint'])) : '',
			'auth_token' => isset($_POST['ovhi_live_auth_token']) ? sanitize_text_field(wp_unslash($_POST['ovhi_live_auth_token'])) : '',
			'timeout_seconds' => isset($_POST['ovhi_live_timeout_seconds']) ? (int) $_POST['ovhi_live_timeout_seconds'] : 3,
			'poll_interval_seconds' => isset($_POST['ovhi_live_poll_interval_seconds']) ? (int) $_POST['ovhi_live_poll_interval_seconds'] : 60,
			'ns_virtual_train_api_key' => isset($_POST['ovhi_ns_virtual_train_api_key']) ? sanitize_text_field(wp_unslash($_POST['ovhi_ns_virtual_train_api_key'])) : '',
			'clear_ns_virtual_train_api_key' => isset($_POST['ovhi_clear_ns_virtual_train_api_key']),
			'infoplus_cancel_codes' => isset($_POST['ovhi_infoplus_cancel_codes']) ? sanitize_text_field(wp_unslash($_POST['ovhi_infoplus_cancel_codes'])) : '',
		);

		self::save_live_delay_settings($settings);

		$redirect = add_query_arg(
			array(
				'page' => 'ov-halte-importer',
				'ovhi_notice' => 'live_settings_saved',
			),
			admin_url('admin.php')
		);
		wp_safe_redirect($redirect);
		exit;
	}

	public static function handle_manual_sync() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om deze actie uit te voeren.', 'ovhi'));
		}
		check_admin_referer('ovhi_manual_sync_action');

		try {
			$count = self::fetch_remote_realtime_delays();
		} catch (Throwable $exception) {
			error_log('OVHI manual sync error: ' . $exception->getMessage());
			self::redirect_admin('error', 'Synchronisatie mislukt. Controleer het OVHI-logbestand voor de technische melding.');
		}

		$redirect = add_query_arg(
			array(
				'page' => 'ov-halte-importer',
				'ovhi_notice' => 'manual_sync_complete',
				'ovhi_message' => rawurlencode("Handmatige synchronisatie voltooid: {$count} vertraging(en) verwerkt uit Ovalino Live."),
			),
			admin_url('admin.php')
		);
		wp_safe_redirect($redirect);
		exit;
	}

	public static function handle_ns_virtual_train_test() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om deze actie uit te voeren.', 'ovhi'));
		}
		check_admin_referer('ovhi_test_ns_virtual_train_action');

		$settings = self::get_live_delay_settings();
		$api_key = isset($settings['ns_virtual_train_api_key']) ? trim((string) $settings['ns_virtual_train_api_key']) : '';
		if ($api_key === '') {
			self::redirect_admin('error', 'Vul eerst je NS Virtual Train API-sleutel in en sla de instellingen op.');
		}

		$train_number = isset($_POST['ovhi_test_train_number']) ? trim(sanitize_text_field(wp_unslash($_POST['ovhi_test_train_number']))) : '';
		$station_code = isset($_POST['ovhi_test_station_code']) ? trim(sanitize_text_field(wp_unslash($_POST['ovhi_test_station_code']))) : '';
		$datetime_input = isset($_POST['ovhi_test_datetime']) ? trim(sanitize_text_field(wp_unslash($_POST['ovhi_test_datetime']))) : '';
		if (!preg_match('/^\d{1,8}$/', $train_number) || !preg_match('/^[A-Za-z0-9]{2,12}$/', $station_code)) {
			self::redirect_admin('error', 'Vul een geldig treinnummer en een geldige NS-stationcode in.');
		}
		$test_datetime = self::parse_ns_virtual_train_datetime_input($datetime_input);
		if ($test_datetime === false) {
			self::redirect_admin('error', 'Vul een geldige geplande datum en tijd in.');
		}
		$station_code = self::normalize_ns_station_code($station_code);

		$endpoint = 'https://gateway.apiportal.ns.nl/virtual-train-api/v1/trein/' . rawurlencode($train_number) . '/' . rawurlencode($station_code);
		$request_datetime = self::format_ns_virtual_train_datetime($test_datetime->getTimestamp());
		$endpoint = add_query_arg('dateTime', $request_datetime, $endpoint);
		$request_args = array(
			'timeout' => 10,
			'sslverify' => true,
			'headers' => array(
				'Accept' => 'application/json',
				'Ocp-Apim-Subscription-Key' => $api_key,
			),
		);
		$response = wp_remote_get($endpoint, $request_args);
		if (is_wp_error($response)) {
			self::redirect_admin('error', 'De NS Virtual Train API kon niet worden bereikt. Controleer de serververbinding en probeer het opnieuw.');
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		if ($status === 401 || $status === 403) {
			self::redirect_admin('error', 'NS weigert de API-sleutel. Controleer of je subscription voor Ns-App actief is en gebruik een actuele Primary- of Secondary-key.');
		}
		if ($status !== 200) {
			$error_body = trim(wp_strip_all_tags((string) wp_remote_retrieve_body($response)));
			if (strlen($error_body) > 300) {
				$error_body = substr($error_body, 0, 300) . '…';
			}
			$error_message = 'De NS-aanvraag voor trein ' . $train_number . ' op station ' . $station_code . ' (dateTime=' . $request_datetime . ') gaf HTTP-status ' . $status . '.';
			if ($error_body !== '') {
				$error_message .= ' NS-melding: ' . $error_body;
			} else {
				$error_message .= ' NS stuurde geen antwoordtekst terug.';
			}
			$request_ids = array();
			foreach (array('x-correlation-id', 'x-request-id', 'apim-request-id', 'request-id') as $header_name) {
				$header_value = wp_remote_retrieve_header($response, $header_name);
				if (is_string($header_value) && trim($header_value) !== '') {
					$request_ids[] = $header_name . '=' . trim($header_value);
				}
			}
			if (!empty($request_ids)) {
				$error_message .= ' NS-aanvraag-ID: ' . implode(', ', $request_ids) . '.';
			}
			self::redirect_admin('error', $error_message);
		}

		$train_info = json_decode(wp_remote_retrieve_body($response), true);
		if (!is_array($train_info)) {
			self::redirect_admin('error', 'NS gaf geen leesbare JSON-treininfo terug.');
		}
		if (isset($train_info['payload']) && is_array($train_info['payload'])) {
			$train_info = $train_info['payload'];
		}
		if (isset($train_info['treinen']) && is_array($train_info['treinen'])) {
			$train_info = $train_info['treinen'];
		}
		if (isset($train_info[0]) && is_array($train_info[0])) {
			$train_info = $train_info[0];
		}

		$unit_rows = isset($train_info['materieeldelen']) && is_array($train_info['materieeldelen'])
			? $train_info['materieeldelen']
			: array();
		if (empty($unit_rows) && isset($train_info['geplandeMaterieeldelen']) && is_array($train_info['geplandeMaterieeldelen'])) {
			$unit_rows = $train_info['geplandeMaterieeldelen'];
		}
		if (empty($unit_rows) && isset($train_info['treinDelen']) && is_array($train_info['treinDelen'])) {
			$unit_rows = $train_info['treinDelen'];
		}
		$unit_rows = array_values(array_filter($unit_rows, 'is_array'));
		if (empty($unit_rows)) {
			self::redirect_admin('ns_api_test_warning', 'De NS API werkt en gaf HTTP 200 terug, maar voor deze trein, halte en tijd zijn geen materieeldelen beschikbaar. Probeer een trein die binnenkort op deze halte vertrekt.');
		}

		$image_name = '';
		foreach ($unit_rows as $unit) {
			$image_name = self::get_ns_train_image_name($unit);
			if ($image_name !== '') {
				break;
			}
		}
		if ($image_name === '') {
			self::redirect_admin('ns_api_test_warning', 'NS gaf ' . count($unit_rows) . ' materieeldeel/-delen terug, maar geen afbeeldingsverwijzing. De API-toegang werkt; controleer een andere rit.');
		}

		$image_path = implode('/', array_map('rawurlencode', explode('/', $image_name)));
		$image_response = wp_remote_get(
			'https://gateway.apiportal.ns.nl/virtual-train-api/v1/images/' . $image_path,
			array(
				'timeout' => 10,
				'sslverify' => true,
				'headers' => array(
					'Accept' => 'image/png',
					'Ocp-Apim-Subscription-Key' => $api_key,
				),
			)
		);
		if (is_wp_error($image_response) || (int) wp_remote_retrieve_response_code($image_response) !== 200) {
			$image_status = is_wp_error($image_response) ? 'geen HTTP-antwoord' : 'HTTP-status ' . (int) wp_remote_retrieve_response_code($image_response);
			self::redirect_admin('ns_api_test_warning', 'NS-treininfo werkt (' . count($unit_rows) . ' materieeldeel/-delen), maar de NS-afbeeldingsaanvraag gaf ' . $image_status . '.');
		}
		$content_type = wp_remote_retrieve_header($image_response, 'content-type');
		$image_body = wp_remote_retrieve_body($image_response);
		if (!is_string($image_body) || $image_body === '' || (is_string($content_type) && stripos($content_type, 'image/png') === false)) {
			self::redirect_admin('ns_api_test_warning', 'NS gaf treininfo terug, maar geen geldige PNG-afbeelding.');
		}

		$success_message = 'NS Virtual Train-aanvraag voor ' . $train_number . ' op ' . $station_code . ' (dateTime=' . $request_datetime . ') gaf HTTP 200: ' . count($unit_rows) . ' materieeldeel/-delen gevonden en een treinillustratie succesvol opgehaald.';
		$success_request_ids = array();
		foreach (array('x-correlation-id', 'x-request-id', 'apim-request-id', 'request-id') as $header_name) {
			$header_value = wp_remote_retrieve_header($response, $header_name);
			if (is_string($header_value) && trim($header_value) !== '') {
				$success_request_ids[] = $header_name . '=' . trim($header_value);
			}
		}
		if (!empty($success_request_ids)) {
			$success_message .= ' NS-aanvraag-ID: ' . implode(', ', $success_request_ids) . '.';
		}
		self::redirect_admin('ns_api_test_success', $success_message);
	}

	public static function get_realtime_delay_map(array $journey_refs, array $stop_codes) {
		self::sync_remote_realtime_delays_if_needed();
		global $wpdb;

		$journey_refs = array_values(array_filter(array_map('trim', array_unique($journey_refs))));
		$stop_codes = array_values(array_filter(array_map('trim', array_unique($stop_codes))));
		if (empty($journey_refs) || empty($stop_codes)) {
			return array();
		}

		$lookup_journey_refs = array();
		$lookup_to_scheduled = array();
		$prefixed_lookup_to_scheduled = array();
		foreach ($journey_refs as $journey_ref) {
			$exact_variants = self::get_realtime_journey_ref_variants($journey_ref, false);
			$all_variants = self::get_realtime_journey_ref_variants($journey_ref);
			foreach ($exact_variants as $variant) {
				$lookup_journey_refs[] = $variant;
				if (!isset($lookup_to_scheduled[$variant])) {
					$lookup_to_scheduled[$variant] = array();
				}
				$lookup_to_scheduled[$variant][] = $journey_ref;
			}
			foreach (array_diff($all_variants, $exact_variants) as $variant) {
				if (!isset($prefixed_lookup_to_scheduled[$variant])) {
					$prefixed_lookup_to_scheduled[$variant] = array();
				}
				$prefixed_lookup_to_scheduled[$variant][] = $journey_ref;
			}
		}
		foreach ($prefixed_lookup_to_scheduled as $variant => $scheduled_refs) {
			// A prefixed number can also be a real scheduled number. Prefer that
			// exact identity instead of ambiguously applying its realtime update.
			if (!isset($lookup_to_scheduled[$variant])) {
				$lookup_journey_refs[] = $variant;
				$lookup_to_scheduled[$variant] = $scheduled_refs;
			}
		}
		$lookup_journey_refs = array_values(array_unique(array_filter($lookup_journey_refs)));
		if (empty($lookup_journey_refs)) {
			return array();
		}

		$lookup_stop_codes = array();
		foreach ($stop_codes as $stop_code) {
			$lookup_stop_codes[] = $stop_code;
			if (preg_match('/^NL:Q:(\d+)$/i', $stop_code, $matches)) {
				$lookup_stop_codes[] = $matches[1];
			} elseif (preg_match('/^\d+$/', $stop_code)) {
				$lookup_stop_codes[] = 'NL:Q:' . $stop_code;
			}
		}
		$lookup_stop_codes = array_values(array_unique($lookup_stop_codes));

		static $table_exists = null;
		if ($table_exists === null) {
			$table_exists = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', self::table('realtime_delays')));
		}
		if (!$table_exists) {
			return array();
		}

		$table = self::table('realtime_delays');
		$placeholders_j = implode(',', array_fill(0, count($lookup_journey_refs), '%s'));
		$placeholders_s = implode(',', array_fill(0, count($lookup_stop_codes), '%s'));
		$params = array_merge($lookup_journey_refs, $lookup_stop_codes);

		$realtime_columns = $wpdb->get_col("DESCRIBE $table", 0);
		$event_select = in_array('arrival_cancelled', (array) $realtime_columns, true) && in_array('departure_cancelled', (array) $realtime_columns, true)
			? 'arrival_cancelled, departure_cancelled'
			: 'NULL AS arrival_cancelled, NULL AS departure_cancelled';
		$change_type_select = in_array('change_type', (array) $realtime_columns, true) ? 'change_type' : '0 AS change_type';
		$query = 'SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, ' . $event_select . ', ' . $change_type_select . ' FROM ' . $table . ' WHERE journey_ref IN (' . $placeholders_j . ') AND stop_code IN (' . $placeholders_s . ')';
		$rows = $wpdb->get_results($wpdb->prepare($query, $params), ARRAY_A);

		// Verwerk lijn-gekwalificeerde treffers ("OPERATOR:LIJN:RITNUMMER", 2 dubbele
		// punten) eerst. De onderstaande loop vult de map "eerste treffer wint", dus
		// door de meest specifieke (lijn-gekwalificeerde) rijen als eerste te verwerken
		// claimen die de mapping vóórdat een minder betrouwbare treffer op alleen het
		// (ambigue) ritnummer dat kan doen.
		usort($rows, function ($a, $b) {
			$a_specificity = substr_count((string) $a['journey_ref'], ':');
			$b_specificity = substr_count((string) $b['journey_ref'], ':');
			return $b_specificity <=> $a_specificity;
		});

		$map = array();
		foreach ((array) $rows as $row) {
			$change_type = isset($row['change_type']) ? (int) $row['change_type'] : 0;
			$arrival_cancelled = isset($row['arrival_cancelled']) && $row['arrival_cancelled'] !== null ? (bool) $row['arrival_cancelled'] : null;
			$departure_cancelled = isset($row['departure_cancelled']) && $row['departure_cancelled'] !== null ? (bool) $row['departure_cancelled'] : null;
			$has_event_cancellation = !empty($arrival_cancelled) || !empty($departure_cancelled);
			$is_cancelled = (!empty($row['is_cancelled']) && !$has_event_cancellation) || !empty($departure_cancelled);
			if ($change_type === 32) {
				$is_cancelled = true;
			} elseif ($change_type === 39) {
				$is_cancelled = false;
			}
			$delay = array(
				'delay_seconds' => isset($row['delay_seconds']) ? (int) $row['delay_seconds'] : 0,
				'is_cancelled'  => $is_cancelled,
				'arrival_cancelled' => $arrival_cancelled,
				'departure_cancelled' => $departure_cancelled,
				'expected_time' => isset($row['expected_time']) ? $row['expected_time'] : null,
			);
			$stored_key = $row['journey_ref'] . '|' . $row['stop_code'];
			$map[$stored_key] = $delay;

			$stop_code_variants = array($row['stop_code']);
			if (preg_match('/^NL:Q:(\d+)$/i', $row['stop_code'], $matches)) {
				$stop_code_variants[] = $matches[1];
			} elseif (preg_match('/^(\d+)$/', $row['stop_code'], $matches)) {
				$stop_code_variants[] = 'NL:Q:' . $matches[1];
			}

			foreach (array_values(array_unique($stop_code_variants)) as $stop_code_variant) {
				$key = $row['journey_ref'] . '|' . $stop_code_variant;
				if (!isset($map[$key])) {
					$map[$key] = $delay;
				}
			}

			if (isset($lookup_to_scheduled[$row['journey_ref']])) {
				foreach (array_values(array_unique($lookup_to_scheduled[$row['journey_ref']])) as $scheduled_ref) {
					foreach ($stop_code_variants as $stop_code_variant) {
						$alternate_key = $scheduled_ref . '|' . $stop_code_variant;
						if (!isset($map[$alternate_key])) {
							$map[$alternate_key] = $delay;
						}
					}
				}
			}
		}
		return $map;
	}

	private static function get_realtime_delay($journey_ref, $stop_code) {
		self::sync_remote_realtime_delays_if_needed();
		global $wpdb;

		$journey_ref = trim((string) $journey_ref);
		$stop_code = trim((string) $stop_code);
		if ($journey_ref === '' || $stop_code === '') {
			return array('delay_seconds' => 0, 'is_cancelled' => false);
		}

		static $cache = array();
		$cache_key = $journey_ref . '|' . $stop_code;
		if (isset($cache[$cache_key])) {
			return $cache[$cache_key];
		}

		static $table_exists = null;
		if ($table_exists === null) {
			$table_exists = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', self::table('realtime_delays')));
		}
		if (!$table_exists) {
			$cache[$cache_key] = array('delay_seconds' => 0, 'is_cancelled' => false);
			return $cache[$cache_key];
		}

		$table = self::table('realtime_delays');
		$journey_ref_variants = self::get_realtime_journey_ref_variants($journey_ref);
		$lookup_stop_codes = array($stop_code);
		if (preg_match('/^NL:Q:(\d+)$/i', $stop_code, $matches)) {
			$lookup_stop_codes[] = $matches[1];
		} elseif (preg_match('/^(\d+)$/', $stop_code, $matches)) {
			$lookup_stop_codes[] = 'NL:Q:' . $matches[1];
		}
		$lookup_stop_codes = array_values(array_unique($lookup_stop_codes));

		$placeholders_j = implode(',', array_fill(0, count($journey_ref_variants), '%s'));
		$placeholders_s = implode(',', array_fill(0, count($lookup_stop_codes), '%s'));
		$query = 'SELECT journey_ref, delay_seconds, is_cancelled FROM ' . $table . ' WHERE journey_ref IN (' . $placeholders_j . ') AND stop_code IN (' . $placeholders_s . ') ORDER BY FIELD(journey_ref, ' . $placeholders_j . ') LIMIT 1';
		$params = array_merge($journey_ref_variants, $lookup_stop_codes, $journey_ref_variants);
		$row = $wpdb->get_row($wpdb->prepare($query, $params), ARRAY_A);

		$res = array(
			'delay_seconds' => (!empty($row) && isset($row['delay_seconds'])) ? (int) $row['delay_seconds'] : 0,
			'is_cancelled'  => (!empty($row) && !empty($row['is_cancelled'])),
		);

		$cache[$cache_key] = $res;
		return $res;
	}

	private static function get_debug_counts() {
		global $wpdb;

		$tables = array(
			'assignments' => 'assignments',
			'scheduled_stops' => 'scheduled_stops',
			'stop_lines' => 'stop_lines',
			'stop_line_patterns' => 'stop_line_patterns',
			'route_shapes' => 'route_shapes',
			'availability' => 'availability',
			'journeys' => 'journeys',
			'notices' => 'notices',
			'notice_assignments' => 'notice_assignments',
			'stop_offsets' => 'stop_offsets',
			'realtime_delays' => 'realtime_delays',
		);

		$counts = array();
		foreach ($tables as $key => $table_suffix) {
			$table_name = self::table($table_suffix);
			$table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table_name));
			$counts[$key] = $table_exists ? (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $table_name) : 0;
		}

		return $counts;
	}

	private static function import_psa($file) {
    $reader = self::xml_reader($file);
    $assignment_rows = array();

    while ($reader->read()) {
        // Zorg voor hoofdletterongevoelige check op de elementnaam
        if ($reader->nodeType !== XMLReader::ELEMENT || strtolower($reader->localName) !== 'quay') {
            // Als het bestand toch PassengerStopAssignment gebruikt, vangen we dat hier op:
            if (strtolower($reader->localName) !== 'passengerstopassignment') {
                continue;
            }
        }

        $assignment = self::parse_assignment($reader);
        if (empty($assignment['scheduled_stop_point_ref']) || empty($assignment['quay_code'])) {
            continue;
        }

        $assignment_rows[] = $assignment;
    }

    $reader->close();
    self::bulk_upsert('assignments', array('scheduled_stop_point_ref', 'quay_code'), $assignment_rows);
}

private static function parse_assignment(XMLReader $reader) {
    $depth = $reader->depth;
    $data = array(
        'scheduled_stop_point_ref' => '',
        'quay_code' => '',
    );

    while ($reader->read()) {
        $localName = strtolower($reader->localName);

        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && ($localName === 'quay' || $localName === 'passengerstopassignment')) {
            break;
        }

        if ($reader->nodeType !== XMLReader::ELEMENT) {
            continue;
        }

        if ($localName === 'scheduledstoppointref') {
            $data['scheduled_stop_point_ref'] = trim((string) $reader->getAttribute('ref'));
        } elseif ($localName === 'stopplacecode' && empty($data['scheduled_stop_point_ref'])) {
            $data['scheduled_stop_point_ref'] = trim($reader->readString());
        } elseif ($localName === 'quayref') {
            $data['quay_code'] = self::normalize_quay_code((string) $reader->getAttribute('ref'));
        } elseif ($localName === 'quaycode') {
            $data['quay_code'] = self::normalize_quay_code($reader->readString());
        }
    }

    return $data;
}

	private static function import_netex($files) {
		$files = is_array($files) ? array_values($files) : array($files);

		$counts = array(
			'quays' => 0,
			'lines' => 0,
			'bus_lines' => 0,
			'boat_lines' => 0,
			'stop_lines' => 0,
			'stop_line_patterns' => 0,
			'route_shapes' => 0,
			'journeys' => 0,
			'stop_offsets' => 0,
			'route_shapes' => 0,
			'notices' => 0,
			'notice_assignments' => 0,
		);

		foreach ($files as $index => $file) {
			// Geef elk bestand een unieke prefix voor availability_refs, zodat twee bestanden
			// met dezelfde ref-namen nooit elkaars availability-bits overschrijven.
			$file_prefix = 'f' . $index . '_';
			$file_counts = self::import_netex_file($file, $file_prefix);
			foreach ($counts as $key => $value) {
				if (isset($file_counts[$key])) {
					$counts[$key] += (int) $file_counts[$key];
				}
			}
			unset($file_counts);
			if (function_exists('gc_collect_cycles')) {
				gc_collect_cycles();
			}
		}

		return $counts;
	}

	private static function import_netex_file($file, $file_prefix = '') {
		global $wpdb;
		$lines = array();
		$quays = array();
		$scheduled_stops = array();
		$assignments = array();
		$destination_displays = array();
		$route_to_line = array();
		$route_to_direction = array();
		$routes = array();
		$route_links = array();
		$stop_lines = array();
		$stop_line_patterns = array();
		$patterns = array();
		$availability_conditions = array();
		$time_demand_types = array();
		$notices = array();
		$notice_assignments = array();

		$reader = self::xml_reader($file);

			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}

				switch ($reader->localName) {
					case 'Notice':
						$notice = self::parse_netex_notice($reader);
						if (!empty($notice['notice_id'])) {
							$notices[$notice['notice_id']] = $notice;
						}
						break;

					case 'NoticeAssignment':
						$notice_assignment = self::parse_netex_notice_assignment($reader);
						if (!empty($notice_assignment['notice_ref']) && !empty($notice_assignment['noticed_object_ref'])) {
							$notice_assignments[] = $notice_assignment;
						}
						break;

					case 'Line':
						$line = self::parse_netex_line($reader);
						if (!empty($line['line_ref'])) {
							$lines[$line['line_ref']] = $line;
						}
						break;

					case 'DestinationDisplay':
						$destination = self::parse_destination_display($reader);
						if (!empty($destination['ref']) && $destination['text'] !== '') {
							$destination_displays[$destination['ref']] = $destination['text'];
						}
						break;

					case 'ScheduledStopPoint':
						$scheduled_stop = self::parse_scheduled_stop($reader);
						if (!empty($scheduled_stop['scheduled_stop_point_ref'])) {
							$scheduled_stops[$scheduled_stop['scheduled_stop_point_ref']] = $scheduled_stop;
						}
						break;

					case 'PassengerStopAssignment':
						$assignment = self::parse_assignment($reader);
						if (!empty($assignment['scheduled_stop_point_ref']) && !empty($assignment['quay_code'])) {
							$assignments[$assignment['scheduled_stop_point_ref']] = $assignment['quay_code'];
						}
						break;

					case 'Route':
						$route = self::parse_route($reader);
						if (!empty($route['route_ref'])) {
							$routes[$route['route_ref']] = $route;
						}
						if (!empty($route['route_ref']) && !empty($route['line_ref'])) {
							$route_to_line[$route['route_ref']] = $route['line_ref'];
						}
						if (!empty($route['route_ref']) && !empty($route['direction_type'])) {
							$route_to_direction[$route['route_ref']] = $route['direction_type'];
						}
						break;

					case 'RouteLink':
						$route_link = self::parse_route_link($reader);
						if (!empty($route_link['route_link_ref']) && !empty($route_link['geometry'])) {
							$route_links[$route_link['route_link_ref']] = $route_link['geometry'];
						}
						break;

					case 'AvailabilityCondition':
						$availability = self::parse_availability_condition($reader);
						if (!empty($availability['availability_ref'])) {
							// Prefix de ref zodat elk bestand unieke availability-sleutels heeft
							$availability['availability_ref'] = $file_prefix . $availability['availability_ref'];
							$availability_conditions[$availability['availability_ref']] = $availability;
						}
						break;

			case 'TimeDemandType':
				$time_demand_type = self::parse_time_demand_type($reader);
				if (!empty($time_demand_type['time_demand_type_ref'])) {
					$time_demand_types[$time_demand_type['time_demand_type_ref']] = array(
						'time_demand_type_ref' => $time_demand_type['time_demand_type_ref'],
						'run_times_blob' => self::encode_import_blob(isset($time_demand_type['run_times']) ? $time_demand_type['run_times'] : array()),
						'wait_times_blob' => self::encode_import_blob(isset($time_demand_type['wait_times']) ? $time_demand_type['wait_times'] : array()),
					);
				}
				unset($time_demand_type);
				break;

			case 'ServiceJourneyPattern':
				$pattern = self::parse_service_journey_pattern_raw($reader);
				if (!empty($pattern['pattern_ref'])) {
					$patterns[$pattern['pattern_ref']] = array(
						'pattern_ref' => $pattern['pattern_ref'],
						'route_ref' => $pattern['route_ref'],
						'direction_type' => $pattern['direction_type'],
						'pattern_destination_ref' => $pattern['pattern_destination_ref'],
						'stop_points_blob' => self::encode_import_blob(isset($pattern['stop_points']) ? $pattern['stop_points'] : array()),
					);
				}
				unset($pattern);
				break;

					case 'ServiceJourney':
						// Journeys worden in een tweede, lichtere pass verwerkt.
						break;
				}
			}

			$reader->close();

		// Sommige NeTEx-bronnen (o.a. de WPD-veerdiensten) zetten <DirectionType>
		// alleen op de Route, niet op de ServiceJourneyPattern zelf. Vul dat hier
		// aan vanuit $route_to_direction, nu de volledige eerste pass voltooid is
		// en dus alle Route-elementen sowieso al zijn ingelezen (ongeacht de
		// volgorde waarin Route/ServiceJourneyPattern in het bestand voorkomen).
		// Zonder deze fallback blijft direction_type leeg, matcht geen enkele
		// 'inbound'/'outbound'-filter, en zijn er dus nooit ritten of datums
		// selecteerbaar voor die lijn.
		foreach ($patterns as $pattern_ref => $pattern_row) {
			if (empty($pattern_row['direction_type']) && !empty($pattern_row['route_ref']) && !empty($route_to_direction[$pattern_row['route_ref']])) {
				$patterns[$pattern_ref]['direction_type'] = $route_to_direction[$pattern_row['route_ref']];
			}
		}

		$route_shape_fields = array('route_ref', 'line_ref', 'direction_type', 'transport_mode', 'min_lat', 'max_lat', 'min_lon', 'max_lon', 'geometry_json');
		$route_shape_rows = array();
		$count_route_shapes = 0;
		foreach ($routes as $route_ref => $route) {
			$line_ref = isset($route['line_ref']) ? trim((string) $route['line_ref']) : '';
			$link_refs = isset($route['link_refs']) ? $route['link_refs'] : array();
			if ($line_ref === '' || empty($link_refs)) {
				continue;
			}

			$coordinates = array();
			$has_complete_geometry = true;
			foreach ($link_refs as $link_ref) {
				if (empty($route_links[$link_ref])) {
					$has_complete_geometry = false;
					break;
				}
				$link_coordinates = json_decode($route_links[$link_ref], true);
				if (!is_array($link_coordinates) || count($link_coordinates) < 2) {
					$has_complete_geometry = false;
					break;
				}
				foreach ($link_coordinates as $coordinate) {
					$last = empty($coordinates) ? null : $coordinates[count($coordinates) - 1];
					if ($last === null || abs($last[0] - $coordinate[0]) > 0.000001 || abs($last[1] - $coordinate[1]) > 0.000001) {
						$coordinates[] = $coordinate;
					}
				}
			}

			if (!$has_complete_geometry || count($coordinates) < 2) {
				continue;
			}

			$min_lat = $max_lat = $coordinates[0][0];
			$min_lon = $max_lon = $coordinates[0][1];
			foreach ($coordinates as $coordinate) {
				$min_lat = min($min_lat, $coordinate[0]);
				$max_lat = max($max_lat, $coordinate[0]);
				$min_lon = min($min_lon, $coordinate[1]);
				$max_lon = max($max_lon, $coordinate[1]);
			}
			$line = isset($lines[$line_ref]) ? $lines[$line_ref] : array();
			$route_shape_rows[] = array(
				'route_ref' => $route_ref,
				'line_ref' => $line_ref,
				'direction_type' => isset($route['direction_type']) && $route['direction_type'] !== ''
					? $route['direction_type']
					: (isset($route_to_direction[$route_ref]) ? $route_to_direction[$route_ref] : ''),
				'transport_mode' => isset($line['transport_mode']) && $line['transport_mode'] !== '' ? $line['transport_mode'] : 'bus',
				'min_lat' => $min_lat,
				'max_lat' => $max_lat,
				'min_lon' => $min_lon,
				'max_lon' => $max_lon,
				'geometry_json' => self::encode_import_blob($coordinates),
			);
			if (count($route_shape_rows) >= 25) {
				self::bulk_upsert('route_shapes', $route_shape_fields, $route_shape_rows);
				$count_route_shapes += count($route_shape_rows);
				$route_shape_rows = array();
			}
		}

		if (!empty($route_shape_rows)) {
			self::bulk_upsert('route_shapes', $route_shape_fields, $route_shape_rows);
			$count_route_shapes += count($route_shape_rows);
		}
		unset($route_shape_rows, $route_links, $routes);

		$assigned_quays = array();
		$assignment_rows = $wpdb->get_results('SELECT scheduled_stop_point_ref, quay_code FROM ' . self::table('assignments'), ARRAY_A);
		foreach ($assignment_rows as $assignment_row) {
			if (!empty($assignment_row['scheduled_stop_point_ref']) && !empty($assignment_row['quay_code'])) {
				$assigned_quays[$assignment_row['scheduled_stop_point_ref']] = $assignment_row['quay_code'];
			}
		}

		// Maak quays aan vanuit scheduled_stops met assignments
		foreach ($scheduled_stops as $scheduled_stop) {
			if (!empty($scheduled_stop['scheduled_stop_point_ref']) && isset($assigned_quays[$scheduled_stop['scheduled_stop_point_ref']])) {
				$quay_code = $assigned_quays[$scheduled_stop['scheduled_stop_point_ref']];
				if (!isset($quays[$quay_code])) {
					$quays[$quay_code] = array(
						'quay_code' => $quay_code,
						'stopplace_code' => '',
						'quay_name' => $scheduled_stop['stop_name'],
						'latitude' => 0,
						'longitude' => 0,
						'wheelchair_access' => 'unknown',
						'step_free_access' => 'unknown',
						'shelter' => 0,
						'bicycle_parking' => 0,
						'toilet_available' => 0,
					);
				}
			}
		}

		foreach ($patterns as $pattern) {
			if (empty($pattern['route_ref']) || !isset($route_to_line[$pattern['route_ref']])) {
				continue;
			}

			$line_ref = $route_to_line[$pattern['route_ref']];
			$stop_points = isset($pattern['stop_points']) ? $pattern['stop_points'] : array();
			if (empty($stop_points) && !empty($pattern['stop_points_blob'])) {
				$stop_points = self::decode_import_blob($pattern['stop_points_blob']);
			}
			foreach ($stop_points as $point) {
				if (empty($point['scheduled_stop_point_ref']) || empty($point['for_boarding'])) {
					continue;
				}

				$quay_code = '';
				if (isset($assigned_quays[$point['scheduled_stop_point_ref']])) {
					$quay_code = $assigned_quays[$point['scheduled_stop_point_ref']];
				} elseif (isset($assignments[$point['scheduled_stop_point_ref']])) {
					$quay_code = $assignments[$point['scheduled_stop_point_ref']];
				}
				if ($quay_code === '') {
					continue;
				}

				$destination_ref = $point['destination_ref'] ?: $pattern['pattern_destination_ref'];
				$destination = '';
				if ($destination_ref !== '' && isset($destination_displays[$destination_ref])) {
					$destination = $destination_displays[$destination_ref];
				}
				$destination_display = self::clean_destination_text($destination);

				$key = $quay_code . '|' . $line_ref . '|' . $pattern['direction_type'] . '|' . $destination_display;
				if (!isset($stop_lines[$key])) {
					$stop_lines[$key] = array(
						'quay_code' => $quay_code,
						'line_ref' => $line_ref,
						'direction_type' => $pattern['direction_type'],
						'destination' => $destination_display,
					);
				}

				$pattern_key = $quay_code . '|' . $line_ref . '|' . $pattern['direction_type'] . '|' . $pattern['pattern_ref'] . '|' . md5($destination);
				if (!isset($stop_line_patterns[$pattern_key])) {
					$stop_line_patterns[$pattern_key] = array(
						'quay_code' => $quay_code,
						'line_ref' => $line_ref,
						'direction_type' => $pattern['direction_type'],
						'destination_raw' => $destination,
						'destination_display' => $destination_display,
						'destination_hash' => md5($destination),
						'service_journey_pattern_ref' => $pattern['pattern_ref'],
					);
				}
			}
		}

		$availability_rows = array_values($availability_conditions);
		$journey_rows = array();
		$journey_count = 0;
		$used_pattern_time_pairs = array();

		$reader = self::xml_reader($file);
		while ($reader->read()) {
			if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'ServiceJourney') {
				continue;
			}

			$journey = self::parse_service_journey($reader);
			if (empty($journey['journey_ref']) || empty($journey['service_journey_pattern_ref']) || empty($journey['time_demand_type_ref']) || empty($journey['availability_ref'])) {
				continue;
			}
			// Pas dezelfde prefix toe op de availability_ref van de journey zodat hij
			// overeenkomt met de geprefixte sleutel in $availability_conditions.
			$journey['availability_ref'] = $file_prefix . $journey['availability_ref'];
			if (!isset($patterns[$journey['service_journey_pattern_ref']]) || !isset($time_demand_types[$journey['time_demand_type_ref']]) || !isset($availability_conditions[$journey['availability_ref']])) {
				continue;
			}

			$pattern = $patterns[$journey['service_journey_pattern_ref']];
			if (empty($pattern['route_ref']) || !isset($route_to_line[$pattern['route_ref']])) {
				continue;
			}

			$availability = $availability_conditions[$journey['availability_ref']];
			$line_ref = $route_to_line[$pattern['route_ref']];
			$direction_type = isset($pattern['direction_type']) ? (string) $pattern['direction_type'] : '';
			$valid_day_bits = isset($availability['valid_day_bits']) ? (string) $availability['valid_day_bits'] : '';
			$from_date = isset($availability['from_date']) ? (string) $availability['from_date'] : '1970-01-01';
			$signature = md5($line_ref . "\0" . $direction_type . "\0" . (string) (int) $journey['departure_seconds'] . "\0" . $valid_day_bits . "\0" . $from_date);

			$journey['journey_signature'] = $signature;
			$journey['availability_from_date'] = $from_date;
			$journey_rows[] = $journey;
			$journey_count++;

			$used_pattern_time_pairs[$journey['service_journey_pattern_ref'] . '|' . $journey['time_demand_type_ref']] = true;

			if (count($journey_rows) >= 100) {
				self::bulk_upsert_journeys($journey_rows);
				$journey_rows = array();
			}
		}
		$reader->close();
		if (function_exists('gc_collect_cycles')) {
			gc_collect_cycles();
		}

		if (!empty($journey_rows)) {
			self::bulk_upsert_journeys($journey_rows);
			$journey_rows = array();
		}

		$stop_offset_rows = array();
		foreach (array_keys($used_pattern_time_pairs) as $pair_key) {
			$pair = explode('|', $pair_key, 2);
			$pattern_ref = isset($pair[0]) ? $pair[0] : '';
			$time_demand_type_ref = isset($pair[1]) ? $pair[1] : '';
			if ($pattern_ref === '' || $time_demand_type_ref === '' || !isset($patterns[$pattern_ref]) || !isset($time_demand_types[$time_demand_type_ref])) {
				continue;
			}

			$pattern = $patterns[$pattern_ref];
			if (empty($pattern['route_ref']) || !isset($route_to_line[$pattern['route_ref']])) {
				continue;
			}

			$time_demand_type = $time_demand_types[$time_demand_type_ref];
			$offset_rows = self::build_stop_offsets(
				$pattern,
				$time_demand_type,
				$route_to_line[$pattern['route_ref']]
			);
			foreach ($offset_rows as $offset_row) {
				$stop_offset_rows[] = $offset_row;
				if (count($stop_offset_rows) >= 50) {
					self::bulk_upsert(
						'stop_offsets',
						array('service_journey_pattern_ref', 'time_demand_type_ref', 'scheduled_stop_point_ref', 'line_ref', 'direction_type', 'offset_seconds', 'stop_order', 'for_boarding', 'for_alighting'),
						$stop_offset_rows,
						array('offset_seconds', 'stop_order', 'for_boarding', 'for_alighting')
					);
					$stop_offset_rows = array();
				}
			}
		}

		if (!empty($stop_offset_rows)) {
			self::bulk_upsert(
				'stop_offsets',
				array('service_journey_pattern_ref', 'time_demand_type_ref', 'scheduled_stop_point_ref', 'line_ref', 'direction_type', 'offset_seconds', 'stop_order', 'for_boarding', 'for_alighting'),
				$stop_offset_rows,
				array('offset_seconds', 'stop_order', 'for_boarding', 'for_alighting')
			);
			$stop_offset_rows = array();
		}

		$count_quays = count($quays);
		$count_lines = count($lines);
		$count_boat_lines = 0;
		foreach ($lines as $line_row) {
			if (isset($line_row['transport_mode']) && $line_row['transport_mode'] === 'water') {
				$count_boat_lines++;
			}
		}
		$count_bus_lines = $count_lines - $count_boat_lines;
		$count_stop_lines = count($stop_lines);
		$count_stop_line_patterns = count($stop_line_patterns);
		$count_notices = count($notices);
		$count_notice_assignments = count($notice_assignments);

		unset($patterns);
		unset($time_demand_types);
		unset($route_to_line);
		unset($used_pattern_time_pairs);

		self::bulk_upsert(
			'lines',
			array('line_ref', 'public_code', 'line_name', 'colour', 'text_colour', 'transport_mode'),
			array_values($lines)
		);
		unset($lines);

		// Voeg quays toe die uit NeTEx zijn geïmporteerd
		if (!empty($quays)) {
			self::bulk_upsert(
				'quays',
				array('quay_code', 'stopplace_code', 'quay_name', 'latitude', 'longitude', 'wheelchair_access', 'step_free_access', 'shelter', 'bicycle_parking', 'toilet_available'),
				array_values($quays)
			);
		}
		unset($quays);

		self::bulk_upsert(
			'scheduled_stops',
			array('scheduled_stop_point_ref', 'user_stop_code', 'stop_name', 'stop_area_ref'),
			array_values($scheduled_stops)
		);
		unset($scheduled_stops);

		$assignment_rows = array();
		foreach ($assignments as $scheduled_stop_point_ref => $quay_code) {
			$assignment_rows[] = array(
				'scheduled_stop_point_ref' => $scheduled_stop_point_ref,
				'quay_code' => $quay_code,
			);
		}
		unset($assignments);
		self::bulk_upsert(
			'assignments',
			array('scheduled_stop_point_ref', 'quay_code'),
			$assignment_rows
		);
		unset($assignment_rows);

		$stop_line_rows = array_values($stop_lines);
		unset($stop_lines);
		self::bulk_upsert(
			'stop_lines',
			array('quay_code', 'line_ref', 'direction_type', 'destination'),
			$stop_line_rows
		);
		unset($stop_line_rows);

		$stop_line_pattern_rows = array_values($stop_line_patterns);
		unset($stop_line_patterns);
		self::bulk_upsert(
			'stop_line_patterns',
			array('quay_code', 'line_ref', 'direction_type', 'destination_raw', 'destination_display', 'destination_hash', 'service_journey_pattern_ref'),
			$stop_line_pattern_rows
		);
		unset($stop_line_pattern_rows);

		self::bulk_upsert_availability($availability_rows);
		unset($availability_conditions);
		unset($availability_rows);

		self::bulk_upsert_journeys($journey_rows);
		unset($journey_rows);

		self::bulk_upsert(
			'stop_offsets',
			array('service_journey_pattern_ref', 'time_demand_type_ref', 'scheduled_stop_point_ref', 'line_ref', 'direction_type', 'offset_seconds', 'stop_order', 'for_boarding', 'for_alighting'),
			$stop_offset_rows,
			array('offset_seconds', 'stop_order', 'for_boarding', 'for_alighting')
		);
		$count_stop_offsets = count($stop_offset_rows);
		unset($stop_offset_rows);

		self::bulk_upsert(
			'notices',
			array('notice_id', 'notice_text'),
			array_values($notices)
		);
		unset($notices);

		self::bulk_upsert(
			'notice_assignments',
			array('notice_ref', 'noticed_object_ref', 'name_of_ref_class'),
			$notice_assignments
		);
		unset($notice_assignments);

		return array(
			'quays' => $count_quays,
			'lines' => $count_lines,
			'bus_lines' => $count_bus_lines,
			'boat_lines' => $count_boat_lines,
			'stop_lines' => $count_stop_lines,
			'stop_line_patterns' => $count_stop_line_patterns,
			'journeys' => $journey_count,
			'stop_offsets' => $count_stop_offsets,
			'route_shapes' => $count_route_shapes,
			'notices' => $count_notices,
			'notice_assignments' => $count_notice_assignments,
		);
	}

	private static function parse_netex_line(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'line_ref' => (string) $reader->getAttribute('id'),
			'public_code' => '',
			'line_name' => '',
			'colour' => '',
			'text_colour' => '',
			'transport_mode' => '',
		);
		$in_presentation = false;

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'Line') {
				break;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'Presentation') {
				$in_presentation = true;
				continue;
			}

			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'Presentation') {
				$in_presentation = false;
				continue;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'Name' && $data['line_name'] === '') {
				$data['line_name'] = trim($reader->readString());
			} elseif ($reader->localName === 'PublicCode' && $data['public_code'] === '') {
				$data['public_code'] = trim($reader->readString());
			} elseif ($reader->localName === 'TransportMode' && $data['transport_mode'] === '') {
				// Bepaalt de schifting tussen bus- en bootdiensten (o.a. voor
				// Ovalino Boot). NeTEx-bronnen die dit veld niet meeleveren
				// (de meeste busvervoerders) vallen terug op 'bus'.
				$data['transport_mode'] = strtolower(trim($reader->readString()));
			} elseif ($in_presentation && $reader->localName === 'Colour') {
				$data['colour'] = self::sanitize_hex($reader->readString());
			} elseif ($in_presentation && $reader->localName === 'TextColour') {
				$data['text_colour'] = self::sanitize_hex($reader->readString());
			}
		}

		if ($data['transport_mode'] === '') {
			$data['transport_mode'] = 'bus';
		}

		return $data;
	}

	private static function parse_netex_notice(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'notice_id' => (string) $reader->getAttribute('id'),
			'notice_text' => '',
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'Notice') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'Text' && $data['notice_text'] === '') {
				$data['notice_text'] = trim($reader->readString());
			}
		}

		return $data;
	}

	private static function parse_netex_notice_assignment(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'notice_ref' => '',
			'noticed_object_ref' => '',
			'name_of_ref_class' => '',
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'NoticeAssignment') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'NoticeRef') {
				$data['notice_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'NoticedObjectRef') {
				$data['noticed_object_ref'] = trim((string) $reader->getAttribute('ref'));
				$data['name_of_ref_class'] = trim((string) $reader->getAttribute('nameOfRefClass'));
			}
		}

		return $data;
	}

	private static function parse_destination_display(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'ref' => (string) $reader->getAttribute('id'),
			'text' => '',
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'DestinationDisplay') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if (($reader->localName === 'FrontText' || $reader->localName === 'Name') && $data['text'] === '') {
				$data['text'] = trim($reader->readString());
			} elseif ($reader->localName === 'SideText' && $data['text'] === '') {
				$data['text'] = trim($reader->readString());
			}
		}

		return $data;
	}

	private static function parse_scheduled_stop(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'scheduled_stop_point_ref' => (string) $reader->getAttribute('id'),
			'user_stop_code' => '',
			'stop_name' => '',
			'stop_area_ref' => '',
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'ScheduledStopPoint') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'Name' && $data['stop_name'] === '') {
				$data['stop_name'] = trim($reader->readString());
			} elseif ($reader->localName === 'PrivateCode' && $reader->getAttribute('type') === 'UserStopCode') {
				$data['user_stop_code'] = trim($reader->readString());
			} elseif ($reader->localName === 'StopAreaRef') {
				$data['stop_area_ref'] = trim((string) $reader->getAttribute('ref'));
			}
		}

		return $data;
	}

	private static function parse_route(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'route_ref' => (string) $reader->getAttribute('id'),
			'line_ref' => '',
			'direction_type' => '',
			'link_refs' => array(),
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'Route') {
				break;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'LineRef') {
				$data['line_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'DirectionType') {
				// Sommige NeTEx-bronnen (o.a. de WPD-veerdiensten) zetten
				// <DirectionType> op de Route in plaats van op de
				// ServiceJourneyPattern. Dit vangen we hier op als fallback,
				// zodat inbound/outbound alsnog correct bepaald wordt.
				$data['direction_type'] = trim($reader->readString());
			} elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'OnwardRouteLinkRef') {
				$link_ref = trim((string) $reader->getAttribute('ref'));
				if ($link_ref !== '') {
					$data['link_refs'][] = $link_ref;
				}
			}
		}

		return $data;
	}

	private static function parse_route_link(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'route_link_ref' => (string) $reader->getAttribute('id'),
			'geometry' => '',
		);
		$coordinates = array();
		$has_invalid_coordinate = false;

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'RouteLink') {
				break;
			}
			if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'posList') {
				continue;
			}

			$dimension = (int) $reader->getAttribute('srsDimension');
			if ($dimension === 0) {
				$dimension = (int) $reader->getAttribute('dimension');
			}
			if ($dimension !== 0 && $dimension !== 2) {
				$has_invalid_coordinate = true;
				$reader->readString();
				continue;
			}

			$values = preg_split('/[\s,]+/', trim($reader->readString()), -1, PREG_SPLIT_NO_EMPTY);
			if (count($values) % 2 !== 0) {
				$has_invalid_coordinate = true;
			}
			for ($index = 0; $index + 1 < count($values); $index += 2) {
				if (!is_numeric($values[$index]) || !is_numeric($values[$index + 1])) {
					$has_invalid_coordinate = true;
					continue;
				}
				$x = (float) $values[$index];
				$y = (float) $values[$index + 1];
				if ($x < 100000 || $x > 300000 || $y < 300000 || $y > 650000) {
					$has_invalid_coordinate = true;
					continue;
				}
				$point = self::rd_to_wgs84($x, $y);
				if ($point['lat'] != 0.0 && $point['lon'] != 0.0) {
					$coordinates[] = array($point['lat'], $point['lon']);
				}
			}
		}

		if (!$has_invalid_coordinate && count($coordinates) >= 2) {
			$data['geometry'] = self::encode_import_blob($coordinates);
		}
		return $data;
	}

	private static function parse_availability_condition(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'availability_ref' => (string) $reader->getAttribute('id'),
			'from_date' => '',
			'to_date' => '',
			'valid_day_bits' => '',
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'AvailabilityCondition') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'FromDate') {
				$data['from_date'] = self::date_part($reader->readString());
			} elseif ($reader->localName === 'ToDate') {
				$data['to_date'] = self::date_part($reader->readString());
			} elseif ($reader->localName === 'ValidDayBits') {
				$data['valid_day_bits'] = preg_replace('/[^01]/', '', $reader->readString());
			}
		}

		if ($data['from_date'] === '') {
			$data['from_date'] = '1970-01-01';
		}
		if ($data['to_date'] === '') {
			$data['to_date'] = $data['from_date'];
		}

		return $data;
	}

	private static function parse_time_demand_type(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'time_demand_type_ref' => (string) $reader->getAttribute('id'),
			'run_times' => array(),
			'wait_times' => array(),
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'TimeDemandType') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'JourneyRunTime') {
				$run_time = self::parse_journey_run_time($reader);
				if (!empty($run_time['timing_link_ref'])) {
					$data['run_times'][$run_time['timing_link_ref']] = $run_time['seconds'];
				}
			} elseif ($reader->localName === 'JourneyWaitTime') {
				$wait_time = self::parse_journey_wait_time($reader);
				if (!empty($wait_time['scheduled_stop_point_ref'])) {
					$data['wait_times'][$wait_time['scheduled_stop_point_ref']] = $wait_time['seconds'];
				}
			}
		}

		return $data;
	}

	private static function parse_journey_run_time(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'timing_link_ref' => '',
			'seconds' => 0,
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'JourneyRunTime') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'TimingLinkRef') {
				$data['timing_link_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'RunTime') {
				$data['seconds'] = self::duration_to_seconds($reader->readString());
			}
		}

		return $data;
	}

	private static function parse_journey_wait_time(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'scheduled_stop_point_ref' => '',
			'seconds' => 0,
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'JourneyWaitTime') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'ScheduledStopPointRef') {
				$data['scheduled_stop_point_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'WaitTime') {
				$data['seconds'] = self::duration_to_seconds($reader->readString());
			}
		}

		return $data;
	}

	private static function parse_service_journey(XMLReader $reader) {
		$depth = $reader->depth;
		$data = array(
			'journey_ref' => (string) $reader->getAttribute('id'),
			// Het korte, publieke ritnummer (bv. "7615"). BISON/NeTEx-exports
			// zetten dit in <privateCodes><PrivateCode type="JourneyNumber">
			// binnen het ServiceJourney-element - zo levert EBS het ook aan
			// (geverifieerd in de meegestuurde export). Dit is dezelfde naam
			// als het "JourneyNumber"-veld in de live KV78turbo-feed, dus dit
			// is de bedoelde, robuuste sleutel om op te matchen - in plaats
			// van te gokken op de opbouw van het lange journey_ref/id.
			'journey_number' => '',
			'service_journey_pattern_ref' => '',
			'time_demand_type_ref' => '',
			'availability_ref' => '',
			'departure_seconds' => 0,
		);

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'ServiceJourney') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'AvailabilityConditionRef' && $data['availability_ref'] === '') {
				$data['availability_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'DepartureTime') {
				$data['departure_seconds'] = self::time_to_seconds($reader->readString());
			} elseif ($reader->localName === 'ServiceJourneyPatternRef') {
				$data['service_journey_pattern_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'TimeDemandTypeRef') {
				$data['time_demand_type_ref'] = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'PrivateCode' && $data['journey_number'] === '') {
				$code_type = trim((string) $reader->getAttribute('type'));
				$code_value = trim((string) $reader->readString());
				if ($code_type === 'JourneyNumber' && $code_value !== '') {
					$data['journey_number'] = $code_value;
				}
			}
		}

		return $data;
	}

	private static function build_stop_offsets(array $pattern, array $time_demand_type, $line_ref) {
		$rows = array();
		$offset = 0;
		$index = 0;
		$run_times = isset($time_demand_type['run_times']) ? $time_demand_type['run_times'] : array();
		$wait_times = isset($time_demand_type['wait_times']) ? $time_demand_type['wait_times'] : array();
		$time_demand_type_ref = isset($time_demand_type['time_demand_type_ref']) ? $time_demand_type['time_demand_type_ref'] : '';
		if (empty($run_times) && !empty($time_demand_type['run_times_blob'])) {
			$run_times = self::decode_import_blob($time_demand_type['run_times_blob']);
		}
		if (empty($wait_times) && !empty($time_demand_type['wait_times_blob'])) {
			$wait_times = self::decode_import_blob($time_demand_type['wait_times_blob']);
		}
		$stop_points = isset($pattern['stop_points']) ? $pattern['stop_points'] : array();
		if (empty($stop_points) && !empty($pattern['stop_points_blob'])) {
			$stop_points = self::decode_import_blob($pattern['stop_points_blob']);
		}

		if (empty($pattern['pattern_ref']) || $time_demand_type_ref === '' || empty($stop_points)) {
			return $rows;
		}

		foreach ($stop_points as $point) {
			$scheduled_stop_point_ref = isset($point['scheduled_stop_point_ref']) ? $point['scheduled_stop_point_ref'] : '';
			if ($index > 0 && $scheduled_stop_point_ref !== '' && isset($wait_times[$scheduled_stop_point_ref])) {
				$offset += (int) $wait_times[$scheduled_stop_point_ref];
			}

			$for_boarding = !empty($point['for_boarding']) ? 1 : 0;
			$for_alighting = !empty($point['for_alighting']) ? 1 : 0;
			$order = !empty($point['order']) ? (int) $point['order'] : ($index + 1);

			if ($scheduled_stop_point_ref !== '' && ($for_boarding || $for_alighting)) {
				$rows[] = array(
					'service_journey_pattern_ref' => $pattern['pattern_ref'],
					'time_demand_type_ref' => $time_demand_type_ref,
					'scheduled_stop_point_ref' => $scheduled_stop_point_ref,
					'line_ref' => $line_ref,
					'direction_type' => isset($pattern['direction_type']) ? $pattern['direction_type'] : '',
					'offset_seconds' => $offset,
					'stop_order' => $order,
					'for_boarding' => $for_boarding,
					'for_alighting' => $for_alighting,
				);
			}

			$onward_timing_link_ref = isset($point['onward_timing_link_ref']) ? $point['onward_timing_link_ref'] : '';
			if ($onward_timing_link_ref !== '' && isset($run_times[$onward_timing_link_ref])) {
				$offset += (int) $run_times[$onward_timing_link_ref];
			}
			$index++;
		}

		return $rows;
	}

	private static function parse_service_journey_pattern(XMLReader $reader, array $route_to_line, array $destination_displays) {
		$depth = $reader->depth;
		$pattern_ref = (string) $reader->getAttribute('id');
		$route_ref = '';
		$pattern_destination_ref = '';
		$direction_type = '';
		$rows = array();
		$points = array();

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'ServiceJourneyPattern') {
				break;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'RouteRef') {
				$route_ref = trim((string) $reader->getAttribute('ref'));
				continue;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'DirectionType') {
				$direction_type = trim($reader->readString());
				continue;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'DestinationDisplayRef' && $pattern_destination_ref === '') {
				$pattern_destination_ref = trim((string) $reader->getAttribute('ref'));
				continue;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'StopPointInJourneyPattern') {
				$point = self::parse_stop_point_in_journey_pattern($reader, $route_ref, $pattern_destination_ref, $route_to_line, $destination_displays);
				if (!empty($point)) {
					if (!empty($point['for_boarding'])) {
						$rows[] = array(
							'scheduled_stop_point_ref' => $point['scheduled_stop_point_ref'],
							'line_ref' => $point['line_ref'],
							'direction_type' => $direction_type,
							'destination' => $point['destination'],
						);
					}
					$point['direction_type'] = $direction_type;
					$points[] = $point;
				}
			}
		}

		return array(
			'pattern_ref' => $pattern_ref,
			'route_ref' => $route_ref,
			'direction_type' => $direction_type,
			'stop_lines' => $rows,
			'points' => $points,
		);
	}

	private static function parse_service_journey_pattern_raw(XMLReader $reader) {
		$depth = $reader->depth;
		$pattern_ref = (string) $reader->getAttribute('id');
		$route_ref = '';
		$pattern_destination_ref = '';
		$direction_type = '';
		$stop_points = array();

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'ServiceJourneyPattern') {
				break;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'RouteRef') {
				$route_ref = trim((string) $reader->getAttribute('ref'));
				continue;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'DirectionType') {
				$direction_type = trim($reader->readString());
				continue;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'DestinationDisplayRef' && $pattern_destination_ref === '') {
				$pattern_destination_ref = trim((string) $reader->getAttribute('ref'));
				continue;
			}

			if ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->localName, array('StopPointInJourneyPattern', 'TimingPointInJourneyPattern'), true)) {
				$stop_points[] = self::parse_stop_point_in_journey_pattern_raw($reader);
			}
		}

		return array(
			'pattern_ref' => $pattern_ref,
			'route_ref' => $route_ref,
			'direction_type' => $direction_type,
			'pattern_destination_ref' => $pattern_destination_ref,
			'stop_points' => $stop_points,
		);
	}

	private static function parse_stop_point_in_journey_pattern_raw(XMLReader $reader) {
		$depth = $reader->depth;
		$element_name = $reader->localName;
		$scheduled_stop_point_ref = '';
		$destination_ref = '';
		$for_boarding = true;
		$for_alighting = true;
		$onward_timing_link_ref = '';
		$order = (int) $reader->getAttribute('order');

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === $element_name) {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'ScheduledStopPointRef') {
				$scheduled_stop_point_ref = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'DestinationDisplayRef') {
				$destination_ref = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'OnwardTimingLinkRef') {
				$onward_timing_link_ref = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'ForBoarding') {
				$for_boarding = strtolower(trim($reader->readString())) !== 'false';
			} elseif ($reader->localName === 'ForAlighting') {
				$for_alighting = strtolower(trim($reader->readString())) !== 'false';
			}
		}

		return array(
			'scheduled_stop_point_ref' => $scheduled_stop_point_ref,
			'destination_ref' => $destination_ref,
			'for_boarding' => $for_boarding,
			'for_alighting' => $for_alighting,
			'onward_timing_link_ref' => $onward_timing_link_ref,
			'order' => $order,
		);
	}

	private static function parse_stop_point_in_journey_pattern(XMLReader $reader, $route_ref, $pattern_destination_ref, array $route_to_line, array $destination_displays) {
		$depth = $reader->depth;
		$scheduled_stop_point_ref = '';
		$destination_ref = '';
		$for_boarding = true;
		$onward_timing_link_ref = '';

		while ($reader->read()) {
			if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth && $reader->localName === 'StopPointInJourneyPattern') {
				break;
			}

			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}

			if ($reader->localName === 'ScheduledStopPointRef') {
				$scheduled_stop_point_ref = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'DestinationDisplayRef') {
				$destination_ref = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'OnwardTimingLinkRef') {
				$onward_timing_link_ref = trim((string) $reader->getAttribute('ref'));
			} elseif ($reader->localName === 'ForBoarding') {
				$for_boarding = strtolower(trim($reader->readString())) !== 'false';
			}
		}

		if ($scheduled_stop_point_ref === '' || $route_ref === '' || empty($route_to_line[$route_ref])) {
			return array();
		}

		$line_ref = $route_to_line[$route_ref];
		$destination_display_ref = $destination_ref ? $destination_ref : $pattern_destination_ref;
		$destination = '';
		if ($destination_display_ref !== '' && isset($destination_displays[$destination_display_ref])) {
			$destination = $destination_displays[$destination_display_ref];
		}

		return array(
			'scheduled_stop_point_ref' => $scheduled_stop_point_ref,
			'line_ref' => $line_ref,
			'destination' => $destination,
			'for_boarding' => $for_boarding,
			'onward_timing_link_ref' => $onward_timing_link_ref,
		);
	}

	private static function normalize_quay_code($value) {

	$value = trim((string) $value);

	if ($value === '') {
		return '';
	}

	// Reeds correcte Q-code
	if (preg_match('/^[A-Z]{2}:Q:/', $value)) {
		return $value;
	}

	// NL:CHB:Quay:12345 -> NL:Q:12345
	if (preg_match('/^([A-Z]{2}):CHB:Quay:(.+)$/', $value, $matches)) {
		return $matches[1] . ':Q:' . $matches[2];
	}

	// Oude variant zonder landcode
	if (preg_match('/^CHB:Quay:(.+)$/', $value, $matches)) {
		return 'NL:Q:' . $matches[1];
	}

	return $value;
}

	private static function date_part($value) {
		$value = trim((string) $value);
		if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches)) {
			return $matches[1];
		}
		return '';
	}

	private static function clean_destination_text($value) {
		$value = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
		$value = trim(preg_replace('/[\s\p{Z}]+/u', ' ', $value));
		if ($value === '') {
			return '';
		}

		$cleaned = preg_replace('/\s+via(?:\s+.*)?$/i', '', $value);
		$cleaned = preg_replace('/\s+niet(?:\s+.*)?$/i', '', $value);
		$cleaned = trim((string) $cleaned);

		return $cleaned !== '' ? $cleaned : $value;
	}

	private static function duration_to_seconds($value) {
		$value = strtoupper(trim((string) $value));
		if ($value === '') {
			return 0;
		}

		if (!preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $value, $matches)) {
			return 0;
		}

		$days = isset($matches[1]) && $matches[1] !== '' ? (int) $matches[1] : 0;
		$hours = isset($matches[2]) && $matches[2] !== '' ? (int) $matches[2] : 0;
		$minutes = isset($matches[3]) && $matches[3] !== '' ? (int) $matches[3] : 0;
		$seconds = isset($matches[4]) && $matches[4] !== '' ? (int) $matches[4] : 0;

		return ($days * DAY_IN_SECONDS) + ($hours * HOUR_IN_SECONDS) + ($minutes * MINUTE_IN_SECONDS) + $seconds;
	}

	private static function time_to_seconds($value) {
		$value = trim((string) $value);
		if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $value, $matches)) {
			return 0;
		}

		$hours = (int) $matches[1];
		$minutes = (int) $matches[2];
		$seconds = isset($matches[3]) ? (int) $matches[3] : 0;

		return ($hours * HOUR_IN_SECONDS) + ($minutes * MINUTE_IN_SECONDS) + $seconds;
	}

	private static function sanitize_hex($value) {
		$value = strtoupper(trim((string) $value));
		$value = ltrim($value, '#');
		if (!preg_match('/^[0-9A-F]{6}$/', $value)) {
			return '';
		}
		return '#' . $value;
	}

	public static function render_shortcode_safely($atts) {
		try {
			return self::render_shortcode($atts);
		} catch (Throwable $exception) {
			error_log('OVHI shortcode error: ' . $exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine());
			return '<p class="ovhi-error">Actuele vertrektijden zijn tijdelijk niet beschikbaar.</p>';
		}
	}

	public static function render_shortcode($atts) {
		global $wpdb;

		$atts = shortcode_atts(
			array(
				'stopplace' => '',
				'stopplaces' => '',
				'quay' => '',
				'quays' => '',
				'user_stop' => '',
				'user_stops' => '',
				'station' => '',
				'stations' => '',
				'departures_url' => '',
				'schedule_url' => '',
				'train_schedule_url' => '',
				'boat_schedule_url' => '',
			),
			$atts,
			'ov_halte'
		);
		$schedule_base_url = trim((string) $atts['schedule_url']);
		if ($schedule_base_url === '') {
			$schedule_base_url = home_url('/dienstregeling/');
		}
		$train_schedule_base_url = trim((string) $atts['train_schedule_url']);
		if ($train_schedule_base_url === '') {
			$train_schedule_base_url = home_url('/treindienstregeling/');
		}
		$boat_schedule_base_url = trim((string) $atts['boat_schedule_url']);
		if ($boat_schedule_base_url === '') {
			$boat_schedule_base_url = home_url('/veerdienstregeling/');
		}

		$station_codes = array_merge(
			self::split_codes($atts['station']),
			self::split_codes($atts['stations'])
		);
		$station_codes = array_values(
			array_unique(
				array_filter(
					array_map(
						function ($code) {
							return strtolower(trim((string) $code));
						},
						$station_codes
					)
				)
			)
		);

		$train_items = self::find_train_departure_items($station_codes, $train_schedule_base_url, 9);

		$quay_codes = array();
		$quay_inputs = array_merge(
			self::split_codes($atts['quay']),
			self::split_codes($atts['quays'])
		);
		foreach ($quay_inputs as $quay_input) {
			$quay_codes[] = self::normalize_quay_code($quay_input);
		}

		$stopplace_inputs = array_merge(
			self::split_codes($atts['stopplace']),
			self::split_codes($atts['stopplaces'])
		);
		foreach ($stopplace_inputs as $stopplace_input) {
			$normalized_stopplace = self::normalize_stopplace_code($stopplace_input);
			$found_quays = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT quay_code FROM ' . self::table('quays') . ' WHERE stopplace_code = %s',
					$normalized_stopplace
				)
			);
			if (!empty($found_quays)) {
				$quay_codes = array_merge($quay_codes, $found_quays);
			}
		}

		$user_stop_inputs = array_merge(
			self::split_codes($atts['user_stop']),
			self::split_codes($atts['user_stops'])
		);
		foreach ($user_stop_inputs as $user_stop_input) {
			$user_stop_code = sanitize_text_field($user_stop_input);
			$scheduled_stop_refs = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT scheduled_stop_point_ref FROM ' . self::table('scheduled_stops') . ' WHERE user_stop_code = %s',
					$user_stop_code
				)
			);
			if (empty($scheduled_stop_refs)) {
				continue;
			}

			foreach ($scheduled_stop_refs as $scheduled_stop_ref) {
				$quay_code = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT quay_code FROM ' . self::table('assignments') . ' WHERE scheduled_stop_point_ref = %s LIMIT 1',
						$scheduled_stop_ref
					)
				);
				if ($quay_code) {
					$quay_codes[] = $quay_code;
				}
			}
		}

		$quay_codes = array_values(array_unique(array_filter($quay_codes)));

		$items = array();
		if (!empty($quay_codes)) {
		$placeholders = implode(',', array_fill(0, count($quay_codes), '%s'));
		$scheduled_stop_refs = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT scheduled_stop_point_ref FROM ' . self::table('assignments') . " WHERE quay_code IN ($placeholders)",
				$quay_codes
			)
		);
		$scheduled_stop_refs = array_values(array_unique(array_filter($scheduled_stop_refs)));

		// Haal perron/quay info op via scheduled_stops — exact dezelfde methode als Ovalino Map.
		// stop_name bevat het perron als: "Haltenaam (Perron A)" terwijl stopplace_name alleen "Haltenaam" is.
		$quays_data = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.quay_code, sp.stopplace_name, MAX(ss.stop_name) as stop_name
				 FROM " . self::table('quays') . " q
				 LEFT JOIN " . self::table('stopplaces') . " sp ON sp.stopplace_code = q.stopplace_code
				 LEFT JOIN " . self::table('assignments') . " ass ON ass.quay_code = q.quay_code
				 LEFT JOIN " . self::table('scheduled_stops') . " ss ON ss.scheduled_stop_point_ref = ass.scheduled_stop_point_ref
				 WHERE q.quay_code IN ($placeholders)
				 GROUP BY q.quay_code",
				$quay_codes
			),
			ARRAY_A
		);
		$platform_by_quay = array();
		if (!empty($quays_data)) {
			foreach ($quays_data as $qd) {
				$sp_name = isset($qd['stopplace_name']) ? trim($qd['stopplace_name']) : '';
				$stop_name = isset($qd['stop_name']) ? trim($qd['stop_name']) : '';
				// Alleen extractie als stop_name verschilt van stopplace_name — precies zoals Ovalino Map
				if ($stop_name !== '' && strtolower($stop_name) !== strtolower($sp_name)) {
					$plat = self::extract_platform_from_quay_name($stop_name, $sp_name);
					if ($plat !== '') {
						$platform_by_quay[$qd['quay_code']] = $plat;
					}
				}
			}
		}

		$query = "
			SELECT sl.quay_code, sl.line_ref, sl.direction_type, sl.destination, l.public_code, l.line_name, l.colour, l.text_colour, l.transport_mode
			FROM " . self::table('stop_lines') . " sl
			INNER JOIN " . self::table('lines') . " l ON l.line_ref = sl.line_ref
			WHERE sl.quay_code IN ($placeholders)
		";

		$rows = $wpdb->get_results($wpdb->prepare($query, $quay_codes), ARRAY_A);
		if (!empty($rows)) {
		foreach ($rows as $row) {
			$key = $row['line_ref'] . '|' . $row['direction_type'];
			if (!isset($items[$key])) {
				$items[$key] = array(
					'line_ref' => $row['line_ref'],
					'public_code' => $row['public_code'],
					'line_name' => $row['line_name'],
					'direction_type' => $row['direction_type'],
					'colour' => $row['colour'],
					'text_colour' => $row['text_colour'],
					'transport_mode' => isset($row['transport_mode']) ? $row['transport_mode'] : 'bus',
					'quay_code' => $row['quay_code'],
					'destinations' => array(),
				);
			}
			$row_destination = self::clean_destination_text($row['destination']);
			if (!isset($items[$key]['destinations'][$row_destination])) {
				$items[$key]['destinations'][$row_destination] = 0;
			}
			$items[$key]['destinations'][$row_destination]++;
		}

		foreach ($items as $key => $item) {
			$fallback_destination = self::pick_primary_destination($item['destinations'], $item['line_name']);
			$items[$key]['destination'] = self::pick_operational_day_destination(
				$quay_codes,
				$item['line_ref'],
				$item['direction_type'],
				$fallback_destination
			);
			$items[$key]['departures'] = self::find_next_departures(
				$scheduled_stop_refs,
				$item['line_ref'],
				$item['direction_type'],
				2
			);
			$platform = '';
			if (isset($item['quay_code']) && !empty($platform_by_quay[$item['quay_code']])) {
				$platform = $platform_by_quay[$item['quay_code']];
			}
			if ($platform !== '') {
				$items[$key]['platform'] = $platform;
			}
			$is_boat = isset($item['transport_mode']) && $item['transport_mode'] === 'water';
			if ($is_boat) {
				// Bootdiensten (Ovalino Boot) tonen 'Veer' als badge in plaats van
				// het lijnnummer, en linken naar de veerdienstregeling i.p.v. de
				// gewone busdienstregeling. Zonder eigen lijnkleur (zoals bij de
				// WPD-veerdiensten) valt de badge terug op dezelfde standaardkleur
				// als Ovalino Boot.
				$items[$key]['public_code'] = 'Veer';
				if (empty($items[$key]['colour'])) {
					$items[$key]['colour'] = '#861121';
				}
				$items[$key]['schedule_url'] = self::build_boat_schedule_url(
					$boat_schedule_base_url,
					$item['line_ref'],
					$item['direction_type']
				);
			} else {
				$items[$key]['schedule_url'] = self::build_schedule_url(
					$schedule_base_url,
					$item['line_ref'],
					$item['direction_type']
				);
			}
		}

				$items = array_values($items);
				usort($items, array(__CLASS__, 'sort_line_items'));
			}
		}

		// Schifting tussen bus- en bootdiensten (o.a. voor Ovalino Boot),
		// zodat ze onder een eigen kopje worden getoond in plaats van
		// vermengd met de reguliere bussen.
		$bus_items = array();
		$boat_items = array();
		foreach ($items as $item) {
			if (isset($item['transport_mode']) && $item['transport_mode'] === 'water') {
				$boat_items[] = $item;
			} else {
				$bus_items[] = $item;
			}
		}

		if (empty($train_items) && empty($bus_items) && empty($boat_items)) {
			return '';
		}

		self::enqueue_frontend_style();

		ob_start();
		?>
		<div class="ovhi-list">
			<?php if (!empty($train_items) || !empty($bus_items)) : ?>
				<div class="ovhi-ground-transport">
					<?php if (!empty($train_items)) : ?>
						<section class="ovhi-service-group">
							<div class="ovhi-heading">Eerstvolgende geplande treinen</div>
							<?php echo self::render_departure_items($train_items); ?>
						</section>
					<?php endif; ?>
					<?php if (!empty($bus_items)) : ?>
						<section class="ovhi-service-group">
							<div class="ovhi-heading">Eerstvolgende geplande bussen</div>
							<?php echo self::render_departure_items($bus_items); ?>
						</section>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if (!empty($boat_items)) : ?>
				<div class="ovhi-heading">Eerstvolgende geplande boten</div>
				<?php echo self::render_departure_items($boat_items); ?>
			<?php endif; ?>
			<?php if (!empty($atts['departures_url'])) : ?>
				<p class="ovhi-link-spacer"></p>
				<div class="ovhi-item ovhi-item-link">
					<a class="ovhi-departures-link" data-analytics-event="actual_departures_click" href="<?php echo esc_url($atts['departures_url']); ?>">Actuele vertrektijden</a>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function find_train_departure_items(array $station_codes, $train_schedule_base_url, $limit = 9) {
		if (empty($station_codes) || !class_exists('OV_Trein_Dienstregeling') || !OV_Trein_Dienstregeling::is_data_available()) {
			return array();
		}

		$items = array();
		$limit = max(1, (int) $limit);
		foreach ($station_codes as $station_code) {
			$station_items = OV_Trein_Dienstregeling::find_next_departures_at_station(
				$station_code,
				$limit,
				$train_schedule_base_url
			);
			foreach ($station_items as $item) {
				$items[] = self::enrich_train_departure_from_ns_api($item, $station_code);
				if (count($items) >= $limit) {
					return $items;
				}
			}
		}

		return $items;
	}

	public static function enrich_train_departure_for_external_display(array $item, $station_code) {
		return self::enrich_train_departure_from_ns_api($item, $station_code);
	}

	private static function normalize_ns_station_code($station_code) {
		$station_code = trim((string) $station_code);
		return $station_code === '' ? '' : ucfirst(strtolower($station_code));
	}

	private static function parse_ns_virtual_train_datetime_input($datetime_input) {
		$datetime_input = trim((string) $datetime_input);
		if ($datetime_input === '') {
			return false;
		}

		try {
			$datetime = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $datetime_input, wp_timezone());
			$errors = DateTimeImmutable::getLastErrors();
			if (!$datetime || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
				return false;
			}
			return $datetime;
		} catch (Exception $exception) {
			return false;
		}
	}

	private static function format_ns_virtual_train_datetime($timestamp) {
		$datetime = new DateTimeImmutable('@' . (int) $timestamp);
		return $datetime->setTimezone(wp_timezone())->format('Y-m-d\\TH:i');
	}

	private static function enrich_train_departure_from_ns_api(array $item, $station_code) {
		$settings = self::get_live_delay_settings();
		$api_key = isset($settings['ns_virtual_train_api_key']) ? trim((string) $settings['ns_virtual_train_api_key']) : '';
		if ($api_key === '') {
			return $item;
		}

		$departure = isset($item['popup_departure']) && is_array($item['popup_departure']) ? $item['popup_departure'] : array();
		if (!empty($departure['is_cancelled'])) {
			return $item;
		}
		$train_number = isset($departure['train_number']) ? trim((string) $departure['train_number']) : '';
		$timestamp = isset($departure['timestamp']) ? (int) $departure['timestamp'] : 0;
		$station_code = self::normalize_ns_station_code($station_code);
		if ($train_number === '' || !ctype_digit($train_number) || $station_code === '' || $timestamp <= 0) {
			return $item;
		}

		$station_uic_map = self::fetch_ns_station_uic_map($api_key);
		$station_uic = isset($station_uic_map[strtolower($station_code)]) ? $station_uic_map[strtolower($station_code)] : '';
		if ($station_uic === '') {
			$warning_key = 'ovhi_ns_station_uic_missing_v1_' . md5($api_key . '|' . strtolower($station_code));
			if (self::cache_get($warning_key) === false) {
				error_log('OVHI has no NS station UIC mapping for station code ' . $station_code . '.');
				self::cache_set($warning_key, 1, DAY_IN_SECONDS);
			}
		}
		$crowd_info = self::fetch_ns_train_crowd_forecast($train_number, $timestamp, $api_key, $station_uic);
		$cache_key = 'ovhi_ns_vt_train_v5_' . md5($train_number . '|' . $station_code . '|' . wp_date('Y-m-d', $timestamp));
		$train_info = self::cache_get($cache_key);
		if ($train_info === false) {
			$endpoint = 'https://gateway.apiportal.ns.nl/virtual-train-api/v1/trein/' . rawurlencode($train_number) . '/' . rawurlencode($station_code);
			$endpoint = add_query_arg(
				array(
					'dateTime' => self::format_ns_virtual_train_datetime($timestamp),
					'features' => 'zitplaats,drukte',
				),
				$endpoint
			);
			$response = wp_remote_get(
				$endpoint,
				array(
					'timeout' => 5,
					'sslverify' => true,
					'headers' => array(
						'Accept' => 'application/json',
						'Ocp-Apim-Subscription-Key' => $api_key,
					),
				)
			);
			$train_info = array();
			if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
				$decoded = json_decode(wp_remote_retrieve_body($response), true);
				if (is_array($decoded)) {
					if (isset($decoded['payload']) && is_array($decoded['payload'])) {
						$decoded = $decoded['payload'];
					}
					if (isset($decoded['treinen']) && is_array($decoded['treinen'])) {
						$decoded = $decoded['treinen'];
					}
					if (isset($decoded[0]) && is_array($decoded[0])) {
						$decoded = $decoded[0];
					}
					$train_info = $decoded;
				}
			}
			// Cache both hits and misses briefly to avoid repeating failed calls
			// on every page view when the NS API has no data for a departure.
			self::cache_set($cache_key, $train_info, 60);
		}

		if (!is_array($train_info) || empty($train_info)) {
			$item['virtual_train_details'] = array(
				'crowd' => $crowd_info,
				'seats' => null,
				'bicycle_spaces' => null,
				'facilities' => array(),
			);
			return $item;
		}

		$train_crowd = isset($train_info['crowdInfoResponse']) && is_scalar($train_info['crowdInfoResponse'])
			? self::normalize_ns_train_crowd($train_info['crowdInfoResponse'])
			: '';
		if ($train_crowd === '' && isset($train_info['drukteVoorspelling']) && is_array($train_info['drukteVoorspelling'])) {
			$train_crowd = self::normalize_ns_train_crowd(isset($train_info['drukteVoorspelling']['classification']) ? $train_info['drukteVoorspelling']['classification'] : '');
		}
		$car_crowd = '';
		$car_crowd_rank = 0;
		$ns_units = array();
		$unit_rows = isset($train_info['materieeldelen']) && is_array($train_info['materieeldelen'])
			? $train_info['materieeldelen']
			: array();
		if (empty($unit_rows) && isset($train_info['geplandeMaterieeldelen']) && is_array($train_info['geplandeMaterieeldelen'])) {
			$unit_rows = $train_info['geplandeMaterieeldelen'];
		}
		if (empty($unit_rows) && isset($train_info['treinDelen']) && is_array($train_info['treinDelen'])) {
			$unit_rows = $train_info['treinDelen'];
		}
		$seat_total = 0;
		$has_seat_data = false;
		$bicycle_space_total = 0;
		$has_bicycle_space_data = false;
		$train_facilities = array();
		foreach ($unit_rows as $unit) {
			if (!is_array($unit)) {
				continue;
			}
			$materieel_type = isset($unit['materieelType']) ? trim((string) $unit['materieelType']) : '';
			$unit_type = isset($unit['type']) ? trim((string) $unit['type']) : '';
			$number = isset($unit['materieelnummer']) ? trim((string) $unit['materieelnummer']) : '';
			if ($number !== '' && is_numeric($number) && (int) $number <= 0) {
				$number = '';
			}
			$image_name = self::get_ns_train_image_name($unit);
			$facilities = isset($unit['faciliteiten']) && is_array($unit['faciliteiten']) ? $unit['faciliteiten'] : array();
			$seating = isset($unit['zitplaatsen']) && is_array($unit['zitplaatsen']) ? $unit['zitplaatsen'] : array();
			$cars = isset($unit['bakken']) && is_array($unit['bakken']) ? $unit['bakken'] : array();
			foreach ($cars as $car) {
				if (!is_array($car) || !isset($car['drukte'])) {
					continue;
				}
				$car_classification = self::normalize_ns_train_crowd($car['drukte']);
				$car_rank = array_search($car_classification, array('Rustig', 'Gemiddeld', 'Druk'), true);
				if ($car_rank !== false && ($car_rank + 1) > $car_crowd_rank) {
					$car_crowd_rank = $car_rank + 1;
					$car_crowd = $car_classification;
				}
			}
			foreach (array('zitplaatsEersteKlas', 'zitplaatsTweedeKlas', 'klapstoelEersteKlas', 'klapstoelTweedeKlas') as $seat_key) {
				if (isset($seating[$seat_key]) && is_numeric($seating[$seat_key]) && (int) $seating[$seat_key] >= 0) {
					$seat_total += (int) $seating[$seat_key];
					$has_seat_data = true;
				}
			}
			if (isset($seating['fietsplekken']) && is_numeric($seating['fietsplekken']) && (int) $seating['fietsplekken'] >= 0) {
				$bicycle_space_total += (int) $seating['fietsplekken'];
				$has_bicycle_space_data = true;
			}
			foreach ($facilities as $facility) {
				if (is_string($facility) && trim($facility) !== '' && !in_array(trim($facility), $train_facilities, true)) {
					$train_facilities[] = trim($facility);
				}
			}
			$ns_units[] = array(
				'type' => $unit_type,
				'designation' => $materieel_type,
				'number' => $number,
				'accessible' => in_array('TOEGANKELIJK', $facilities, true) ? 'J' : 'N',
				'image_url' => $image_name !== '' ? self::get_ns_train_image_proxy_url($image_name) : '',
				'image_alt' => trim($unit_type . ' ' . $materieel_type . ($number !== '' ? ' ' . $number : '')),
			);
		}

		if ($crowd_info === '') {
			$crowd_info = $train_crowd !== '' ? $train_crowd : $car_crowd;
		}
		$item['virtual_train_details'] = array(
			'crowd' => $crowd_info,
			'seats' => $has_seat_data ? $seat_total : null,
			'bicycle_spaces' => $has_bicycle_space_data ? $bicycle_space_total : null,
			'facilities' => array_values($train_facilities),
		);

		if (!empty($ns_units)) {
			$previous_units = isset($item['composition']) && is_array($item['composition']) ? $item['composition'] : array();
			foreach ($ns_units as $index => &$ns_unit) {
				$previous = isset($previous_units[$index]) && is_array($previous_units[$index]) ? $previous_units[$index] : array();
				foreach (array('type', 'designation', 'number', 'accessible') as $field) {
					if (empty($ns_unit[$field]) && !empty($previous[$field])) {
						$ns_unit[$field] = (string) $previous[$field];
					}
				}
			}
			unset($ns_unit);
			$item['composition'] = $ns_units;
			if (empty($item['train_type']) && !empty($train_info['type'])) {
				$item['train_type'] = (string) $train_info['type'];
			}
		}
		return $item;
	}

	private static function fetch_ns_station_uic_map($api_key) {
		$cache_key = 'ovhi_ns_station_uic_map_v1_' . md5($api_key);
		$station_map = self::cache_get($cache_key);
		if ($station_map !== false) {
			return is_array($station_map) ? $station_map : array();
		}

		$response = wp_remote_get(
			'https://gateway.apiportal.ns.nl/reisinformatie-api/api/v2/stations?countryCodes=NL',
			array(
				'timeout' => 10,
				'sslverify' => true,
				'headers' => array(
					'Accept' => 'application/json',
					'Ocp-Apim-Subscription-Key' => $api_key,
				),
			)
		);
		$station_map = array();
		$cache_ttl = 10 * MINUTE_IN_SECONDS;
		if (is_wp_error($response)) {
			error_log('OVHI NS station UIC lookup failed: ' . $response->get_error_message());
		} else {
			$response_code = (int) wp_remote_retrieve_response_code($response);
			if ($response_code !== 200) {
				error_log('OVHI NS station UIC lookup returned HTTP ' . $response_code . '.');
			} else {
				$decoded = json_decode(wp_remote_retrieve_body($response), true);
				if (is_array($decoded)) {
					$stations = isset($decoded['payload']) && is_array($decoded['payload']) ? $decoded['payload'] : $decoded;
					if (isset($stations['stations']) && is_array($stations['stations'])) {
						$stations = $stations['stations'];
					}
					foreach ($stations as $station) {
						if (!is_array($station)) {
							continue;
						}
						$station_code = '';
						$station_uic = '';
						foreach ($station as $key => $value) {
							if (!is_scalar($value)) {
								continue;
							}
							$key = strtolower((string) $key);
							if (in_array($key, array('code', 'stationcode'), true)) {
								$station_code = trim((string) $value);
							} elseif (in_array($key, array('uiccode', 'stationuic', 'uic'), true)) {
								$station_uic = trim((string) $value);
							}
						}
						if ($station_code !== '' && $station_uic !== '' && ctype_digit($station_uic)) {
							$station_map[strtolower($station_code)] = $station_uic;
						}
					}
					if (!empty($station_map)) {
						$cache_ttl = 7 * DAY_IN_SECONDS;
					} else {
						error_log('OVHI NS station UIC lookup returned no station code/UIC pairs.');
					}
				} else {
					error_log('OVHI NS station UIC lookup returned invalid JSON.');
				}
			}
		}
		self::cache_set($cache_key, $station_map, $cache_ttl);
		return $station_map;
	}

	private static function fetch_ns_train_crowd_forecast($train_number, $timestamp, $api_key, $station_uic) {
		$service_date = wp_date('Y-m-d', (int) $timestamp);
		$cache_key = 'ovhi_ns_vt_prognose_v5_' . md5($train_number . '|' . $service_date . '|' . $station_uic);
		$classification = self::cache_get($cache_key);
		if ($classification !== false) {
			return (string) $classification;
		}

		$response = wp_remote_get(
			'https://gateway.apiportal.ns.nl/virtual-train-api/v1/prognose/' . rawurlencode((string) $train_number),
			array(
				'timeout' => 5,
				'sslverify' => true,
				'headers' => array(
					'Accept' => 'application/json',
					'Ocp-Apim-Subscription-Key' => $api_key,
				),
			)
		);
		$classification = '';
		if (is_wp_error($response)) {
			error_log('OVHI getPrognose request failed for train ' . $train_number . ': ' . $response->get_error_message());
		} else {
			$response_code = (int) wp_remote_retrieve_response_code($response);
			if ($response_code !== 200) {
				error_log('OVHI getPrognose returned HTTP ' . $response_code . ' for train ' . $train_number . '.');
			} else {
				$decoded = json_decode(wp_remote_retrieve_body($response), true);
				if (is_array($decoded)) {
					for ($depth = 0; $depth < 3; $depth++) {
						$unwrapped = false;
						foreach (array('payload', 'data', 'result') as $wrapper) {
							if (isset($decoded[$wrapper]) && is_array($decoded[$wrapper])) {
								$decoded = $decoded[$wrapper];
								$unwrapped = true;
								break;
							}
						}
						if (!$unwrapped) {
							break;
						}
					}
					if (isset($decoded['prognoses']) && is_array($decoded['prognoses'])) {
						foreach ($decoded['prognoses'] as $prognosis) {
							if (!is_array($prognosis)) {
								continue;
							}
							if ($station_uic === '' || !isset($prognosis['stationUic']) || trim((string) $prognosis['stationUic']) !== (string) $station_uic) {
								continue;
							}
							if (isset($prognosis['trainNumber']) && (string) $prognosis['trainNumber'] !== (string) $train_number) {
								continue;
							}
							if (isset($prognosis['date']) && (string) $prognosis['date'] !== $service_date) {
								continue;
							}
							$classification = self::normalize_ns_train_crowd(isset($prognosis['classification']) ? $prognosis['classification'] : '');
							if ($classification !== '') {
								break;
							}
						}
					} elseif (isset($decoded[0]) && is_array($decoded[0])) {
						$decoded = $decoded[0];
					}
					if ($classification === '') {
						foreach ($decoded as $key => $value) {
							if (strtolower((string) $key) === 'classification') {
								if (
									$station_uic !== ''
									&& isset($decoded['stationUic'])
									&& trim((string) $decoded['stationUic']) !== (string) $station_uic
								) {
									break;
								}
								$classification = self::normalize_ns_train_crowd($value);
								break;
							}
						}
					}
					if ($classification === '') {
						error_log('OVHI getPrognose response had no usable classification for train ' . $train_number . '; keys: ' . implode(',', array_map('strval', array_keys($decoded))) . '.');
					}
				} else {
					error_log('OVHI getPrognose returned invalid JSON for train ' . $train_number . '.');
				}
			}
		}
		self::cache_set($cache_key, $classification, MINUTE_IN_SECONDS);
		return $classification;
	}

	private static function normalize_ns_train_crowd($value) {
		if (!is_scalar($value)) {
			return '';
		}
		$classification = strtoupper(trim((string) preg_replace('/^.*classification\./i', '', (string) $value)));
		$labels = array(
			'LOW' => 'Rustig',
			'MEDIUM' => 'Gemiddeld',
			'HIGH' => 'Druk',
		);
		return isset($labels[$classification]) ? $labels[$classification] : '';
	}

	private static function get_ns_train_image_name(array $unit) {
		$candidates = array();
		if (!empty($unit['afbeelding']) && is_string($unit['afbeelding'])) {
			$candidates[] = $unit['afbeelding'];
		}
		if (!empty($unit['afbeeldingsSpecs']['imageUrl']) && is_string($unit['afbeeldingsSpecs']['imageUrl'])) {
			$candidates[] = $unit['afbeeldingsSpecs']['imageUrl'];
		}
		foreach ($candidates as $candidate) {
			$path = wp_parse_url($candidate, PHP_URL_PATH);
			$path = is_string($path) && $path !== '' ? $path : $candidate;
			if (strpos($path, '/images/') !== false) {
				$path = substr($path, strrpos($path, '/images/') + 8);
			} elseif (strpos($path, '/') !== false && preg_match('#/v1/images/([^?]+)$#i', $path, $matches)) {
				$path = $matches[1];
			}
			$image_name = trim(rawurldecode($path), '/');
			if ($image_name !== '' && !preg_match('/\.png$/i', $image_name)) {
				$image_name .= '.png';
			}
			if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]{0,159}(?:/[A-Za-z0-9][A-Za-z0-9._-]{0,159})?\.png$#i', $image_name)) {
				return $image_name;
			}
		}
		return '';
	}

	private static function get_ns_train_image_proxy_url($image_name) {
		$image_name = trim((string) $image_name, '/');
		$signature = hash_hmac('sha256', $image_name, wp_salt('auth'));
		return add_query_arg(
			array('image' => $image_name, 'signature' => $signature),
			rest_url('ovhi/v1/ns-image')
		);
	}

	public static function register_ns_virtual_train_image_route() {
		add_filter('rest_pre_serve_request', array(__CLASS__, 'serve_ns_virtual_train_image_response'), 10, 4);
		register_rest_route(
			'ovhi/v1',
			'/ns-image',
			array(
				'methods' => 'GET',
				'callback' => array(__CLASS__, 'serve_ns_virtual_train_image'),
				'permission_callback' => '__return_true',
				'args' => array(
					'image' => array('required' => true, 'sanitize_callback' => 'sanitize_text_field'),
					'signature' => array('required' => true, 'sanitize_callback' => 'sanitize_text_field'),
				),
			)
		);
	}

	public static function serve_ns_virtual_train_image_response($served, $result, $request, $server) {
		if (!is_object($request) || !method_exists($request, 'get_route') || $request->get_route() !== '/ovhi/v1/ns-image') {
			return $served;
		}
		if (!is_object($result) || !method_exists($result, 'get_data')) {
			return $served;
		}
		$image_data = $result->get_data();
		if (!is_string($image_data)) {
			return $served;
		}
		$status = method_exists($result, 'get_status') ? (int) $result->get_status() : 200;
		if (function_exists('status_header')) {
			status_header($status);
		}
		foreach ((array) $result->get_headers() as $name => $value) {
			header($name . ': ' . $value);
		}
		echo $image_data;
		return true;
	}

	public static function serve_ns_virtual_train_image($request) {
		$image_name = trim((string) $request->get_param('image'), '/');
		$signature = (string) $request->get_param('signature');
		$expected_signature = hash_hmac('sha256', $image_name, wp_salt('auth'));
		if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]{0,159}(?:/[A-Za-z0-9][A-Za-z0-9._-]{0,159})?\.png$#i', $image_name) || !hash_equals($expected_signature, $signature)) {
			return new WP_Error('ovhi_invalid_ns_image', 'Ongeldige afbeelding.', array('status' => 404));
		}

		$cache_key = 'ovhi_ns_vt_image_' . md5($image_name);
		$image_data = self::cache_get_binary($cache_key, WEEK_IN_SECONDS);
		if (!is_string($image_data) || $image_data === '') {
			$settings = self::get_live_delay_settings();
			$api_key = isset($settings['ns_virtual_train_api_key']) ? trim((string) $settings['ns_virtual_train_api_key']) : '';
			if ($api_key === '') {
				return new WP_Error('ovhi_ns_api_unconfigured', 'NS Virtual Train API is niet ingesteld.', array('status' => 503));
			}
			$image_path = implode('/', array_map('rawurlencode', explode('/', $image_name)));
			$response = wp_remote_get(
				'https://gateway.apiportal.ns.nl/virtual-train-api/v1/images/' . $image_path,
				array(
					'timeout' => 8,
					'sslverify' => true,
					'headers' => array(
						'Accept' => 'image/png',
						'Ocp-Apim-Subscription-Key' => $api_key,
					),
				)
			);
			if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
				return new WP_Error('ovhi_ns_image_unavailable', 'NS-treintekening is tijdelijk niet beschikbaar.', array('status' => 502));
			}
			$image_data = wp_remote_retrieve_body($response);
			$content_type = wp_remote_retrieve_header($response, 'content-type');
			if (!is_string($image_data) || $image_data === '' || (is_string($content_type) && stripos($content_type, 'image/png') === false)) {
				return new WP_Error('ovhi_ns_image_invalid', 'NS gaf geen PNG-afbeelding terug.', array('status' => 502));
			}
			self::cache_set_binary($cache_key, $image_data, WEEK_IN_SECONDS);
		}

		return new WP_REST_Response(
			$image_data,
			200,
			array(
				'Content-Type' => 'image/png',
				'Cache-Control' => 'public, max-age=604800',
				'X-Content-Type-Options' => 'nosniff',
				'X-Robots-Tag' => 'noindex, nofollow',
			)
		);
	}

	private static function render_departure_items(array $items) {
		ob_start();
		foreach ($items as $item) {
			$background = !empty($item['colour']) ? $item['colour'] : self::FALLBACK_COLOR;
			$text_color = self::resolve_text_colour($background, isset($item['text_colour']) ? $item['text_colour'] : '');
			$destination = !empty($item['destination']) ? $item['destination'] : (isset($item['line_name']) ? $item['line_name'] : '');
			$is_train_departure = !empty($item['popup_departure']) || (isset($item['transport_mode']) && $item['transport_mode'] === 'train');
			if ($is_train_departure) {
				$line_code = isset($item['line_code']) ? trim((string) $item['line_code']) : '';
				if ($line_code === '' && isset($item['public_code'])) {
					$line_code = trim((string) $item['public_code']);
				}
				if ($line_code !== '') {
					$destination = preg_replace('/^\s*' . preg_quote($line_code, '/') . '(?:\s+|$)/i', '', $destination, 1);
					$destination = ltrim($destination);
				}
			}
			$departure_text = !empty($item['departures']) ? ': ' . implode(' - ', $item['departures']) : '';
			$analytics_destination = wp_strip_all_tags($destination);
			$analytics_departure_times = !empty($item['departures']) ? implode(', ', array_map('wp_strip_all_tags', $item['departures'])) : '';
			$analytics_transport_mode = !empty($item['transport_mode']) ? $item['transport_mode'] : (!empty($item['popup_departure']) ? 'train' : 'bus');
			$analytics_direction = isset($item['direction']) ? $item['direction'] : (isset($item['direction_type']) ? $item['direction_type'] : (isset($item['popup_departure']['direction']) ? $item['popup_departure']['direction'] : ''));
			$analytics_service_ref = isset($item['line_ref']) ? $item['line_ref'] : (isset($item['direction']) ? $item['direction'] : (isset($item['popup_departure']['lineRef']) ? $item['popup_departure']['lineRef'] : ''));
			if (!empty($item['platform']) && !empty($item['departures']) && strpos($departure_text, 'ov-platform') === false) {
				$plat_label = $item['platform'];
				if (!preg_match('/^(?:perron)\b/i', $plat_label)) {
					$plat_label = 'perron ' . $plat_label;
				}
				$departure_text .= ' <span class="ov-platform" style="color: #555; margin-left: 6px;">' . esc_html($plat_label) . '</span>';
			}
			$schedule_url = !empty($item['schedule_url']) ? $item['schedule_url'] : '';
			$allowed_html = array(
				'span'   => array('class' => array(), 'style' => array(), 'title' => array()),
				'strong' => array(),
				'em'     => array(),
				's'      => array('style' => array()),
				'br'     => array(),
			);
			$destination_html = wp_kses($destination, $allowed_html);
			$departure_html = wp_kses($departure_text, $allowed_html);
			$composition = isset($item['composition']) && is_array($item['composition']) ? $item['composition'] : array();
			$composition_units = array();
			$all_units_accessible = !empty($composition);
			foreach ($composition as $unit) {
				if (!is_array($unit)) {
					continue;
				}
				$unit_type = isset($unit['type']) ? trim((string) $unit['type']) : '';
				$unit_designation = isset($unit['designation']) ? trim((string) $unit['designation']) : '';
				// MaterieelDeelID identifies the InfoPlus record; MaterieelNummer
				// is the physical unit number shown as the trainset number.
				$unit_number = isset($unit['number']) ? trim((string) $unit['number']) : '';
				$unit_label = trim(implode(' ', array_filter(
					array($unit_type, $unit_designation, $unit_number),
					function ($value) {
						return $value !== '';
					}
				)));
				if ($unit_label === '') {
					continue;
				}
				$composition_units[] = array(
					'label' => $unit_label,
					'image_url' => isset($unit['image_url']) ? trim((string) $unit['image_url']) : '',
					'image_alt' => isset($unit['image_alt']) ? trim((string) $unit['image_alt']) : $unit_label,
				);
				if (empty($unit['accessible']) || !in_array(strtoupper((string) $unit['accessible']), array('J', 'JA', 'Y', 'YES', 'TRUE', '1'), true)) {
					$all_units_accessible = false;
				}
			}
			if (empty($composition_units)) {
				$all_units_accessible = false;
			}
			$train_details = isset($item['virtual_train_details']) && is_array($item['virtual_train_details']) ? $item['virtual_train_details'] : array();
			$expected_crowd = isset($train_details['crowd']) && is_scalar($train_details['crowd']) ? trim((string) $train_details['crowd']) : '';
			?>
			<div class="ovhi-item">
				<a class="ovhi-badge" data-analytics-event="departure_schedule_click" data-analytics-line-or-connection="<?php echo esc_attr($item['public_code']); ?>" data-analytics-service-ref="<?php echo esc_attr($analytics_service_ref); ?>" data-analytics-destination="<?php echo esc_attr($analytics_destination); ?>" data-analytics-direction="<?php echo esc_attr($analytics_direction); ?>" data-analytics-transport-mode="<?php echo esc_attr($analytics_transport_mode); ?>" data-analytics-departure-times="<?php echo esc_attr($analytics_departure_times); ?>" href="<?php echo esc_url($schedule_url); ?>" style="background-color: <?php echo esc_attr($background); ?>; color: <?php echo esc_attr($text_color); ?>;">
					<?php echo esc_html($item['public_code']); ?>
				</a>
				<div class="ovhi-content">
					<a class="ovhi-destination" data-analytics-event="departure_schedule_click" data-analytics-line-or-connection="<?php echo esc_attr($item['public_code']); ?>" data-analytics-service-ref="<?php echo esc_attr($analytics_service_ref); ?>" data-analytics-destination="<?php echo esc_attr($analytics_destination); ?>" data-analytics-direction="<?php echo esc_attr($analytics_direction); ?>" data-analytics-transport-mode="<?php echo esc_attr($analytics_transport_mode); ?>" data-analytics-departure-times="<?php echo esc_attr($analytics_departure_times); ?>" href="<?php echo esc_url($schedule_url); ?>"><?php echo $destination_html . $departure_html; ?></a>
					<?php if (!empty($composition_units) || $expected_crowd !== '') : ?>
						<div class="ovhi-consist" role="group" aria-label="Treininformatie">
							<?php if (!empty($composition_units)) : ?>
								<?php if ($schedule_url !== '') : ?>
								<a class="ovhi-consist-visual ovhi-consist-link" data-analytics-event="departure_schedule_click" data-analytics-line-or-connection="<?php echo esc_attr($item['public_code']); ?>" data-analytics-service-ref="<?php echo esc_attr($analytics_service_ref); ?>" data-analytics-destination="<?php echo esc_attr($analytics_destination); ?>" data-analytics-direction="<?php echo esc_attr($analytics_direction); ?>" data-analytics-transport-mode="<?php echo esc_attr($analytics_transport_mode); ?>" data-analytics-departure-times="<?php echo esc_attr($analytics_departure_times); ?>" href="<?php echo esc_url($schedule_url); ?>" aria-label="Treinsamenstelling van <?php echo esc_attr($analytics_destination); ?>, open de treindienstregeling">
								<?php else : ?>
								<div class="ovhi-consist-visual" aria-hidden="true">
								<?php endif; ?>
									<?php foreach ($composition_units as $index => $unit_display) : ?>
										<?php if ($index > 0) : ?><span class="ovhi-consist-coupler"></span><?php endif; ?>
										<span class="ovhi-consist-unit">
											<?php if ($unit_display['image_url'] !== '') : ?>
												<img class="ovhi-consist-image" src="<?php echo esc_url($unit_display['image_url']); ?>" alt="<?php echo esc_attr($unit_display['image_alt']); ?>" loading="lazy" decoding="async" />
											<?php endif; ?>
											<span class="ovhi-consist-label"><?php echo esc_html($unit_display['label']); ?></span>
										</span>
									<?php endforeach; ?>
								<?php if ($schedule_url !== '') : ?>
								</a>
								<?php else : ?>
								</div>
								<?php endif; ?>
							<?php endif; ?>
							<?php if ($all_units_accessible || $expected_crowd !== '') : ?>
								<div class="ovhi-consist-status">
									<?php if ($all_units_accessible) : ?><span class="ovhi-consist-accessible">Rolstoeltoegankelijk</span><?php endif; ?>
									<?php if ($expected_crowd !== '') : ?><span class="ovhi-consist-crowd">Verwachte drukte: <strong><?php echo esc_html($expected_crowd); ?></strong></span><?php endif; ?>
								</div>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
			</div>
			<?php
		}
		return ob_get_clean();
	}

	/**
	 * Extraheert de perronletter of -nummer uit een stop_name.
	 * Gebruik dezelfde logica als Ovalino Map:
	 * - "Haltenaam (Perron A)" → "A"
	 * - "Haltenaam (Halte 3)" → "3"
	 * - stop_name gelijk aan stopplace_name → ""
	 *
	 * @param string $stop_name      Bijv. "Station Dordrecht (Perron A)"
	 * @param string $stopplace_name Bijv. "Station Dordrecht"
	 * @return string Perronletter/-nummer, of lege string
	 */
	public static function extract_platform_from_quay_name($stop_name, $stopplace_name = '') {
		$name = trim((string) $stop_name);
		$stopplace_name = trim((string) $stopplace_name);
		if ($name === '') {
			return '';
		}
		// Als stop_name gelijk is aan stopplace_name, geen perron
		if ($stopplace_name !== '' && strcasecmp($name, $stopplace_name) === 0) {
			return '';
		}
		// Primair: exact zelfde patroon als Ovalino Map — "(Perron X)" of "(Halte X)" aan het einde
		if (preg_match('/\(\s*(?:Perron|Halte|Spoor)\s+([^)]+)\)\s*$/i', $name, $matches)) {
			return trim($matches[1]);
		}
		// Fallback: standalone "(A)" of "(C1)" achteraan
		if (preg_match('/\(\s*([A-Za-z0-9]{1,4})\s*\)\s*$/', $name, $matches)) {
			return trim($matches[1]);
		}
		return '';
	}

	public static function sort_line_items($a, $b) {
		$a_numeric = is_numeric($a['public_code']);
		$b_numeric = is_numeric($b['public_code']);

		if ($a_numeric && $b_numeric) {
			$compare = (int) $a['public_code'] - (int) $b['public_code'];
			if ($compare !== 0) {
				return $compare;
			}
		} else {
			$compare = strnatcasecmp($a['public_code'], $b['public_code']);
			if ($compare !== 0) {
				return $compare;
			}
		}

		return strcasecmp($a['destination'], $b['destination']);
	}

	private static function pick_primary_destination(array $destinations, $fallback = '') {
		if (empty($destinations)) {
			return (string) $fallback;
		}

		arsort($destinations, SORT_NUMERIC);
		$top_count = (int) reset($destinations);
		$candidates = array();

		foreach ($destinations as $destination => $count) {
			if ((int) $count !== $top_count) {
				break;
			}
			$candidates[] = (string) $destination;
		}

		usort($candidates, 'strcasecmp');
		$chosen = reset($candidates);

		if ($chosen === false || $chosen === '') {
			return (string) $fallback;
		}

		return $chosen;
	}

	private static function pick_operational_day_destination(array $quay_codes, $line_ref, $direction_type, $fallback = '') {
		global $wpdb;

		$quay_codes = array_values(array_unique(array_filter($quay_codes)));
		$line_ref = (string) $line_ref;
		$direction_type = (string) $direction_type;
		$fallback = self::clean_destination_text($fallback);

		if (empty($quay_codes) || $line_ref === '') {
			return $fallback;
		}

		$window = self::current_operational_window();
		$placeholders = implode(',', array_fill(0, count($quay_codes), '%s'));
		$params = $quay_codes;
		$params[] = $line_ref;
		$params[] = $direction_type;
		$params[] = $window['start_date'];
		$params[] = $window['end_date'];

		$query = "
			SELECT DISTINCT slp.destination_display, so.offset_seconds, j.journey_ref, j.journey_number, j.departure_seconds, a.from_date, a.to_date, a.valid_day_bits
			FROM " . self::table('stop_line_patterns') . " slp
			INNER JOIN " . self::table('assignments') . " ass ON ass.quay_code = slp.quay_code
			INNER JOIN " . self::table('stop_offsets') . " so
				ON so.service_journey_pattern_ref = slp.service_journey_pattern_ref
				AND so.scheduled_stop_point_ref = ass.scheduled_stop_point_ref
				AND so.line_ref = slp.line_ref
				AND so.direction_type = slp.direction_type
			INNER JOIN " . self::table('journeys') . " j
				ON j.service_journey_pattern_ref = so.service_journey_pattern_ref
				AND j.time_demand_type_ref = so.time_demand_type_ref
			INNER JOIN " . self::table('availability') . " a ON a.availability_ref = j.availability_ref
			WHERE slp.quay_code IN ($placeholders)
				AND slp.line_ref = %s
				AND slp.direction_type = %s
				AND a.to_date >= %s
				AND a.from_date <= %s
		";

		$rows = $wpdb->get_results($wpdb->prepare($query, $params), ARRAY_A);
		if (empty($rows)) {
			return $fallback;
		}

		// Alleen de huidige OV-servicedag controleren om te voorkomen dat de +1 dag-correctie
		// voor ritten ná middernacht (total_seconds < 5u) dubbel wordt toegepast
		// wanneer ook de volgende servicedag in de lus zou worden meegenomen.
		$service_date = $window['start_date'];

		// Eerst filteren op geldigheid voor de huidige servicedag, pas dáárna dedupliceren.
		// Zo niet, dan kan een rit die vandaag echt rijdt worden weggegooid omdat een
		// heel ander dagpatroon (bijv. een losse zaterdag-uitzondering met een latere
		// from_date) toevallig op hetzelfde kloktijdstip vertrekt.
		$valid_rows = array();
		foreach ($rows as $row) {
			if ((string) $row['from_date'] > $service_date || (string) $row['to_date'] < $service_date) {
				continue;
			}
			if (!self::availability_matches_date($row, $service_date)) {
				continue;
			}
			$valid_rows[] = $row;
		}

		if (empty($valid_rows)) {
			return $fallback;
		}

		// Filter duplicates: keep only the newest version of journeys with the same departure time at this stop.
		// Extra buses departing at the same minute with distinct journey numbers are preserved.
		$groups = array();
		foreach ($valid_rows as $row) {
			$total_seconds = (int) $row['departure_seconds'] + (int) $row['offset_seconds'];
			$j_num = isset($row['journey_number']) ? trim((string) $row['journey_number']) : '';
			if ($j_num === '' && !empty($row['journey_ref'])) {
				$parts = explode(':', (string) $row['journey_ref']);
				$last = end($parts);
				$subparts = explode('-', $last);
				if (count($subparts) >= 2) {
					$j_num = $subparts[count($subparts) - 2];
				}
			}
			$j_norm = ctype_digit($j_num) ? (string) (int) $j_num : $j_num;
			$row['_j_norm'] = $j_norm;
			$row['_total_seconds'] = $total_seconds;

			$matched_group_idx = null;
			foreach ($groups as $idx => $group) {
				foreach ($group as $existing) {
					$same_num = ($j_norm !== '' && $j_norm === $existing['_j_norm']);
					$same_time = ($total_seconds === $existing['_total_seconds']);
					$distinct_nums = ($j_norm !== '' && $existing['_j_norm'] !== '' && $j_norm !== $existing['_j_norm']);

					if ($same_num || ($same_time && !$distinct_nums)) {
						$matched_group_idx = $idx;
						break 2;
					}
				}
			}

			if ($matched_group_idx !== null) {
				$groups[$matched_group_idx][] = $row;
			} else {
				$groups[] = array($row);
			}
		}

		$rows = array();
		foreach ($groups as $group) {
			if (count($group) > 1) {
				usort($group, function ($a, $b) {
					return strcmp($b['from_date'], $a['from_date']);
				});
			}
			$selected = $group[0];
			unset($selected['_j_norm'], $selected['_total_seconds']);
			$rows[] = $selected;
		}

		$counts = array();
		$seen = array();
		foreach ($rows as $row) {
			$destination = self::clean_destination_text($row['destination_display']);
			if ($destination === '') {
				continue;
			}

			$date = new DateTimeImmutable($service_date . ' 00:00:00', $window['timezone']);
			$total_seconds = (int) $row['departure_seconds'] + (int) $row['offset_seconds'];
			$candidate = $date->modify('+' . $total_seconds . ' seconds');
			if ($total_seconds < 5 * HOUR_IN_SECONDS) {
				$candidate = $candidate->modify('+1 day');
			}
			if ($candidate >= $window['start'] && $candidate < $window['end']) {
				$seen_key = $destination . '|' . $row['journey_ref'] . '|' . $candidate->getTimestamp();
				if (!isset($seen[$seen_key])) {
					$seen[$seen_key] = true;
					if (!isset($counts[$destination])) {
						$counts[$destination] = 0;
					}
					$counts[$destination]++;
				}
			}
		}

		if (empty($counts)) {
			return $fallback;
		}

		arsort($counts, SORT_NUMERIC);
		$top_count = (int) reset($counts);
		$candidates = array();
		foreach ($counts as $destination => $count) {
			if ((int) $count !== $top_count) {
				break;
			}
			$candidates[] = (string) $destination;
		}

		if ($fallback !== '' && in_array($fallback, $candidates, true)) {
			return $fallback;
		}

		usort($candidates, 'strcasecmp');
		$chosen = reset($candidates);

		return $chosen === false ? $fallback : $chosen;
	}

	private static function current_operational_window() {
		$timezone = wp_timezone();
		$now = new DateTimeImmutable('now', $timezone);
		$today_at_five = new DateTimeImmutable($now->format('Y-m-d') . ' 05:00:00', $timezone);
		$start = $now < $today_at_five ? $today_at_five->modify('-1 day') : $today_at_five;
		$end = $start->modify('+1 day');

		return array(
			'timezone' => $timezone,
			'now' => $now,
			'start' => $start,
			'end' => $end,
			'start_date' => $start->format('Y-m-d'),
			'end_date' => $end->format('Y-m-d'),
		);
	}

	private static function build_schedule_url($base_url, $line_ref, $direction_type) {
		$base_url = trim((string) $base_url);
		if ($base_url === '') {
			return '';
		}

		$window = self::current_operational_window();
		return add_query_arg(
			array(
				'ovld_direction' => (string) $direction_type,
				'ovld_line' => (string) $line_ref,
				'ovld_variant' => $window['start_date'],
			),
			$base_url
		);
	}

	private static function build_boat_schedule_url($base_url, $line_ref, $direction_type) {
		$base_url = trim((string) $base_url);
		if ($base_url === '') {
			return '';
		}

		// Zelfde opzet als build_schedule_url(), maar met de ovbo_*
		// query-parameters die de Ovalino Boot-shortcode/-pagina verwacht.
		$window = self::current_operational_window();
		return add_query_arg(
			array(
				'ovbo_direction' => (string) $direction_type,
				'ovbo_line' => (string) $line_ref,
				'ovbo_variant' => $window['start_date'],
			),
			$base_url
		);
	}

	private static function find_next_departures(array $scheduled_stop_refs, $line_ref, $direction_type, $limit = 2) {
		global $wpdb;

		$scheduled_stop_refs = array_values(array_unique(array_filter($scheduled_stop_refs)));
		$line_ref = (string) $line_ref;
		$direction_type = (string) $direction_type;
		$limit = max(1, (int) $limit);

		if (empty($scheduled_stop_refs) || $line_ref === '') {
			return array();
		}

		$window = self::current_operational_window();
		$placeholders = implode(',', array_fill(0, count($scheduled_stop_refs), '%s'));

		$params = $scheduled_stop_refs;
		$params[] = $line_ref;
		$params[] = $direction_type;
		$params[] = $window['start_date'];
		$params[] = $window['end_date'];

		$query = "
			SELECT DISTINCT so.offset_seconds, j.departure_seconds, j.journey_ref, j.journey_number, st.user_stop_code, ass.quay_code, a.from_date, a.to_date, a.valid_day_bits
			FROM " . self::table('stop_offsets') . " so
			INNER JOIN " . self::table('journeys') . " j
				ON j.service_journey_pattern_ref = so.service_journey_pattern_ref
				AND j.time_demand_type_ref = so.time_demand_type_ref
			INNER JOIN " . self::table('scheduled_stops') . " st ON st.scheduled_stop_point_ref = so.scheduled_stop_point_ref
			LEFT JOIN " . self::table('assignments') . " ass ON ass.scheduled_stop_point_ref = so.scheduled_stop_point_ref
			INNER JOIN " . self::table('availability') . " a ON a.availability_ref = j.availability_ref
			WHERE so.scheduled_stop_point_ref IN ($placeholders)
				AND so.line_ref = %s
				AND so.direction_type = %s
				AND so.for_boarding = 1
				AND a.to_date >= %s
				AND a.from_date <= %s
		";

		$rows = $wpdb->get_results($wpdb->prepare($query, $params), ARRAY_A);
		if (empty($rows)) {
			return array();
		}

		// Alleen de huidige OV-servicedag controleren om te voorkomen dat de +1 dag-correctie
		// voor ritten ná middernacht (total_seconds < 5u) dubbel wordt toegepast
		// wanneer ook de volgende servicedag in de lus zou worden meegenomen.
		$service_date = $window['start_date'];

		// Eerst filteren op geldigheid voor de huidige servicedag, pas dáárna dedupliceren.
		// Zo niet, dan kan een rit die vandaag echt rijdt worden weggegooid omdat een
		// heel ander dagpatroon (bijv. een losse zaterdag-uitzondering met een latere
		// from_date) toevallig op hetzelfde kloktijdstip vertrekt.
		$valid_rows = array();
		foreach ($rows as $row) {
			if ((string) $row['from_date'] > $service_date || (string) $row['to_date'] < $service_date) {
				continue;
			}
			if (!self::availability_matches_date($row, $service_date)) {
				continue;
			}
			$valid_rows[] = $row;
		}

		if (empty($valid_rows)) {
			return array();
		}

		// Fetch realtime delays in ONE bulk query instead of N+1
		$journey_refs = array();
		$stop_codes = array();
		foreach ($valid_rows as $row) {
			if (!empty($row['journey_ref'])) {
				$journey_refs[] = (string) $row['journey_ref'];
			}
			// De realtime-daemon schrijft zijn stop_code op basis van de quay/halte-code
			// (ovhi_assignments.quay_code) - niet op basis van scheduled_stops.user_stop_code.
			// Beide meesturen als kandidaat zodat de lookup hieronder matcht ongeacht welke
			// kolom overeenkomt met wat de daemon daadwerkelijk heeft weggeschreven.
			if (!empty($row['quay_code'])) {
				$stop_codes[] = (string) $row['quay_code'];
			}
			if (!empty($row['user_stop_code'])) {
				$stop_codes[] = (string) $row['user_stop_code'];
			}
		}
		$delay_map = self::get_realtime_delay_map($journey_refs, $stop_codes);

		// Filter duplicates: keep only the newest version of journeys with the same departure time at this stop.
		// Extra buses departing at the same minute with distinct journey numbers are preserved.
		$groups = array();
		foreach ($valid_rows as $row) {
			$journey_ref = isset($row['journey_ref']) ? (string) $row['journey_ref'] : '';
			$quay_code = isset($row['quay_code']) ? (string) $row['quay_code'] : '';
			$stop_code = isset($row['user_stop_code']) ? (string) $row['user_stop_code'] : '';

			// Probeer eerst te matchen op quay_code (zoals ovalino-map.php doet, en zoals de
			// realtime-daemon zijn stop_code opbouwt), val terug op user_stop_code.
			$delay = array('delay_seconds' => 0, 'is_cancelled' => false);
			if ($quay_code !== '') {
				$map_key = $journey_ref . '|' . $quay_code;
				if (isset($delay_map[$map_key])) {
					$delay = $delay_map[$map_key];
				} elseif (preg_match('/^[0-9]+$/', $quay_code) && isset($delay_map[$journey_ref . '|NL:Q:' . $quay_code])) {
					$delay = $delay_map[$journey_ref . '|NL:Q:' . $quay_code];
				}
			}

			if (empty($delay['delay_seconds']) && empty($delay['is_cancelled']) && $stop_code !== '') {
				$map_key = $journey_ref . '|' . $stop_code;
				if (isset($delay_map[$map_key])) {
					$delay = $delay_map[$map_key];
				} elseif (preg_match('/^[0-9]+$/', $stop_code) && isset($delay_map[$journey_ref . '|NL:Q:' . $stop_code])) {
					$delay = $delay_map[$journey_ref . '|NL:Q:' . $stop_code];
				}
			}

			$row['delay_seconds'] = (is_array($delay) && isset($delay['delay_seconds'])) ? (int) $delay['delay_seconds'] : 0;
			$row['is_cancelled'] = (is_array($delay) && !empty($delay['is_cancelled']));
			$row['expected_time'] = (is_array($delay) && isset($delay['expected_time'])) ? $delay['expected_time'] : null;
			$total_seconds = (int) $row['departure_seconds'] + (int) $row['offset_seconds'];

			$j_num = isset($row['journey_number']) ? trim((string) $row['journey_number']) : '';
			if ($j_num === '' && !empty($journey_ref)) {
				$parts = explode(':', $journey_ref);
				$last = end($parts);
				$subparts = explode('-', $last);
				if (count($subparts) >= 2) {
					$j_num = $subparts[count($subparts) - 2];
				}
			}
			$j_norm = ctype_digit($j_num) ? (string) (int) $j_num : $j_num;
			$row['_j_norm'] = $j_norm;
			$row['_total_seconds'] = $total_seconds;

			$matched_group_idx = null;
			foreach ($groups as $idx => $group) {
				foreach ($group as $existing) {
					$same_num = ($j_norm !== '' && $j_norm === $existing['_j_norm']);
					$same_time = ($total_seconds === $existing['_total_seconds']);
					$distinct_nums = ($j_norm !== '' && $existing['_j_norm'] !== '' && $j_norm !== $existing['_j_norm']);

					if ($same_num || ($same_time && !$distinct_nums)) {
						$matched_group_idx = $idx;
						break 2;
					}
				}
			}

			if ($matched_group_idx !== null) {
				$groups[$matched_group_idx][] = $row;
			} else {
				$groups[] = array($row);
			}
		}

		$rows = array();
		foreach ($groups as $group) {
			if (count($group) > 1) {
				usort($group, function ($a, $b) {
					return strcmp($b['from_date'], $a['from_date']);
				});
			}
			$selected = $group[0];
			unset($selected['_j_norm'], $selected['_total_seconds']);
			$rows[] = $selected;
		}

		$candidates = array();
		foreach ($rows as $row) {
			$date = new DateTimeImmutable($service_date . ' 00:00:00', $window['timezone']);
			$total_seconds = (int) $row['departure_seconds'] + (int) $row['offset_seconds'];
			$planned_candidate = $date->modify('+' . $total_seconds . ' seconds');
			if ($total_seconds < 5 * HOUR_IN_SECONDS) {
				$planned_candidate = $planned_candidate->modify('+1 day');
			}

			$realtime_candidate = $planned_candidate;
			if (!empty($row['delay_seconds'])) {
				$offset = (int) $row['delay_seconds'];
				$realtime_candidate = $planned_candidate->modify(($offset >= 0 ? '+' : '-') . abs($offset) . ' seconds');
			}

			// Blijf zichtbaar tot de geplande tijd is verstreken (bij voorloop) of tot de
			// vertraagde tijd is verstreken (bij vertraging). Bij uitval ("rijdt niet")
			// mag de rit 5 minuten na de geplande vertrektijd van het bord verdwijnen.
			if (!empty($row['is_cancelled'])) {
				$visibility_candidate = $planned_candidate->modify('+300 seconds');
			} else {
				$visibility_candidate = $realtime_candidate > $planned_candidate ? $realtime_candidate : $planned_candidate;
			}

			if ($visibility_candidate > $window['now'] && $realtime_candidate >= $window['start'] && $realtime_candidate < $window['end']) {
				$planned_time_str = $planned_candidate->format('H:i');
				$formatted = self::format_time_with_delay($planned_time_str, $row['delay_seconds'], $row['is_cancelled'], isset($row['expected_time']) ? $row['expected_time'] : '');
				$candidates[$realtime_candidate->getTimestamp()] = $formatted;
			}
		}

		if (empty($candidates)) {
			return array();
		}

		ksort($candidates, SORT_NUMERIC);
		return array_slice(array_values($candidates), 0, $limit);
	}

	private static function format_time_with_delay($time_str, $delay_seconds = 0, $is_cancelled = false, $expected_time = '') {
		$time_html = esc_html((string) $time_str);
		if ($is_cancelled) {
			return '<span style="color:#d00;font-weight:700;">Rijdt niet</span>';
		}
		$delay_seconds = (int) $delay_seconds;
		if ($delay_seconds !== 0) {
			$sign = $delay_seconds > 0 ? '+' : '-';
			$minutes = (int) floor((abs($delay_seconds) + 59) / 60);
			if ($minutes > 0) {
				$color = $delay_seconds > 0 ? '#d00' : '#0a0';
				return $time_html . ' <span style="color:' . esc_attr($color) . ';font-weight:700;">' . esc_html($sign . $minutes) . '</span>';
			}
		}
		if (!empty($expected_time)) {
			$ts = self::parse_expected_time_to_timestamp($expected_time);
			if ($ts !== false) {
				return (new DateTimeImmutable('@' . $ts))->setTimezone(wp_timezone())->format('H:i');
			}
		}
		return $time_html;
	}

	private static function availability_matches_date(array $availability, $service_date) {
		$from_date = isset($availability['from_date']) ? (string) $availability['from_date'] : '';
		$to_date = isset($availability['to_date']) ? (string) $availability['to_date'] : '';
		$bits = isset($availability['valid_day_bits']) ? (string) $availability['valid_day_bits'] : '';

		if ($from_date === '' || $to_date === '' || $service_date < $from_date || $service_date > $to_date) {
			return false;
		}

		if ($bits === '') {
			return true;
		}

		$start = new DateTimeImmutable($from_date . ' 00:00:00');
		$date = new DateTimeImmutable($service_date . ' 00:00:00');
		$index = (int) $start->diff($date)->format('%a');

		return $index >= 0 && $index < strlen($bits) && $bits[$index] === '1';
	}

	private static function resolve_text_colour($background, $preferred) {
		if ($preferred) {
			return $preferred;
		}

		$background = ltrim($background, '#');
		if (strlen($background) !== 6) {
			return '#FFFFFF';
		}

		$r = hexdec(substr($background, 0, 2));
		$g = hexdec(substr($background, 2, 2));
		$b = hexdec(substr($background, 4, 2));
		$luminance = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;

		return $luminance >= 150 ? '#000000' : '#FFFFFF';
	}

	private static function split_codes($raw) {
		$raw = trim((string) $raw);
		if ($raw === '') {
			return array();
		}

		$parts = preg_split('/[\s,;|]+/', $raw);
		if (!is_array($parts)) {
			return array();
		}

		$parts = array_map('sanitize_text_field', $parts);
		return array_values(array_unique(array_filter($parts)));
	}

	private static function normalize_stopplace_code($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}
		if (strpos($value, 'NL:S:') === 0) {
			return $value;
		}
		if (preg_match('/^\d+$/', $value)) {
			return 'NL:S:' . $value;
		}
		return $value;
	}

	private static function enqueue_frontend_style() {
		static $done = false;
		if ($done) {
			return;
		}
		$done = true;

		wp_register_style(self::FRONTEND_STYLE, false, array(), self::VERSION);
		wp_enqueue_style(self::FRONTEND_STYLE);
		wp_add_inline_style(
			self::FRONTEND_STYLE,
			'.ovhi-list{display:block;max-width:100%;container-name:ovhi-list;container-type:inline-size;}
			.ovhi-ground-transport{display:grid;grid-template-columns:minmax(0,1fr);gap:0 24px;min-width:0;}
			.ovhi-service-group{min-width:0;}
			.ovhi-heading{font-family:circularstd-bold,sans-serif;font-size:18px;line-height:1.35;color:#861121;margin:0 0 10px;}
			.ovhi-item{display:grid;grid-template-columns:32px minmax(0,1fr);align-items:start;gap:10px;min-width:0;max-width:100%;width:100%;margin:0 0 18px;}
			.ovhi-badge{width:32px;height:32px;min-width:32px;margin-top:1px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;font-family:circularstd-bold,sans-serif;font-size:14px;line-height:1;text-align:center;box-sizing:border-box;padding:0 4px;text-decoration:none;}
			.ovhi-content{display:block;min-width:0;}
			.ovhi-consist{display:block;min-width:0;margin-top:5px;color:#444;font-family:Arial,sans-serif;font-size:11px;line-height:1.35;}
			.ovhi-consist-visual{display:flex;align-items:center;gap:0;max-width:100%;overflow-x:auto;padding:3px 2px 4px;}
			.ovhi-consist-link{color:inherit;text-decoration:none;cursor:pointer;}
			.ovhi-consist-link:hover .ovhi-consist-label{text-decoration:underline;}
			.ovhi-consist-link:focus-visible{outline:2px solid #174a7e;outline-offset:2px;border-radius:3px;}
			.ovhi-consist-unit{display:inline-flex;flex:0 0 auto;flex-direction:column;align-items:center;gap:1px;min-width:74px;color:#24292e;font-size:9px;font-weight:700;line-height:1.2;text-align:center;}
			.ovhi-consist-image{display:block;width:auto;max-width:260px;height:44px;object-fit:contain;}
			.ovhi-consist-label{max-width:120px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
			.ovhi-consist-coupler{display:block;flex:0 0 10px;height:2px;margin:0 1px 10px;background:#59616b;}
			.ovhi-consist-accessible{padding:1px 5px;border-radius:8px;background:#e8f3ec;color:#235d35;font-size:10px;}
			.ovhi-consist-status{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-top:3px;}
			.ovhi-consist-crowd{padding:1px 5px;border-radius:8px;background:#fff2df;color:#654600;font-size:10px;}
			.ovhi-destination{font-family:circularstd-bold,sans-serif;font-size:14px;line-height:1.35;color:#861121;min-width:0;word-break:break-word;text-decoration:none;}
			.ovhi-departures-link{font-family:circularstd-bold,sans-serif;font-size:16px;line-height:1.35;color:#861121;min-width:0;word-break:break-word;text-decoration:none;}
			.ovhi-item-link{display:block;width:100%;}
			.ovhi-link-spacer{margin:0 0 14px;}
			@container ovhi-list (min-width: 760px){.ovhi-ground-transport{grid-template-columns:repeat(2,minmax(0,1fr));}}
			@media (max-width: 640px){.ovhi-consist-image{max-width:240px;height:40px;}}'
		);

		wp_register_script(self::FRONTEND_SCRIPT, false, array(), self::VERSION, true);
		wp_enqueue_script(self::FRONTEND_SCRIPT);
		wp_add_inline_script(
			self::FRONTEND_SCRIPT,
			"(function(){
				function trackEvent(name,params){
					if(typeof window.gtag==='function'){
						window.gtag('event',name,params);
						return;
					}
					var dataLayer=window.dataLayer=window.dataLayer||[];
					var eventData={event:name};
					Object.keys(params||{}).forEach(function(key){eventData[key]=params[key];});
					dataLayer.push(eventData);
				}
				document.addEventListener('click',function(event){
					var target=event.target&&event.target.closest?event.target:null;
					if(!target){return;}
					var link=target.closest('[data-analytics-event]');
					if(!link){return;}
					var name=link.dataset.analyticsEvent;
					if(name==='departure_schedule_click'){
						trackEvent(name,{
							transit_product:'ov_halte_importer',
							line_or_connection:link.dataset.analyticsLineOrConnection||'',
							service_ref:link.dataset.analyticsServiceRef||'',
							destination:link.dataset.analyticsDestination||'',
							direction:link.dataset.analyticsDirection||'',
							transport_mode:link.dataset.analyticsTransportMode||'',
							departure_times:link.dataset.analyticsDepartureTimes||''
						});
					}else if(name==='actual_departures_click'){
						trackEvent(name,{transit_product:'ov_halte_importer'});
					}
				});
			})();"
		);
	}

	private static function get_uploaded_files($field) {
		if (!isset($_FILES[$field])) {
			return array();
		}

		$file = $_FILES[$field];
		if (!is_array($file['name'])) {
			return array($file);
		}

		$files = array();
		foreach ($file['name'] as $index => $name) {
			if (empty($name) || empty($file['tmp_name'][$index])) {
				continue;
			}
			$files[] = array(
				'name'     => $name,
				'type'     => isset($file['type'][$index]) ? $file['type'][$index] : '',
				'tmp_name' => isset($file['tmp_name'][$index]) ? $file['tmp_name'][$index] : '',
				'error'    => isset($file['error'][$index]) ? $file['error'][$index] : UPLOAD_ERR_NO_FILE,
				'size'     => isset($file['size'][$index]) ? $file['size'][$index] : 0,
			);
		}

		return $files;
	}

	/**
	 * Ruim oude ovhi_ns_vt transients uit wp_options in kleine batches op.
	 */
	public static function maybe_cleanup_legacy_db_transients() {
		if (get_option('ovhi_legacy_transients_cleaned_v1') === '1') {
			return;
		}
		global $wpdb;
		$like_val = $wpdb->esc_like('_transient_ovhi_ns_vt_') . '%';
		$like_timeout = $wpdb->esc_like('_transient_timeout_ovhi_ns_vt_') . '%';
		$like_uic = $wpdb->esc_like('_transient_ovhi_ns_station_uic_') . '%';
		$like_uic_timeout = $wpdb->esc_like('_transient_timeout_ovhi_ns_station_uic_') . '%';
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options}
				 WHERE option_name LIKE %s
				    OR option_name LIKE %s
				    OR option_name LIKE %s
				    OR option_name LIKE %s
				 LIMIT 1000",
				$like_val,
				$like_timeout,
				$like_uic,
				$like_uic_timeout
			)
		);
		if ($deleted === 0) {
			update_option('ovhi_legacy_transients_cleaned_v1', '1', false);
		}
	}

	private static function get_cache_dir() {
		static $resolved = null;
		if ($resolved !== null) {
			return $resolved;
		}
		$candidates = array();
		if (defined('WP_CONTENT_DIR')) {
			$candidates[] = rtrim(WP_CONTENT_DIR, '/\\') . '/cache/ovalino/ovhi';
		}
		if (function_exists('get_temp_dir')) {
			$candidates[] = rtrim(get_temp_dir(), '/\\') . '/ovalino-cache/ovhi';
		}
		foreach ($candidates as $dir) {
			if (!is_dir($dir)) {
				wp_mkdir_p($dir);
			}
			if (is_dir($dir) && is_writable($dir)) {
				$parent = dirname($dir);
				if (is_dir($parent) && is_writable($parent)) {
					if (!file_exists($parent . '/.htaccess')) {
						@file_put_contents($parent . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
					}
					if (!file_exists($parent . '/index.php')) {
						@file_put_contents($parent . '/index.php', "<?php\n// Silence is golden.\n");
					}
				}
				if (!file_exists($dir . '/index.php')) {
					@file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
				}
				$resolved = $dir;
				return $resolved;
			}
		}
		$resolved = '';
		return $resolved;
	}

	private static function cache_get($key) {
		if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
			return wp_cache_get($key, 'ovalino_ovhi');
		}
		$dir = self::get_cache_dir();
		if ($dir === '') {
			return false;
		}
		$file = $dir . '/' . md5((string) $key) . '.json';
		if (!is_file($file)) {
			return false;
		}
		$raw = @file_get_contents($file);
		if (!is_string($raw) || $raw === '') {
			return false;
		}
		$payload = json_decode($raw, true);
		if (!is_array($payload) || !array_key_exists('expires', $payload) || !array_key_exists('data', $payload)) {
			@unlink($file);
			return false;
		}
		$expires = (int) $payload['expires'];
		if ($expires > 0 && $expires < time()) {
			@unlink($file);
			return false;
		}
		return $payload['data'];
	}

	private static function cache_set($key, $value, $ttl) {
		$ttl = max(1, (int) $ttl);
		if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
			return wp_cache_set($key, $value, 'ovalino_ovhi', $ttl);
		}
		$dir = self::get_cache_dir();
		if ($dir === '') {
			return false;
		}
		$flags = defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
		$json = wp_json_encode(
			array(
				'expires' => time() + $ttl,
				'data' => $value,
			),
			$flags
		);
		if (!is_string($json) || $json === '') {
			return false;
		}
		$file = $dir . '/' . md5((string) $key) . '.json';
		$tmp = $file . '.' . uniqid('', true) . '.tmp';
		$ok = (@file_put_contents($tmp, $json, LOCK_EX) !== false);
		if ($ok) {
			if (!@rename($tmp, $file)) {
				@unlink($tmp);
				$ok = (@file_put_contents($file, $json, LOCK_EX) !== false);
			}
		} else {
			@unlink($tmp);
		}
		self::maybe_gc_cache_dir($dir);
		return $ok;
	}

	private static function cache_get_binary($key, $ttl) {
		if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
			return wp_cache_get($key, 'ovalino_ovhi');
		}
		$dir = self::get_cache_dir();
		if ($dir === '') {
			return false;
		}
		$file = $dir . '/' . md5((string) $key) . '.bin';
		if (!is_file($file)) {
			return false;
		}
		$mtime = @filemtime($file);
		if (!$mtime || ($mtime + (int) $ttl) < time()) {
			@unlink($file);
			return false;
		}
		$raw = @file_get_contents($file);
		return (is_string($raw) && $raw !== '') ? $raw : false;
	}

	private static function cache_set_binary($key, $bytes, $ttl) {
		$ttl = max(1, (int) $ttl);
		if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
			return wp_cache_set($key, $bytes, 'ovalino_ovhi', $ttl);
		}
		$dir = self::get_cache_dir();
		if ($dir === '') {
			return false;
		}
		$file = $dir . '/' . md5((string) $key) . '.bin';
		$tmp = $file . '.' . uniqid('', true) . '.tmp';
		$ok = (@file_put_contents($tmp, $bytes, LOCK_EX) !== false);
		if ($ok) {
			if (!@rename($tmp, $file)) {
				@unlink($tmp);
				$ok = (@file_put_contents($file, $bytes, LOCK_EX) !== false);
			}
		} else {
			@unlink($tmp);
		}
		return $ok;
	}

	private static function maybe_gc_cache_dir($dir) {
		$marker = $dir . '/.gc_last';
		$now = time();
		if (is_file($marker) && ($now - (int) @filemtime($marker)) < 300) {
			return;
		}
		@touch($marker);
		$files = @glob($dir . '/*.json');
		if (is_array($files)) {
			foreach ($files as $file) {
				$fh = @fopen($file, 'rb');
				if (!$fh) {
					continue;
				}
				$head = @fread($fh, 48);
				@fclose($fh);
				if (is_string($head) && preg_match('/^\{"expires":(\d+)/', $head, $matches)) {
					$expires = (int) $matches[1];
					if ($expires > 0 && $expires < $now) {
						@unlink($file);
					}
				} else {
					$mtime = @filemtime($file);
					if ($mtime && ($now - $mtime) > DAY_IN_SECONDS) {
						@unlink($file);
					}
				}
			}
		}
		$bin_files = @glob($dir . '/*.bin');
		if (is_array($bin_files)) {
			foreach ($bin_files as $bin_file) {
				$mtime = @filemtime($bin_file);
				if ($mtime && ($now - $mtime) > WEEK_IN_SECONDS) {
					@unlink($bin_file);
				}
			}
		}
	}
}

OV_Halte_Importer::init();

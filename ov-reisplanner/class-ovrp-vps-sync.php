<?php
/**
 * Ovalino Reisplanner - VPS Sync Module (Stap 1)
 *
 * Exporteert geautomatiseerd de geconsolideerde dienstregelingen (bussen,
 * treinen en veerdiensten/boten) uit MariaDB naar de Ovalino Live VPS.
 */

if (!defined('ABSPATH')) {
	exit;
}

class OV_Reisplanner_VPS_Sync {
	const OPTION_VPS_URL = 'ovrp_vps_url';
	const OPTION_VPS_TOKEN = 'ovrp_vps_token';
	const OPTION_VPS_AUTO_SYNC = 'ovrp_vps_auto_sync';
	const OPTION_VPS_USE_ROUTER = 'ovrp_vps_use_router';
	const OPTION_LAST_SYNC = 'ovrp_vps_last_sync_info';
	const NONCE_SYNC = 'ovrp_vps_sync_nonce';

	public static function init() {
		add_action('admin_menu', array(__CLASS__, 'register_admin_menu'));
		add_action('admin_init', array(__CLASS__, 'register_settings'));
		add_action('wp_ajax_ovrp_vps_sync_now', array(__CLASS__, 'ajax_sync_now'));
		add_action('wp_ajax_ovrp_vps_test_connection', array(__CLASS__, 'ajax_test_connection'));

		// Automatische triggers zodra een import in OV Halte Importer of OV Trein Dienstregeling voltooit
		add_action('updated_option_ovhi_import_info', array(__CLASS__, 'maybe_auto_sync'), 20, 3);
		add_action('updated_option_ovtd_import_info', array(__CLASS__, 'maybe_auto_sync'), 20, 3);
		add_action('ovrp_vps_background_sync', array(__CLASS__, 'run_scheduled_sync'));
	}

	public static function register_admin_menu() {
		add_submenu_page(
			'ovalino-menu',
			'Reisplanner & VPS Sync',
			'Reisplanner & Sync',
			'manage_options',
			'ovalino-reisplanner-sync',
			array(__CLASS__, 'render_admin_page')
		);
	}

	public static function register_settings() {
		register_setting('ovrp_vps_settings', self::OPTION_VPS_URL, array(
			'type' => 'string',
			'sanitize_callback' => 'esc_url_raw',
			'default' => '',
		));
		register_setting('ovrp_vps_settings', self::OPTION_VPS_TOKEN, array(
			'type' => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'default' => '',
		));
		register_setting('ovrp_vps_settings', self::OPTION_VPS_AUTO_SYNC, array(
			'type' => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default' => false,
		));
		register_setting('ovrp_vps_settings', self::OPTION_VPS_USE_ROUTER, array(
			'type' => 'boolean',
			'sanitize_callback' => 'rest_sanitize_boolean',
			'default' => false,
		));
	}

	public static function is_vps_router_enabled() {
		$url = trim((string) get_option(self::OPTION_VPS_URL, ''));
		$use = (bool) get_option(self::OPTION_VPS_USE_ROUTER, false);
		return $use && !empty($url);
	}

	public static function get_vps_url() {
		return untrailingslashit(trim((string) get_option(self::OPTION_VPS_URL, '')));
	}

	public static function get_vps_token() {
		return trim((string) get_option(self::OPTION_VPS_TOKEN, ''));
	}

	/**
	 * Voert een routeplanning uit via de high-speed Python/RAPTOR VPS engine.
	 *
	 * @param array $from
	 * @param array $to
	 * @param int $after_timestamp
	 * @param int $limit
	 * @param int $min_transfer_seconds
	 * @param int $max_transfers
	 * @return array|null Array met itineraries bij succes, of null bij timeout/fout (zodat fallback ingrijpt)
	 */
	public static function plan_via_vps(array $from, array $to, $after_timestamp, $limit, $min_transfer_seconds, $max_transfers) {
		$vps_url = self::get_vps_url();
		if (empty($vps_url)) {
			return null;
		}

		$params = array(
			'from_mode' => isset($from['mode']) ? (string) $from['mode'] : 'bus',
			'from_ref' => isset($from['ref']) ? (string) $from['ref'] : '',
			'to_mode' => isset($to['mode']) ? (string) $to['mode'] : 'bus',
			'to_ref' => isset($to['ref']) ? (string) $to['ref'] : '',
			'after' => (int) $after_timestamp,
			'limit' => max(1, (int) $limit),
			'min_transfer' => max(120, (int) $min_transfer_seconds),
			'max_transfers' => max(0, min(5, (int) $max_transfers)),
		);

		$endpoint = add_query_arg($params, $vps_url . '/api/v1/plan');
		$token = self::get_vps_token();
		$headers = array('Accept' => 'application/json');
		if (!empty($token)) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$response = wp_remote_get($endpoint, array(
			'timeout' => 7.0,
			'headers' => $headers,
		));

		if (is_wp_error($response)) {
			return null;
		}

		$code = wp_remote_retrieve_response_code($response);
		if ($code !== 200) {
			return null;
		}

		$body = wp_remote_retrieve_body($response);
		$data = json_decode($body, true);
		if (!is_array($data) || !isset($data['itineraries']) || !is_array($data['itineraries'])) {
			return null;
		}

		return $data['itineraries'];
	}

	public static function maybe_auto_sync($old_value, $new_value, $option = '') {
		if (!get_option(self::OPTION_VPS_AUTO_SYNC, false)) {
			return;
		}
		$url = self::get_vps_url();
		if (empty($url)) {
			return;
		}

		// Plan de sync via WP-Cron 5 seconden na de import om de huidige request direct af te ronden
		if (!wp_next_scheduled('ovrp_vps_background_sync')) {
			wp_schedule_single_event(time() + 5, 'ovrp_vps_background_sync');
		}
	}

	public static function run_scheduled_sync() {
		self::push_timetable_to_vps();
	}

	public static function ajax_sync_now() {
		check_ajax_referer(self::NONCE_SYNC, 'nonce');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => 'Geen rechten.'));
		}

		$result = self::push_timetable_to_vps();
		if (is_wp_error($result)) {
			wp_send_json_error(array('message' => $result->get_error_message()));
		}

		wp_send_json_success($result);
	}

	public static function ajax_test_connection() {
		check_ajax_referer(self::NONCE_SYNC, 'nonce');
		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => 'Geen rechten.'));
		}

		$vps_url = self::get_vps_url();
		if (empty($vps_url)) {
			wp_send_json_error(array('message' => 'Vul eerst een geldige VPS URL in.'));
		}

		$health_url = $vps_url . '/api/health';
		$start = microtime(true);
		$response = wp_remote_get($health_url, array(
			'timeout' => 5,
			'headers' => array('Accept' => 'application/json'),
		));

		if (is_wp_error($response)) {
			wp_send_json_error(array('message' => 'Kon VPS niet bereiken: ' . $response->get_error_message()));
		}

		$code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);
		$latency = round((microtime(true) - $start) * 1000);

		if ($code !== 200) {
			wp_send_json_error(array('message' => 'VPS gaf HTTP status ' . $code . ' terug.', 'code' => $code));
		}

		$json = json_decode($body, true);
		wp_send_json_success(array(
			'message' => 'Verbinding geslaagd! Ovalino Live is online.',
			'latency_ms' => $latency,
			'server_time' => isset($json['time']) ? $json['time'] : null,
		));
	}

	/* =========================================================================
	   PAYLOAD EXPORT & PUSH ENGINE
	   ========================================================================= */

	/**
	 * Exporteert de volledige dienstregeling gestreamd naar een gzip JSON-bestand.
	 * Dit voorkomt geheugenlimieten (RAM exhaustion) doordat er per batch naar schijf wordt geschreven.
	 */
	public static function export_to_gzip_file($file_path) {
		global $wpdb;

		@set_time_limit(300);
		if (function_exists('wp_raise_memory_limit')) {
			wp_raise_memory_limit('admin');
		}

		$gz = gzopen($file_path, 'wb6');
		if (!$gz) {
			return new WP_Error('gz_fail', 'Kon tijdelijk exportbestand niet aanmaken op de webserver.');
		}

		gzwrite($gz, '{"format_version":"1.0","generated_at":' . wp_json_encode(gmdate('c')) . ',"site_url":' . wp_json_encode(get_site_url()));

		// 1. Treinen: Stations
		gzwrite($gz, ',"train":{"dataset_from":' . wp_json_encode(class_exists('OV_Reisplanner') ? OV_Reisplanner::train_dataset_from() : gmdate('Y-m-d')));
		gzwrite($gz, ',"stations":[');
		$table_stations = $wpdb->prefix . 'ovtd_stations';
		$first = true;
		$train_station_count = 0;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_stations))) {
			$rows = $wpdb->get_results('SELECT station_code, station_name, is_regional, x, y FROM ' . $table_stations, ARRAY_A);
			if ($rows) {
				foreach ($rows as $r) {
					$x = (int) $r['x'];
					$y = (int) $r['y'];
					if ($x > 0 && $x < 100000 && $y > 0 && $y < 100000) { $x *= 10; $y *= 10; }
					$coords = self::rd_to_wgs84($x, $y);
					$item = array(
						'code' => strtolower(trim((string) $r['station_code'])),
						'name' => trim((string) $r['station_name']),
						'is_regional' => (int) $r['is_regional'],
						'lat' => $coords['lat'],
						'lon' => $coords['lon'],
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
					$train_station_count++;
				}
			}
		}
		gzwrite($gz, ']');

		// 2. Treinen: Directions
		gzwrite($gz, ',"directions":[');
		$table_directions = $wpdb->prefix . 'ovtd_directions';
		$first = true;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_directions))) {
			$rows = $wpdb->get_results('SELECT direction_ref, series_key, direction_bucket, train_type, line_code, departure_name, destination_name FROM ' . $table_directions, ARRAY_A);
			if ($rows) {
				foreach ($rows as $r) {
					$item = array(
						'ref' => (string) $r['direction_ref'],
						'series' => (string) $r['series_key'],
						'type' => (string) $r['train_type'],
						'line' => (string) $r['line_code'],
						'dep' => (string) $r['departure_name'],
						'dest' => (string) $r['destination_name'],
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
				}
			}
		}
		gzwrite($gz, ']');

		// 3. Treinen: Footnotes
		gzwrite($gz, ',"footnotes":[');
		$table_footnotes = $wpdb->prefix . 'ovtd_footnotes';
		$first = true;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_footnotes))) {
			$rows = $wpdb->get_results('SELECT footnote_ref, run_bits FROM ' . $table_footnotes, ARRAY_A);
			if ($rows) {
				foreach ($rows as $r) {
					$item = array('ref' => (string) $r['footnote_ref'], 'bits' => (string) $r['run_bits']);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
				}
			}
		}
		gzwrite($gz, ']');

		// 4. Treinen: Journeys + Stops
		gzwrite($gz, ',"journeys":[');
		$table_tj = $wpdb->prefix . 'ovtd_journeys';
		$table_tjs = $wpdb->prefix . 'ovtd_journey_stops';
		$train_journey_count = 0;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_tj)) && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_tjs))) {
			// Query stops grouped by journey in batches van 20.000 om memory laag te houden
			$offset = 0;
			$batch_size = 20000;
			$stops_by_journey = array();
			while (true) {
				$stop_batch = $wpdb->get_results("SELECT journey_ref, stop_order, station_code, arrival_seconds, departure_seconds, arrival_platform, departure_platform FROM {$table_tjs} ORDER BY id ASC LIMIT {$batch_size} OFFSET {$offset}", ARRAY_A);
				if (!$stop_batch) break;
				foreach ($stop_batch as $sr) {
					$plat = trim((string) (!empty($sr['departure_platform']) ? $sr['departure_platform'] : $sr['arrival_platform']));
					$stops_by_journey[$sr['journey_ref']][] = array(
						'st' => strtolower(trim((string) $sr['station_code'])),
						'ord' => (int) $sr['stop_order'],
						'arr' => (int) $sr['arrival_seconds'],
						'dep' => (int) $sr['departure_seconds'],
						'plat' => $plat,
					);
				}
				$offset += $batch_size;
				if (count($stop_batch) < $batch_size) break;
			}

			// Schrijf journeys gestreamd uit
			$j_offset = 0;
			$j_batch_size = 4000;
			$first = true;
			while (true) {
				$j_batch = $wpdb->get_results("SELECT journey_ref, direction_ref, train_number, footnote_ref, attributes FROM {$table_tj} ORDER BY journey_ref ASC LIMIT {$j_batch_size} OFFSET {$j_offset}", ARRAY_A);
				if (!$j_batch) break;
				foreach ($j_batch as $j) {
					$jref = (string) $j['journey_ref'];
					$stops = isset($stops_by_journey[$jref]) ? $stops_by_journey[$jref] : array();
					if (count($stops) > 1) {
						usort($stops, function($a, $b) { return $a['ord'] <=> $b['ord']; });
					}
					$item = array(
						'ref' => $jref,
						'dir' => (string) $j['direction_ref'],
						'num' => (string) $j['train_number'],
						'fn' => (string) $j['footnote_ref'],
						'attr' => isset($j['attributes']) ? (string) $j['attributes'] : '',
						'stops' => $stops,
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
					$train_journey_count++;
					unset($stops_by_journey[$jref]);
				}
				$j_offset += $j_batch_size;
				if (count($j_batch) < $j_batch_size) break;
			}
			unset($stops_by_journey);
		}
		gzwrite($gz, ']}'); // Sluit train

		// 5. Bussen & Boten
		gzwrite($gz, ',"bus":{');

		// Stopplaces
		gzwrite($gz, '"stopplaces":[');
		$table_sp = $wpdb->prefix . 'ovhi_stopplaces';
		$first = true;
		$bus_stopplace_count = 0;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_sp))) {
			$rows = $wpdb->get_results('SELECT stopplace_code, stopplace_name, town, latitude, longitude FROM ' . $table_sp, ARRAY_A);
			if ($rows) {
				foreach ($rows as $r) {
					$item = array(
						'code' => (string) $r['stopplace_code'],
						'name' => trim((string) $r['stopplace_name']),
						'town' => trim((string) $r['town']),
						'lat' => (float) $r['latitude'],
						'lon' => (float) $r['longitude'],
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
					$bus_stopplace_count++;
				}
			}
		}
		gzwrite($gz, ']');

		// Lines
		gzwrite($gz, ',"lines":[');
		$table_lines = $wpdb->prefix . 'ovhi_lines';
		$first = true;
		$bus_line_count = 0;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_lines))) {
			$rows = $wpdb->get_results('SELECT line_ref, public_code, line_name, colour, text_colour, transport_mode FROM ' . $table_lines, ARRAY_A);
			if ($rows) {
				foreach ($rows as $r) {
					$item = array(
						'ref' => (string) $r['line_ref'],
						'code' => trim((string) $r['public_code']),
						'name' => trim((string) $r['line_name']),
						'color' => trim((string) $r['colour']),
						'text_color' => trim((string) $r['text_colour']),
						'mode' => strtolower(trim((string) $r['transport_mode'])) ?: 'bus',
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
					$bus_line_count++;
				}
			}
		}
		gzwrite($gz, ']');

		// Availability
		gzwrite($gz, ',"availability":[');
		$table_avail = $wpdb->prefix . 'ovhi_availability';
		$first = true;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_avail))) {
			$rows = $wpdb->get_results('SELECT availability_ref, from_date, to_date, valid_day_bits FROM ' . $table_avail, ARRAY_A);
			if ($rows) {
				foreach ($rows as $r) {
					$item = array(
						'ref' => (string) $r['availability_ref'],
						'from' => (string) $r['from_date'],
						'to' => (string) $r['to_date'],
						'bits' => (string) $r['valid_day_bits'],
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
				}
			}
		}
		gzwrite($gz, ']');

		// Patterns (Stop Offsets)
		gzwrite($gz, ',"patterns":[');
		$table_offsets = $wpdb->prefix . 'ovhi_stop_offsets';
		$table_ass = $wpdb->prefix . 'ovhi_assignments';
		$table_quays = $wpdb->prefix . 'ovhi_quays';
		$bus_pattern_count = 0;

		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_offsets))) {
			// Compacte mapping van stop_ref -> stopplace_code & quay_code
			$ref_to_stop = array();
			$ref_rows = $wpdb->get_results("SELECT ass.scheduled_stop_point_ref, q.stopplace_code, q.quay_code, q.quay_name FROM {$table_ass} ass INNER JOIN {$table_quays} q ON q.quay_code = ass.quay_code", ARRAY_A);
			if ($ref_rows) {
				foreach ($ref_rows as $rr) {
					$ref_to_stop[$rr['scheduled_stop_point_ref']] = array(
						'sp' => (string) $rr['stopplace_code'],
						'q' => (string) $rr['quay_code'],
						'qn' => trim((string) $rr['quay_name']),
					);
				}
			}
			unset($ref_rows);

			$current_pk = null;
			$current_pattern = null;
			$p_first = true;
			$p_offset = 0;
			$p_batch_size = 20000;

			while (true) {
				$offset_rows = $wpdb->get_results("SELECT service_journey_pattern_ref, time_demand_type_ref, scheduled_stop_point_ref, stop_order, offset_seconds, for_boarding, for_alighting, line_ref, direction_type FROM {$table_offsets} ORDER BY service_journey_pattern_ref ASC, time_demand_type_ref ASC, stop_order ASC LIMIT {$p_batch_size} OFFSET {$p_offset}", ARRAY_A);
				if (!$offset_rows) break;

				foreach ($offset_rows as $row) {
					$pk = $row['service_journey_pattern_ref'] . '|' . $row['time_demand_type_ref'];
					if ($pk !== $current_pk) {
						if ($current_pattern !== null) {
							gzwrite($gz, ($p_first ? '' : ',') . wp_json_encode($current_pattern));
							$p_first = false;
							$bus_pattern_count++;
						}
						$current_pk = $pk;
						$current_pattern = array(
							'p_ref' => (string) $row['service_journey_pattern_ref'],
							't_ref' => (string) $row['time_demand_type_ref'],
							'line' => (string) $row['line_ref'],
							'dir' => (string) $row['direction_type'],
							'stops' => array(),
						);
					}

					$s_info = isset($ref_to_stop[$row['scheduled_stop_point_ref']]) ? $ref_to_stop[$row['scheduled_stop_point_ref']] : array('sp' => '', 'q' => '', 'qn' => '');
					$current_pattern['stops'][] = array(
						'sp' => $s_info['sp'],
						'q' => $s_info['q'],
						'qn' => $s_info['qn'],
						'ord' => (int) $row['stop_order'],
						'sec' => (int) $row['offset_seconds'],
						'b' => (int) $row['for_boarding'],
						'a' => (int) $row['for_alighting'],
					);
				}

				$p_offset += $p_batch_size;
				if (count($offset_rows) < $p_batch_size) break;
			}

			if ($current_pattern !== null) {
				gzwrite($gz, ($p_first ? '' : ',') . wp_json_encode($current_pattern));
				$bus_pattern_count++;
			}
			unset($ref_to_stop);
		}
		gzwrite($gz, ']');

		// Journeys
		gzwrite($gz, ',"journeys":[');
		$table_bj = $wpdb->prefix . 'ovhi_journeys';
		$first = true;
		$bus_journey_count = 0;
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_bj))) {
			$b_offset = 0;
			$b_batch_size = 15000;
			while (true) {
				$rows = $wpdb->get_results("SELECT journey_ref, journey_number, service_journey_pattern_ref, time_demand_type_ref, availability_ref, departure_seconds FROM {$table_bj} ORDER BY departure_seconds ASC LIMIT {$b_batch_size} OFFSET {$b_offset}", ARRAY_A);
				if (!$rows) break;
				foreach ($rows as $r) {
					$item = array(
						'ref' => (string) $r['journey_ref'],
						'num' => (string) $r['journey_number'],
						'p_ref' => (string) $r['service_journey_pattern_ref'],
						't_ref' => (string) $r['time_demand_type_ref'],
						'avail' => (string) $r['availability_ref'],
						'dep' => (int) $r['departure_seconds'],
					);
					gzwrite($gz, ($first ? '' : ',') . wp_json_encode($item));
					$first = false;
					$bus_journey_count++;
				}
				$b_offset += $b_batch_size;
				if (count($rows) < $b_batch_size) break;
			}
		}
		gzwrite($gz, ']}'); // Sluit bus

		// Transfer map
		$transfer_map = array();
		if (class_exists('OV_Reisplanner') && method_exists('OV_Reisplanner', 'build_auto_transfer_map')) {
			$transfer_map = OV_Reisplanner::build_auto_transfer_map();
		}
		gzwrite($gz, ',"transfer_map":' . wp_json_encode($transfer_map));

		// Stats
		$stats = array(
			'train_stations' => $train_station_count,
			'train_journeys' => $train_journey_count,
			'bus_stopplaces' => $bus_stopplace_count,
			'bus_lines' => $bus_line_count,
			'bus_patterns' => $bus_pattern_count,
			'bus_journeys' => $bus_journey_count,
			'transfer_mappings' => count($transfer_map),
		);
		gzwrite($gz, ',"stats":' . wp_json_encode($stats));

		gzwrite($gz, '}');
		gzclose($gz);

		return $stats;
	}

	public static function push_timetable_to_vps() {
		$vps_url = self::get_vps_url();
		$token = self::get_vps_token();

		if (empty($vps_url)) {
			return new WP_Error('no_url', 'VPS URL is niet geconfigureerd.');
		}

		$temp_dir = get_temp_dir();
		$temp_file = wp_tempnam('ovrp_tt_', $temp_dir);
		if (!$temp_file) {
			$temp_file = tempnam(sys_get_temp_dir(), 'ovrp_tt_');
		}

		$stats = self::export_to_gzip_file($temp_file);
		if (is_wp_error($stats)) {
			if (file_exists($temp_file)) @unlink($temp_file);
			return $stats;
		}

		$compressed = file_get_contents($temp_file);
		$compressed_size = strlen($compressed);
		@unlink($temp_file);

		if ($compressed_size === 0) {
			return new WP_Error('empty_export', 'Het gegenereerde exportbestand was leeg.');
		}

		$endpoint = $vps_url . '/api/v1/sync/timetable';
		$headers = array(
			'Content-Type' => 'application/octet-stream',
			'Content-Encoding' => 'gzip',
			'Accept' => 'application/json',
			'X-Payload-Size' => (string) $compressed_size,
		);
		if (!empty($token)) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$start = microtime(true);
		$response = wp_remote_post($endpoint, array(
			'timeout' => 90,
			'headers' => $headers,
			'body' => $compressed,
		));

		unset($compressed); // Direct vrijgeven uit geheugen

		if (is_wp_error($response)) {
			$error_info = array(
				'timestamp' => current_time('mysql'),
				'success' => false,
				'message' => $response->get_error_message(),
				'stats' => $stats,
			);
			update_option(self::OPTION_LAST_SYNC, $error_info, false);
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);
		$duration = round(microtime(true) - $start, 2);

		if ($status_code !== 200 && $status_code !== 201) {
			$msg = 'VPS gaf HTTP status ' . $status_code . ': ' . wp_strip_all_tags(substr($body, 0, 300));
			$error_info = array(
				'timestamp' => current_time('mysql'),
				'success' => false,
				'message' => $msg,
				'stats' => $stats,
			);
			update_option(self::OPTION_LAST_SYNC, $error_info, false);
			return new WP_Error('vps_status', $msg);
		}

		$json_resp = json_decode($body, true);
		$sync_info = array(
			'timestamp' => current_time('mysql'),
			'success' => true,
			'duration_seconds' => $duration,
			'compressed_size_bytes' => $compressed_size,
			'stats' => $stats,
			'response' => $json_resp,
		);
		update_option(self::OPTION_LAST_SYNC, $sync_info, false);

		return $sync_info;
	}

	private static function rd_to_wgs84($x, $y) {
		$x = (float) $x;
		$y = (float) $y;
		if ($x == 0.0 && $y == 0.0) return array('lat' => 0.0, 'lon' => 0.0);
		if ($x > 0 && $x < 100000 && $y > 0 && $y < 100000) {
			$x *= 10;
			$y *= 10;
		}
		$dx = ($x - 155000) / 100000;
		$dy = ($y - 463000) / 100000;
		$lat = 52.15517 + (3235.65389 * $dy - 32.58297 * pow($dx, 2) - 0.24750 * pow($dy, 2) - 0.84978 * pow($dx, 2) * $dy - 0.06550 * pow($dy, 3)) / 3600;
		$lon = 5.387206 + (5260.52916 * $dx + 105.94684 * $dx * $dy + 2.45656 * $dx * pow($dy, 2) - 0.81885 * pow($dx, 3)) / 3600;
		return array('lat' => round($lat, 6), 'lon' => round($lon, 6));
	}

	/* =========================================================================
	   ADMIN PAGE & DIAGNOSTICS UI
	   ========================================================================= */

	public static function render_admin_page() {
		if (!current_user_can('manage_options')) {
			wp_die('Onvoldoende rechten.');
		}

		$vps_url = self::get_vps_url();
		$vps_token = self::get_vps_token();
		$auto_sync = (bool) get_option(self::OPTION_VPS_AUTO_SYNC, false);
		$use_router = (bool) get_option(self::OPTION_VPS_USE_ROUTER, false);
		$last_sync = get_option(self::OPTION_LAST_SYNC, array());

		?>
		<div class="wrap" style="max-width: 1000px;">
			<h1>Ovalino Reisplanner & VPS Synchronisatie</h1>
			<p>Beheer hier de verbinding tussen WordPress en de Ubuntu VPS (Ovalino Live) voor supersnelle real-time reisplanning.</p>

			<div style="display: grid; grid-template-columns: 2fr 1fr; gap: 20px; margin-top: 20px;">
				<div>
					<div class="card" style="padding: 16px 20px; max-width: 100%;">
						<h2>VPS Configuratie</h2>
						<form method="post" action="options.php">
							<?php settings_fields('ovrp_vps_settings'); ?>
							<table class="form-table" role="presentation">
								<tr>
									<th scope="row"><label for="<?php echo esc_attr(self::OPTION_VPS_URL); ?>">Ovalino Live VPS URL</label></th>
									<td>
										<input type="url" id="<?php echo esc_attr(self::OPTION_VPS_URL); ?>" name="<?php echo esc_attr(self::OPTION_VPS_URL); ?>" value="<?php echo esc_attr($vps_url); ?>" placeholder="http://jouw-vps-ip:8000" class="regular-text" />
										<p class="description">Het basisadres van jouw Ovalino Live VPS daemon (bijv. <code>http://123.45.67.89:8000</code>).</p>
									</td>
								</tr>
								<tr>
									<th scope="row"><label for="<?php echo esc_attr(self::OPTION_VPS_TOKEN); ?>">API Beveiligingstoken</label></th>
									<td>
										<input type="password" id="<?php echo esc_attr(self::OPTION_VPS_TOKEN); ?>" name="<?php echo esc_attr(self::OPTION_VPS_TOKEN); ?>" value="<?php echo esc_attr($vps_token); ?>" class="regular-text" placeholder="Optioneel (leeg laten indien geen token op VPS)" />
										<p class="description"><strong>Optioneel:</strong> Laat dit veld leeg als je geen token hebt ingesteld in <code>config.yaml</code> op de VPS. Als je de verbinding wilt beveiligen, kies je zelf een geheim wachtwoord en vul je dat hier in én in <code>config.yaml</code> (onder <code>wordpress.push_token</code>).</p>
									</td>
								</tr>
								<tr>
									<th scope="row">Automatische Sync</th>
									<td>
										<label>
											<input type="checkbox" name="<?php echo esc_attr(self::OPTION_VPS_AUTO_SYNC); ?>" value="1" <?php checked($auto_sync, true); ?> />
											Automatisch synchroniseren zodra een bus- of treinimport voltooit
										</label>
									</td>
								</tr>
								<tr>
									<th scope="row">VPS Router Inschakelen</th>
									<td>
										<label>
											<input type="checkbox" name="<?php echo esc_attr(self::OPTION_VPS_USE_ROUTER); ?>" value="1" <?php checked($use_router, true); ?> />
											Gebruik de VPS in-memory router voor de reisplanner (met automatische fallback naar PHP)
										</label>
									</td>
								</tr>
							</table>
							<?php submit_button('Instellingen opslaan'); ?>
						</form>
					</div>

					<div class="card" style="padding: 16px 20px; max-width: 100%; margin-top: 20px;">
						<h2>Handmatige Dienstregeling Synchronisatie</h2>
						<p>Verstuur de complete gecombineerde dienstregeling (bussen, treinen en veerdiensten) gecomprimeerd naar de VPS.</p>
						<p>
							<button type="button" id="ovrp-sync-now-btn" class="button button-primary button-hero">Nu synchroniseren met VPS</button>
							<button type="button" id="ovrp-test-conn-btn" class="button button-secondary button-hero" style="margin-left: 10px;">Test Verbinding</button>
						</p>
						<div id="ovrp-sync-status" style="margin-top: 15px; font-size: 14px; font-weight: 600;"></div>
					</div>
				</div>

				<div>
					<div class="card" style="padding: 16px 20px; max-width: 100%;">
						<h3>Laatste Sync Status</h3>
						<?php if (!empty($last_sync)) : ?>
							<p>
								<strong>Tijdstip:</strong> <?php echo esc_html(isset($last_sync['timestamp']) ? $last_sync['timestamp'] : '-'); ?><br>
								<strong>Status:</strong> 
								<?php if (!empty($last_sync['success'])) : ?>
									<span style="color: #46b450; font-weight: bold;">✔ Geslaagd</span> (<?php echo esc_html(isset($last_sync['duration_seconds']) ? $last_sync['duration_seconds'] . 's' : ''); ?>)
								<?php else : ?>
									<span style="color: #dc3232; font-weight: bold;">✖ Mislukt</span>: <?php echo esc_html(isset($last_sync['message']) ? $last_sync['message'] : 'Fout'); ?>
								<?php endif; ?>
							</p>
							<?php if (!empty($last_sync['stats'])) : ?>
								<h4 style="margin-bottom: 5px;">Geëxporteerde data:</h4>
								<ul style="margin-top: 0; padding-left: 18px; font-size: 13px;">
									<li>Treinstations: <strong><?php echo esc_html((string) $last_sync['stats']['train_stations']); ?></strong></li>
									<li>Treinritten: <strong><?php echo esc_html((string) $last_sync['stats']['train_journeys']); ?></strong></li>
									<li>Bushaltes / Havens: <strong><?php echo esc_html((string) $last_sync['stats']['bus_stopplaces']); ?></strong></li>
									<li>Buslijnen: <strong><?php echo esc_html((string) $last_sync['stats']['bus_lines']); ?></strong></li>
									<li>Bus/Bootritten: <strong><?php echo esc_html((string) $last_sync['stats']['bus_journeys']); ?></strong></li>
								</ul>
								<?php if (!empty($last_sync['compressed_size_bytes'])) : ?>
									<p style="font-size: 12px; opacity: 0.8;">Gecomprimeerde grootte: <?php echo esc_html(round($last_sync['compressed_size_bytes'] / 1024, 1)); ?> KB (Oorspronkelijk: <?php echo esc_html(round($last_sync['raw_size_bytes'] / 1024 / 1024, 2)); ?> MB)</p>
								<?php endif; ?>
							<?php endif; ?>
						<?php else : ?>
							<p style="color: #666;">Nog niet gesynchroniseerd.</p>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</div>

		<script>
		(function(){
			var syncBtn = document.getElementById("ovrp-sync-now-btn");
			var testBtn = document.getElementById("ovrp-test-conn-btn");
			var statusDiv = document.getElementById("ovrp-sync-status");
			var nonce = <?php echo wp_json_encode(wp_create_nonce(self::NONCE_SYNC)); ?>;

			if (testBtn) {
				testBtn.addEventListener("click", function(){
					statusDiv.innerHTML = "<span class=\"spinner is-active\" style=\"float:none; margin:0 5px 0 0;\"></span> Verbinding testen...";
					testBtn.disabled = true;

					var data = new FormData();
					data.append("action", "ovrp_vps_test_connection");
					data.append("nonce", nonce);

					fetch(ajaxurl, { method: "POST", body: data })
						.then(function(r){
							return r.text().then(function(txt){
								try {
									return JSON.parse(txt);
								} catch(e) {
									var clean = txt.replace(/<[^>]*>?/gm, ' ').replace(/\s+/g, ' ').trim();
									throw new Error(clean.substring(0, 250) || ("Serverfout HTTP " + r.status));
								}
							});
						})
						.then(function(res){
							testBtn.disabled = false;
							if(res && res.success){
								statusDiv.innerHTML = "<span style=\"color:#46b450;\">✔ " + (res.data.message || "Online") + " (" + res.data.latency_ms + " ms)</span>";
							} else {
								statusDiv.innerHTML = "<span style=\"color:#dc3232;\">✖ " + (res.data && res.data.message ? res.data.message : "Mislukt") + "</span>";
							}
						})
						.catch(function(err){
							testBtn.disabled = false;
							statusDiv.innerHTML = "<span style=\"color:#dc3232;\">✖ Netwerkfout bij aanroep admin-ajax: " + err + "</span>";
						});
				});
			}

			if (syncBtn) {
				syncBtn.addEventListener("click", function(){
					if (!confirm("Weet je zeker dat je de complete dienstregeling wilt exporteren en uploaden naar de VPS?")) {
						return;
					}
					statusDiv.innerHTML = "<span class=\"spinner is-active\" style=\"float:none; margin:0 5px 0 0;\"></span> Data exporteren en verzenden naar VPS (kan 10-30s duren)...";
					syncBtn.disabled = true;

					var data = new FormData();
					data.append("action", "ovrp_vps_sync_now");
					data.append("nonce", nonce);

					fetch(ajaxurl, { method: "POST", body: data })
						.then(function(r){
							return r.text().then(function(txt){
								try {
									return JSON.parse(txt);
								} catch(e) {
									var clean = txt.replace(/<[^>]*>?/gm, ' ').replace(/\s+/g, ' ').trim();
									throw new Error(clean.substring(0, 250) || ("Serverfout HTTP " + r.status));
								}
							});
						})
						.then(function(res){
							syncBtn.disabled = false;
							if(res && res.success){
								statusDiv.innerHTML = "<span style=\"color:#46b450;\">✔ Synchronisatie voltooid in " + res.data.duration_seconds + "s! Pagina herlaadt...</span>";
								setTimeout(function(){ window.location.reload(); }, 1500);
							} else {
								statusDiv.innerHTML = "<span style=\"color:#dc3232;\">✖ Sync mislukt: " + (res.data && res.data.message ? res.data.message : "Onbekende fout") + "</span>";
							}
						})
						.catch(function(err){
							syncBtn.disabled = false;
							statusDiv.innerHTML = "<span style=\"color:#dc3232;\">✖ Netwerkfout tijdens sync: " + err + "</span>";
						});
				});
			}
		})();
		</script>
		<?php
	}
}

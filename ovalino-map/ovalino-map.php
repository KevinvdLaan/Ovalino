<?php
/**
 * Plugin Name: Ovalino Map
 * Description: Interactieve kaart met alle haltes en treinstations voor Ovalino.
 * Version: 1.5.10
 * Author: Kevin van der Laan
 * License: GPL-2.0-or-later
 * Requires Plugins: ov-halte-importer, ov-trein-dienstregeling
 */

if (!defined('ABSPATH')) {
	exit;
}

class Ovalino_Map {
	const VERSION = '1.5.10';
	const FRONTEND_STYLE = 'ovalino-map-style';
	const FRONTEND_SCRIPT = 'ovalino-map-script';

	public static function init() {
		add_shortcode('ov_reisplanner_map', array(__CLASS__, 'render_map_shortcode'));
		add_action('wp_ajax_ovrp_get_stops', array(__CLASS__, 'ajax_get_stops'));
		add_action('wp_ajax_nopriv_ovrp_get_stops', array(__CLASS__, 'ajax_get_stops'));
		add_action('wp_ajax_ovrp_get_departures', array(__CLASS__, 'ajax_get_departures'));
		add_action('wp_ajax_nopriv_ovrp_get_departures', array(__CLASS__, 'ajax_get_departures'));
		add_action('wp_ajax_ovrp_get_routes', array(__CLASS__, 'ajax_get_routes'));
		add_action('wp_ajax_nopriv_ovrp_get_routes', array(__CLASS__, 'ajax_get_routes'));
		add_action('wp_ajax_ovrp_get_train_route', array(__CLASS__, 'ajax_get_train_route'));
		add_action('wp_ajax_nopriv_ovrp_get_train_route', array(__CLASS__, 'ajax_get_train_route'));
		add_action('admin_init', array(__CLASS__, 'maybe_cleanup_legacy_db_transients'));
	}

	private static function table($prefix, $suffix) {
		global $wpdb;
		return $wpdb->prefix . $prefix . '_' . $suffix;
	}

	private static function normalize_quay_code($value) {
		$value = trim((string) $value);
		if ($value === '') {
			return '';
		}
		if (strpos($value, 'NL:Q:') === 0) {
			return $value;
		}
		if (preg_match('/^\d+$/', $value)) {
			return 'NL:Q:' . $value;
		}
		return $value;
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

	private static function get_stop_page_links() {
		global $wpdb;
		static $cache = null;
		if ($cache !== null) {
			return $cache;
		}
		$cache = array('stopplace' => array(), 'user_stop' => array(), 'quay' => array(), 'station' => array());
		$posts = $wpdb->get_results("SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE '%[ov_halte%'", ARRAY_A);
		foreach ($posts as $post) {
			$url = get_permalink((int) $post['ID']);
			if (!$url) {
				continue;
			}
			if (preg_match_all('/\b(stopplace|stopplaces|user_stop|user_stops|quay|quays|station|stations)\s*=\s*"([^"]+)"/i', $post['post_content'], $matches, PREG_SET_ORDER)) {
				foreach ($matches as $match) {
					$codes = preg_split('/[\s,;|]+/', $match[2]);
					foreach ($codes as $code) {
						$code = trim($code);
						if ($code === '') {
							continue;
						}
						$lower_match = strtolower($match[1]);
						if (strpos($lower_match, 'stopplace') === 0) {
							$cache['stopplace'][self::normalize_stopplace_code($code)] = $url;
						} elseif (strpos($lower_match, 'user_stop') === 0) {
							$cache['user_stop'][$code] = $url;
						} elseif (strpos($lower_match, 'quay') === 0) {
							$cache['quay'][self::normalize_quay_code($code)] = $url;
						} elseif (strpos($lower_match, 'station') === 0) {
							$cache['station'][strtolower($code)] = $url;
						}
					}
				}
			}
		}
		return $cache;
	}

	private static function get_page_url_by_shortcode($shortcode) {
		global $wpdb;
		$post_id = $wpdb->get_var($wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE %s LIMIT 1",
			'%' . $shortcode . '%'
		));
		if ($post_id) {
			return get_permalink((int) $post_id);
		}
		return '';
	}

	private static function get_line_schedule_page_url() {
		$url = self::get_page_url_by_shortcode('[ov_lijn_dienstregeling]');
		return $url ?: home_url('/dienstregeling/');
	}

	private static function get_boat_schedule_page_url() {
		$url = self::get_page_url_by_shortcode('[ovalino_boot]');
		if (!$url) {
			$url = self::get_page_url_by_shortcode('[ov_boot_dienstregeling]');
		}
		return $url ?: home_url('/veerdienstregeling/');
	}

	private static function get_train_schedule_page_url() {
		$url = self::get_page_url_by_shortcode('[ov_trein_dienstregeling]');
		return $url ?: home_url('/treindienstregeling/');
	}

	public static function render_map_shortcode($atts) {
		$raw_atts = is_array($atts) ? $atts : array();
		$has_custom_view = (
			(isset($raw_atts['center_lat']) && trim((string) $raw_atts['center_lat']) !== '') ||
			(isset($raw_atts['center_lon']) && trim((string) $raw_atts['center_lon']) !== '') ||
			(isset($raw_atts['zoom']) && trim((string) $raw_atts['zoom']) !== '')
		);

		$atts = shortcode_atts(
			array(
				'center_lat' => '53.0800',
				'center_lon' => '6.6700',
				'zoom'       => '8',
				'height'     => '600px',
			),
			$raw_atts,
			'ov_reisplanner_map'
		);

		self::enqueue_assets();

		$hidden_lines = get_option('ovld_hidden_lines', array());
		if (!is_array($hidden_lines)) {
			$hidden_lines = array();
		}
		$hidden_boat_lines = get_option('ovbo_hidden_lines', array());
		if (!is_array($hidden_boat_lines)) {
			$hidden_boat_lines = array();
		}
		$popup_bus_types = array('Q-link', 'Qliner', 'Buurtbus', 'Nachtbus', 'Belbus', 'Cityline', 'FlexRRReis', 'BuurtRRReis');
		$line_types = get_option('ovld_line_types', array());
		if (!is_array($line_types)) {
			$line_types = array();
		}
		$line_types = array_filter($line_types, function ($bus_type) use ($popup_bus_types) {
			return in_array($bus_type, $popup_bus_types, true);
		});

		$config = array(
			'centerLat'       => (float) $atts['center_lat'],
			'centerLon'       => (float) $atts['center_lon'],
			'defaultZoom'     => (int) $atts['zoom'],
			'defaultBounds'   => array(array(52.61, 6.11), array(53.55, 7.23)),
			'hasCustomView'   => $has_custom_view,
			'ajaxUrl'         => admin_url('admin-ajax.php'),
			'scheduleBaseUrl' => home_url('/'),
			'lineScheduleUrl' => self::get_line_schedule_page_url(),
			'boatScheduleUrl' => self::get_boat_schedule_page_url(),
			'trainScheduleUrl' => self::get_train_schedule_page_url(),
			'hiddenLines'     => $hidden_lines,
			'hiddenBoatLines' => $hidden_boat_lines,
			'lineTypes'       => $line_types,
		);

		$config_js = '<script type="text/javascript">window.ovrepMapConfig = ' . json_encode($config) . ';</script>';

		return '<div id="ovrp-map" style="height:' . esc_attr($atts['height']) . '; position: relative;"></div>' . $config_js;
	}

	public static function ajax_get_stops() {
		global $wpdb;

		$north = isset($_GET['north']) ? (float) $_GET['north'] : 0;
		$south = isset($_GET['south']) ? (float) $_GET['south'] : 0;
		$east  = isset($_GET['east'])  ? (float) $_GET['east']  : 0;
		$west  = isset($_GET['west'])  ? (float) $_GET['west']  : 0;
		$zoom  = isset($_GET['zoom'])  ? (int) $_GET['zoom']    : 8;
 
		$hidden_lines = get_option('ovld_hidden_lines', array());
		if (!is_array($hidden_lines)) {
			$hidden_lines = array();
		}
		$hidden_lines = array_values(array_filter(array_map('trim', $hidden_lines), 'strlen'));
		sort($hidden_lines);

		$hidden_boat_lines = get_option('ovbo_hidden_lines', array());
		if (!is_array($hidden_boat_lines)) {
			$hidden_boat_lines = array();
		}
		$hidden_boat_lines = array_values(array_filter(array_map('trim', $hidden_boat_lines), 'strlen'));
		sort($hidden_boat_lines);

		$hidden_directions = get_option('ovtd_hidden_directions', array());
		if (!is_array($hidden_directions)) {
			$hidden_directions = array();
		}
		$hidden_directions = array_values(array_filter(array_map('trim', $hidden_directions), 'strlen'));
		$hidden_schedule_directions = get_option('ovtd_hidden_schedule_directions', array());
		if (!is_array($hidden_schedule_directions)) {
			$hidden_schedule_directions = array();
		}
		$hidden_directions = array_values(array_unique(array_merge(
			$hidden_directions,
			array_values(array_filter(array_map('trim', $hidden_schedule_directions), 'strlen'))
		)));
		sort($hidden_directions);

		$cache_key = 'ovmap_stops_v23_' . md5($north . $south . $east . $west . $zoom . '|' . implode(',', $hidden_lines) . '|' . implode(',', $hidden_boat_lines) . '|' . implode(',', $hidden_directions));
		$cached_results = self::cache_get($cache_key);
		if ($cached_results !== false) {
			wp_send_json_success($cached_results);
		}

		$stops = array();

		// Behoud de huidige actuele OV-dag uitsluitend voor de paginalinks
		$link_map = self::get_stop_page_links();

		// 1. Bus & Boat Stops
		if ($wpdb->get_var("SHOW TABLES LIKE '" . self::table('ovhi', 'stopplaces') . "'")) {
			$bus_sql = "
				SELECT sp.stopplace_code, sp.stopplace_name, q.latitude, q.longitude, q.quay_code, q.quay_name,
				       q.wheelchair_access, q.shelter, q.bicycle_parking, q.toilet_available,
				       GROUP_CONCAT(DISTINCT CONCAT(IFNULL(l.public_code, sl.line_ref), '|', IFNULL(l.colour,''), '|', IFNULL(l.text_colour,''), '|', sl.line_ref, '|', IFNULL(sl.direction_type, 'outbound'), '|', IFNULL(l.transport_mode, 'bus')) SEPARATOR '###') as lines_data,
				       MAX(ss.user_stop_code) as user_stop_code,
				       MAX(ss.stop_name) as stop_name
				FROM " . self::table('ovhi', 'stopplaces') . " sp
				INNER JOIN " . self::table('ovhi', 'quays') . " q ON q.stopplace_code = sp.stopplace_code
				LEFT JOIN " . self::table('ovhi', 'stop_lines') . " sl ON sl.quay_code = q.quay_code
				LEFT JOIN " . self::table('ovhi', 'lines') . " l ON l.line_ref = sl.line_ref
				LEFT JOIN " . self::table('ovhi', 'assignments') . " ass ON ass.quay_code = q.quay_code
				LEFT JOIN " . self::table('ovhi', 'scheduled_stops') . " ss ON ss.scheduled_stop_point_ref = ass.scheduled_stop_point_ref
				WHERE q.latitude BETWEEN %f AND %f
				AND q.longitude BETWEEN %f AND %f
				AND q.latitude != 0 AND q.longitude != 0
				GROUP BY q.quay_code
			";
			$bus_results = $wpdb->get_results($wpdb->prepare($bus_sql, $south, $north, $west, $east), ARRAY_A);

			foreach ($bus_results as $row) {
				$lines = array();
				$has_bus = false;
				$has_boat = false;
				if (!empty($row['lines_data'])) {
					$parts = explode('###', $row['lines_data']);
					foreach ($parts as $part) {
						$l = explode('|', $part, 6);
						if (count($l) >= 4 && trim($l[0]) !== '') {
							$line_name = trim($l[0]);
							if (strpos($line_name, ':') !== false) {
								$parts_ref = explode(':', $line_name);
								$line_name = end($parts_ref);
							}
							$line_ref = trim($l[3]);
							$transport_mode = isset($l[5]) ? trim((string) $l[5]) : 'bus';
							$is_boat = ($transport_mode === 'water');

							if ($is_boat) {
								if ($line_ref !== '' && in_array($line_ref, $hidden_boat_lines, true)) {
									continue;
								}
								$has_boat = true;
								$line_name = 'Veer';
							} else {
								if ($line_ref !== '' && in_array($line_ref, $hidden_lines, true)) {
									continue;
								}
								$has_bus = true;
							}

							$lines[] = array(
								'name'          => $line_name,
								'colour'        => trim($l[1]) ?: '#861121',
								'textColour'    => trim($l[2]) ?: '#ffffff',
								'lineRef'       => $line_ref,
								'direction'     => isset($l[4]) ? trim($l[4]) : 'outbound',
								'transportMode' => $transport_mode,
							);
						}
					}
				}

				$platform_label = '';
				$stop_name = !empty($row['stop_name']) ? trim($row['stop_name']) : '';
				
				if ($stop_name !== '' && strtolower($stop_name) !== strtolower($row['stopplace_name'])) {
					if (preg_match('/\(\s*Perron\s+([^)]+)\)\s*$/i', $stop_name, $matches)) {
						$platform_label = 'Perron: ' . trim($matches[1]);
					}
				}

				$stopplace_code = self::normalize_stopplace_code($row['stopplace_code']);
				$quay_code = self::normalize_quay_code($row['quay_code']);
				$user_stop_code = isset($row['user_stop_code']) ? trim($row['user_stop_code']) : '';
				
				$departures_url = '';
				if ($stopplace_code !== '' && isset($link_map['stopplace'][$stopplace_code])) {
					$departures_url = $link_map['stopplace'][$stopplace_code];
				} elseif ($quay_code !== '' && isset($link_map['quay'][$quay_code])) {
					$departures_url = $link_map['quay'][$quay_code];
				} elseif ($user_stop_code !== '' && isset($link_map['user_stop'][$user_stop_code])) {
					$departures_url = $link_map['user_stop'][$user_stop_code];
				}

				if (empty($lines)) {
					continue;
				}

				$stop_type = ($has_boat && !$has_bus) ? 'boat' : 'bus';

				$stops[] = array(
					'type'  => $stop_type,
					'lat'   => (float) $row['latitude'],
					'lon'   => (float) $row['longitude'],
					'name'  => $row['stopplace_name'],
					'code'  => $row['quay_code'],
					'lines' => $lines,
					'platform' => $platform_label,
					'wheelchair_accessible' => in_array(strtolower(trim((string) $row['wheelchair_access'])), array('true', '1', 'yes', 'ja'), true),
					'has_shelter' => (bool) $row['shelter'],
					'has_bicycle_parking' => (bool) $row['bicycle_parking'],
					'has_toilet' => (bool) $row['toilet_available'],
					'departures' => array(),
					'departures_url' => $departures_url,
				);
			}
		}

		// 2. Train Stations
		if ($wpdb->get_var("SHOW TABLES LIKE '" . self::table('ovtd', 'stations') . "'")) {
			$stations_cache_key = 'ovmap_stations_wgs84_v3';
			$stations_wgs84 = self::cache_get($stations_cache_key);

			if ($stations_wgs84 === false) {
				$stations_wgs84 = array();
				$stations = $wpdb->get_results("SELECT station_code, station_name, x, y, attributes FROM " . self::table('ovtd', 'stations'), ARRAY_A);
				foreach ($stations as $s) {
					$coords = self::rd_to_wgs84($s['x'], $s['y']);
					$stations_wgs84[] = array(
						'code' => $s['station_code'],
						'name' => $s['station_name'],
						'lat'  => $coords['lat'],
						'lon'  => $coords['lon'],
						'attributes' => isset($s['attributes']) ? $s['attributes'] : '',
					);
				}
				self::cache_set($stations_cache_key, $stations_wgs84, DAY_IN_SECONDS);
			}

			$visible_stations = array();
			$visible_station_codes = array();
			foreach ($stations_wgs84 as $s) {
				if ($s['lat'] >= $south && $s['lat'] <= $north && $s['lon'] >= $west && $s['lon'] <= $east) {
					$visible_stations[] = $s;
					$visible_station_codes[] = $s['code'];
				}
			}
			$train_directions_by_station = self::get_train_directions_for_stations($visible_station_codes, $hidden_directions);

			foreach ($visible_stations as $s) {
					$station_key = strtolower(trim((string) $s['code']));
					$directions = isset($train_directions_by_station[$station_key]) ? $train_directions_by_station[$station_key] : array();
					if (empty($directions)) continue;

					// Bushaltes tonen alleen het lijnnummer in de bol, want dat
					// is al uniek genoeg. Treinen zonder eigen lijnnummer
					// (nu nog bijna alle NS-treinen) delen dezelfde korte
					// code (IC/Sto/Snl) voor meerdere bestemmingen — daarom
					// zetten we de bestemming in dat geval in de bol zelf
					// ("IC richting Veendam"), zodat het niet lijkt op één
					// echte lijn. Heeft de richting wél een lijncode (bv.
					// "RE1"), dan staat alleen die code in de bol, net als
					// bij bussen.
					$train_lines = array();
					foreach ($directions as $direction) {
						$direction_ref = isset($direction['ref']) ? trim((string) $direction['ref']) : '';
						if ($direction_ref !== '' && in_array($direction_ref, $hidden_directions, true)) {
							continue;
						}
						$badge = isset($direction['badge']) ? trim((string) $direction['badge']) : '';
						$line_code = isset($direction['line_code']) ? trim((string) $direction['line_code']) : '';
						$destination = isset($direction['label']) ? trim((string) $direction['label']) : '';

						if ($badge === '') {
							continue;
						}

						$pill_label = ($line_code !== '' || $destination === '')
							? $badge
							: $badge . ' richting ' . $destination;

						if (isset($train_lines[$pill_label])) {
							continue;
						}

						$train_lines[$pill_label] = array(
							'name'       => $pill_label,
							'colour'     => '#861121',
							'textColour' => '#ffffff',
							'lineRef'    => (string) $direction['ref'],
							'direction'  => 'outbound',
						);
					}

					if (empty($train_lines)) {
						continue;
					}

					$departures = array();
					$station_code = strtolower($s['code']);
					$departures_url = isset($link_map['station'][$station_code]) ? $link_map['station'][$station_code] : '';
					$station_attributes = array_map('trim', explode(',', (string) $s['attributes']));

					$stops[] = array(
						'type'  => 'train',
						'lat'   => $s['lat'],
						'lon'   => $s['lon'],
						'name'  => $s['name'],
						'code'  => $s['code'],
						'lines' => array_values($train_lines),
						'platform' => '',
						'wheelchair_accessible' => in_array('TGST', $station_attributes, true),
						'departures' => $departures,
						'departures_url' => $departures_url,
					);
			}
		}

		if (count($stops) > 5000) {
			$stops = array_slice($stops, 0, 5000);
		}

		self::cache_set($cache_key, $stops, 2 * MINUTE_IN_SECONDS);
		wp_send_json_success($stops);
	}

	public static function ajax_get_departures() {
		$stop_type = isset($_GET['stop_type']) ? sanitize_key(wp_unslash($_GET['stop_type'])) : '';
		$stop_code = isset($_GET['stop_code']) ? sanitize_text_field(wp_unslash($_GET['stop_code'])) : '';
		if (!in_array($stop_type, array('bus', 'boat', 'train'), true) || $stop_code === '') {
			wp_send_json_error(array('message' => 'Ongeldige halteaanvraag.'), 400);
		}

		$now = time();
		$two_hours_later = $now + (2 * HOUR_IN_SECONDS);
		$hidden_lines = self::normalize_hidden_values(get_option('ovld_hidden_lines', array()));
		$hidden_boat_lines = self::normalize_hidden_values(get_option('ovbo_hidden_lines', array()));
		$bus_import = get_option('ovhi_import_info', array());
		$train_import = get_option('ovtd_import_info', array());
		$cache_key = 'ovmap_popup_departures_v1_' . md5(implode('|', array(
			$stop_type,
			$stop_code,
			self::get_service_date_for_timestamp($now),
			isset($bus_import['imported_at']) ? $bus_import['imported_at'] : '',
			isset($train_import['imported_at']) ? $train_import['imported_at'] : '',
			(string) get_option('ovhi_live_delay_last_sync', ''),
			implode(',', $hidden_lines),
			implode(',', $hidden_boat_lines),
		)));
		$cached_departures = self::cache_get($cache_key);
		if (is_array($cached_departures)) {
			wp_send_json_success($cached_departures);
		}

		if ($stop_type === 'train') {
			if (!class_exists('OV_Trein_Dienstregeling')
				|| !is_callable(array('OV_Trein_Dienstregeling', 'find_next_departures_at_station'))) {
				wp_send_json_error(array('message' => 'Treinvertrektijden zijn niet beschikbaar.'), 503);
			}
			$departures = self::get_train_popup_departures($stop_code, $now, $two_hours_later);
		} else {
			$timezone = wp_timezone();
			$dt_now = (new DateTimeImmutable('@' . $now))->setTimezone($timezone);
			$dt_later = (new DateTimeImmutable('@' . $two_hours_later))->setTimezone($timezone);
			$service_dates = array_unique(array(
				self::get_service_date_for_timestamp($now),
				self::get_service_date_for_timestamp($two_hours_later),
				$dt_now->format('Y-m-d'),
				$dt_later->format('Y-m-d'),
			));
			$departures_by_quay = self::get_batch_departures(
				array($stop_code),
				$now,
				$two_hours_later,
				$service_dates,
				$hidden_lines,
				$hidden_boat_lines
			);
			$departures = isset($departures_by_quay[$stop_code]) ? $departures_by_quay[$stop_code] : array();
		}

		self::cache_set($cache_key, $departures, 30);
		wp_send_json_success($departures);
	}

	private static function get_train_popup_departures($station_code, $now, $two_hours_later) {
		$live_train_items = OV_Trein_Dienstregeling::find_next_departures_at_station(
			$station_code,
			200,
			self::get_train_schedule_page_url()
		);
		$departures = array();
		foreach ($live_train_items as $live_item) {
			if (empty($live_item['popup_departure'])) {
				continue;
			}
			$live_departure = $live_item['popup_departure'];
			$departure_timestamp = isset($live_departure['timestamp']) ? (int) $live_departure['timestamp'] : 0;
			if ($departure_timestamp >= $now && $departure_timestamp <= $two_hours_later) {
				$departures[] = $live_departure;
			}
		}
		usort($departures, function ($a, $b) {
			$a_time = isset($a['timestamp']) ? (int) $a['timestamp'] : 0;
			$b_time = isset($b['timestamp']) ? (int) $b['timestamp'] : 0;
			return $a_time <=> $b_time;
		});
		$next_departure_per_connection = array();
		foreach ($departures as $departure) {
			$connection_ref = isset($departure['lineRef']) ? trim((string) $departure['lineRef']) : '';
			if ($connection_ref === '') {
				$connection_ref = (isset($departure['line']) ? (string) $departure['line'] : '') . '|' . (isset($departure['destination']) ? (string) $departure['destination'] : '');
			}
			if (!isset($next_departure_per_connection[$connection_ref])) {
				$next_departure_per_connection[$connection_ref] = $departure;
			}
		}
		$departures = array_values($next_departure_per_connection);
		if (count($departures) > 8) {
			$thirty_minutes_later = $now + (30 * MINUTE_IN_SECONDS);
			$departures = array_values(array_filter($departures, function ($departure) use ($now, $thirty_minutes_later) {
				$departure_timestamp = isset($departure['timestamp']) ? (int) $departure['timestamp'] : 0;
				return $departure_timestamp >= $now && $departure_timestamp <= $thirty_minutes_later;
			}));
		}
		return $departures;
	}

	public static function ajax_get_routes() {
		global $wpdb;

		$north = isset($_GET['north']) ? (float) $_GET['north'] : 0;
		$south = isset($_GET['south']) ? (float) $_GET['south'] : 0;
		$east = isset($_GET['east']) ? (float) $_GET['east'] : 0;
		$west = isset($_GET['west']) ? (float) $_GET['west'] : 0;
		if ($north < $south || $north > 90 || $south < -90 || $east < -180 || $east > 180 || $west < -180 || $west > 180 || $east < $west) {
			wp_send_json_error(array('message' => 'Ongeldige kaartgrenzen.'), 400);
		}

		$hidden_lines = self::normalize_hidden_values(get_option('ovld_hidden_lines', array()));
		$hidden_boat_lines = self::normalize_hidden_values(get_option('ovbo_hidden_lines', array()));
		$hidden_directions = self::normalize_hidden_values(get_option('ovtd_hidden_directions', array()));
		$hidden_schedule_directions = self::normalize_hidden_values(get_option('ovtd_hidden_schedule_directions', array()));

		$bus_import = get_option('ovhi_import_info', array());
		$train_import = get_option('ovtd_import_info', array());
		$cache_key = 'ovmap_routes_v8_' . md5(implode('|', array(
			$north,
			$south,
			$east,
			$west,
			implode(',', $hidden_lines),
			implode(',', $hidden_boat_lines),
			implode(',', $hidden_directions),
			implode(',', $hidden_schedule_directions),
			isset($bus_import['imported_at']) ? $bus_import['imported_at'] : '',
			isset($train_import['imported_at']) ? $train_import['imported_at'] : '',
			self::get_train_service_date_string(),
		)));
		$cached_routes = self::cache_get($cache_key);
		if (is_array($cached_routes)) {
			wp_send_json_success($cached_routes);
		}

		$routes = array();
		$shape_table = self::table('ovhi', 'route_shapes');
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($shape_table))) === $shape_table) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT rs.route_ref, rs.line_ref, rs.direction_type, rs.transport_mode, rs.geometry_json,
					        l.public_code, l.line_name, l.colour, l.text_colour
					 FROM $shape_table rs
					 INNER JOIN " . self::table('ovhi', 'lines') . " l ON l.line_ref = rs.line_ref
					 WHERE rs.min_lat <= %f AND rs.max_lat >= %f
					   AND rs.min_lon <= %f AND rs.max_lon >= %f
					   AND rs.transport_mode IN ('bus', 'water')",
					$north,
					$south,
					$east,
					$west
				),
				ARRAY_A
			);

			foreach ((array) $rows as $row) {
				$is_boat = isset($row['transport_mode']) && $row['transport_mode'] === 'water';
				$line_ref = trim((string) $row['line_ref']);
				if ($line_ref === '' || in_array($line_ref, $is_boat ? $hidden_boat_lines : $hidden_lines, true)) {
					continue;
				}
				$coordinates = json_decode((string) $row['geometry_json'], true);
				if (!is_array($coordinates)) {
					continue;
				}
				$coordinates = self::clip_route_coordinates_to_bounds($coordinates, $north, $south, $east, $west);
				if (empty($coordinates)) {
					continue;
				}

				$line_name = trim((string) $row['public_code']);
				if ($line_name === '') {
					$line_name = trim((string) $row['line_name']);
				}
				if (strpos($line_name, ':') !== false) {
					$line_name_parts = explode(':', $line_name);
					$line_name = end($line_name_parts);
				}
				if ($is_boat && $line_name === '') {
					$line_name = 'Veer';
				}

				$routes[] = array(
					'coordinates' => $coordinates,
					'connections' => array(array(
						'ref' => $line_ref,
						'name' => $line_name,
						'direction' => trim((string) $row['direction_type']),
						'transportMode' => $is_boat ? 'water' : 'bus',
						'colour' => trim((string) $row['colour']),
						'textColour' => trim((string) $row['text_colour']),
					)),
				);
			}
		}

		$hidden_train_directions = array_values(array_unique(array_merge($hidden_directions, $hidden_schedule_directions)));
		$train_station_codes = array();
		if (self::get_ns_route_api_key() !== '') {
			$train_station_codes = self::get_train_station_codes_for_bounds($north, $south, $east, $west);
			sort($train_station_codes, SORT_STRING);
		}
		$train_directions = self::get_train_route_refs_for_bounds(
			$hidden_train_directions,
			$train_station_codes
		);
		$train_route_context = md5(implode('|', array(
			implode(',', $train_station_codes),
			isset($train_import['imported_at']) ? $train_import['imported_at'] : '',
			self::get_train_service_date_string(),
		)));

		$response = array(
			'routes' => $routes,
			'trainDirections' => $train_directions,
			'trainRouteContext' => $train_route_context,
		);
		self::cache_set($cache_key, $response, 2 * MINUTE_IN_SECONDS);
		wp_send_json_success($response);
	}

	private static function clip_route_coordinates_to_bounds(array $coordinates, $north, $south, $east, $west) {
		$segments = array();
		$current = array();
		$point_count = count($coordinates);
		for ($i = 1; $i < $point_count; $i++) {
			$start = $coordinates[$i - 1];
			$end = $coordinates[$i];
			if (!isset($start[0], $start[1], $end[0], $end[1])
				|| !is_numeric($start[0]) || !is_numeric($start[1])
				|| !is_numeric($end[0]) || !is_numeric($end[1])) {
				if (count($current) >= 2) {
					$segments[] = $current;
				}
				$current = array();
				continue;
			}

			$clipped = self::clip_route_segment_to_bounds($start, $end, $north, $south, $east, $west);
			if ($clipped === null) {
				if (count($current) >= 2) {
					$segments[] = $current;
				}
				$current = array();
				continue;
			}

			$clipped_start = $clipped[0];
			$clipped_end = $clipped[1];
			if (empty($current)) {
				$current[] = $clipped_start;
			} elseif (abs($current[count($current) - 1][0] - $clipped_start[0]) > 0.0000001
				|| abs($current[count($current) - 1][1] - $clipped_start[1]) > 0.0000001) {
				if (count($current) >= 2) {
					$segments[] = $current;
				}
				$current = array($clipped_start);
			}
			$current[] = $clipped_end;

			if (abs($clipped_end[0] - (float) $end[0]) > 0.0000001
				|| abs($clipped_end[1] - (float) $end[1]) > 0.0000001) {
				if (count($current) >= 2) {
					$segments[] = $current;
				}
				$current = array();
			}
		}

		if (count($current) >= 2) {
			$segments[] = $current;
		}
		return $segments;
	}

	private static function clip_route_segment_to_bounds(array $start, array $end, $north, $south, $east, $west) {
		$x0 = (float) $start[1];
		$y0 = (float) $start[0];
		$dx = (float) $end[1] - $x0;
		$dy = (float) $end[0] - $y0;
		$u1 = 0.0;
		$u2 = 1.0;
		$p_values = array(-$dx, $dx, -$dy, $dy);
		$q_values = array($x0 - $west, $east - $x0, $y0 - $south, $north - $y0);

		foreach ($p_values as $index => $p) {
			$q = $q_values[$index];
			if (abs($p) < 0.000000000001) {
				if ($q < 0) {
					return null;
				}
				continue;
			}

			$ratio = $q / $p;
			if ($p < 0) {
				$u1 = max($u1, $ratio);
			} else {
				$u2 = min($u2, $ratio);
			}
			if ($u1 > $u2) {
				return null;
			}
		}

		return array(
			array($y0 + ($u1 * $dy), $x0 + ($u1 * $dx)),
			array($y0 + ($u2 * $dy), $x0 + ($u2 * $dx)),
		);
	}

	private static function get_train_route_refs_for_bounds(array $hidden_directions, array $station_codes) {
		global $wpdb;
		$journeys_table = self::table('ovtd', 'journeys');
		$journey_stops_table = self::table('ovtd', 'journey_stops');
		$directions_table = self::table('ovtd', 'directions');
		foreach (array($journeys_table, $journey_stops_table, $directions_table) as $table) {
			if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
				return array();
			}
		}
		if (self::get_ns_route_api_key() === '') {
			if (self::cache_get('ovmap_ns_route_key_missing_v1') === false) {
				error_log('Ovalino Map: NS Spoorkaart API-sleutel ontbreekt; treinroutes worden niet getoond.');
				self::cache_set('ovmap_ns_route_key_missing_v1', 1, DAY_IN_SECONDS);
			}
			return array();
		}

		if (empty($station_codes)) {
			return array();
		}

		$placeholders = implode(',', array_fill(0, count($station_codes), '%s'));
		$direction_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT d.direction_ref, d.train_type, d.line_code, d.departure_name, d.destination_name
				 FROM $journey_stops_table js
				 INNER JOIN $journeys_table j ON j.journey_ref = js.journey_ref
				 INNER JOIN $directions_table d ON d.direction_ref = j.direction_ref
				 WHERE js.station_code IN ($placeholders)
				 ORDER BY d.direction_ref ASC",
				$station_codes
			),
			ARRAY_A
		);
		$visible = array();
		$seen_connections = array();
		foreach ((array) $direction_rows as $direction) {
			$direction_ref = isset($direction['direction_ref']) ? trim((string) $direction['direction_ref']) : '';
			if ($direction_ref === '' || in_array($direction_ref, $hidden_directions, true)) {
				continue;
			}

			$line_code = strtolower(trim((string) $direction['line_code']));
			$train_type = strtolower(trim((string) $direction['train_type']));
			$departure = strtolower(trim((string) $direction['departure_name']));
			$destination = strtolower(trim((string) $direction['destination_name']));
			$connection_key = 'ref|' . $direction_ref;
			if ($departure !== '' && $destination !== '' && ($line_code !== '' || $train_type !== '')) {
				$endpoints = array($departure, $destination);
				sort($endpoints, SORT_STRING);
				$service_type = $line_code !== '' ? 'line|' . $line_code : 'type|' . $train_type;
				$connection_key = $service_type . '|' . implode('|', $endpoints);
			}
			if (!isset($seen_connections[$connection_key])) {
				$seen_connections[$connection_key] = true;
				$visible[] = $direction_ref;
			}
		}
		return array_values(array_unique($visible));
	}

	public static function ajax_get_train_route() {
		$north = isset($_GET['north']) ? (float) $_GET['north'] : 0;
		$south = isset($_GET['south']) ? (float) $_GET['south'] : 0;
		$east = isset($_GET['east']) ? (float) $_GET['east'] : 0;
		$west = isset($_GET['west']) ? (float) $_GET['west'] : 0;
		$direction_ref = isset($_GET['direction_ref'])
			? sanitize_text_field(wp_unslash($_GET['direction_ref']))
			: '';
		if ($direction_ref === '' || $north < $south || $north > 90 || $south < -90 || $east < -180 || $east > 180 || $west < -180 || $west > 180 || $east < $west) {
			wp_send_json_error(array('message' => 'Ongeldige treinrouteaanvraag.'), 400);
		}

		$hidden_directions = array_values(array_unique(array_merge(
			self::normalize_hidden_values(get_option('ovtd_hidden_directions', array())),
			self::normalize_hidden_values(get_option('ovtd_hidden_schedule_directions', array()))
		)));
		if (in_array($direction_ref, $hidden_directions, true)) {
			wp_send_json_success(array());
		}

		$station_codes = self::get_train_station_codes_for_bounds($north, $south, $east, $west);
		if (empty($station_codes)) {
			wp_send_json_success(array());
		}
		wp_send_json_success(self::get_train_route_for_direction($direction_ref, $station_codes));
	}

	private static function get_train_station_codes_for_bounds($north, $south, $east, $west) {
		global $wpdb;
		$cache_key = 'ovmap_train_stations_v2_' . md5(implode('|', array($north, $south, $east, $west)));
		$cached_codes = self::cache_get($cache_key);
		if (is_array($cached_codes)) {
			return $cached_codes;
		}

		$stations_table = self::table('ovtd', 'stations');
		if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($stations_table))) !== $stations_table) {
			return array();
		}

		$station_rows = $wpdb->get_results("SELECT station_code, x, y FROM $stations_table", ARRAY_A);
		$station_codes = array();
		$station_buffer = 0.25;
		$station_south = max(-90, $south - $station_buffer);
		$station_north = min(90, $north + $station_buffer);
		$station_west = max(-180, $west - $station_buffer);
		$station_east = min(180, $east + $station_buffer);
		foreach ((array) $station_rows as $station) {
			$coords = self::rd_to_wgs84($station['x'], $station['y']);
			if ($coords['lat'] >= $station_south && $coords['lat'] <= $station_north && $coords['lon'] >= $station_west && $coords['lon'] <= $station_east) {
				$station_codes[] = strtoupper(trim((string) $station['station_code']));
			}
		}
		$station_codes = array_values(array_unique(array_filter($station_codes, 'strlen')));
		self::cache_set($cache_key, $station_codes, 10 * MINUTE_IN_SECONDS);
		return $station_codes;
	}

	private static function get_train_route_for_direction($direction_ref, array $station_codes) {
		global $wpdb;
		$journeys_table = self::table('ovtd', 'journeys');
		$journey_stops_table = self::table('ovtd', 'journey_stops');
		$directions_table = self::table('ovtd', 'directions');
		foreach (array($journeys_table, $journey_stops_table, $directions_table) as $table) {
			if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
				return array();
			}
		}

		$api_key = self::get_ns_route_api_key();
		if ($api_key === '') {
			if (self::cache_get('ovmap_ns_route_key_missing_v1') === false) {
				error_log('Ovalino Map: NS Spoorkaart API-sleutel ontbreekt; treinroutes worden niet getoond.');
				self::cache_set('ovmap_ns_route_key_missing_v1', 1, DAY_IN_SECONDS);
			}
			return array();
		}

		$train_import = get_option('ovtd_import_info', array());
		$route_cache_key = 'ovmap_train_route_v4_' . md5(implode('|', array(
			$direction_ref,
			implode(',', $station_codes),
			isset($train_import['imported_at']) ? $train_import['imported_at'] : '',
			self::get_train_service_date_string(),
		)));
		$cached_routes = self::cache_get($route_cache_key);
		if (is_array($cached_routes)) {
			return $cached_routes;
		}

		$placeholders = implode(',', array_fill(0, count($station_codes), '%s'));
		$direction = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT DISTINCT d.direction_ref, d.train_type, d.line_code, d.departure_name, d.destination_name
				 FROM $journey_stops_table js
				 INNER JOIN $journeys_table j ON j.journey_ref = js.journey_ref
				 INNER JOIN $directions_table d ON d.direction_ref = j.direction_ref
				 WHERE d.direction_ref = %s AND js.station_code IN ($placeholders)
				 LIMIT 1",
				array_merge(array($direction_ref), $station_codes)
			),
			ARRAY_A
		);
		if (!$direction) {
			self::cache_set($route_cache_key, array(), 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$journey_stop_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT route_stops.journey_ref, route_stops.station_code
				 FROM $journeys_table j
				 INNER JOIN $journey_stops_table route_stops ON route_stops.journey_ref = j.journey_ref
				 WHERE j.direction_ref = %s
				   AND EXISTS (
				     SELECT 1 FROM $journey_stops_table local_stops
				     WHERE local_stops.journey_ref = j.journey_ref
				       AND local_stops.station_code IN ($placeholders)
				   )
				 ORDER BY route_stops.journey_ref ASC, route_stops.stop_order ASC",
				array_merge(array($direction_ref), $station_codes)
			),
			ARRAY_A
		);
		$journeys = array();
		foreach ((array) $journey_stop_rows as $stop_row) {
			$journey_ref = trim((string) $stop_row['journey_ref']);
			$station_code = strtoupper(trim((string) $stop_row['station_code']));
			if ($journey_ref !== '' && $station_code !== '') {
				$journeys[$journey_ref][] = $station_code;
			}
		}

		$badge = class_exists('OV_Trein_Dienstregeling')
			? OV_Trein_Dienstregeling::get_line_badge($direction['train_type'], $direction['line_code'])
			: trim((string) $direction['train_type']);
		$line_code = trim((string) $direction['line_code']);
		$departure = trim((string) $direction['departure_name']);
		$destination = trim((string) $direction['destination_name']);
		$connection = implode(' - ', array_values(array_filter(array($departure, $destination), 'strlen')));
		$name = $line_code !== ''
			? $badge
			: trim(implode(' ', array_values(array_filter(array($badge, $connection), 'strlen'))));
		$schedule_url = '';
		if (class_exists('OV_Trein_Dienstregeling') && method_exists('OV_Trein_Dienstregeling', 'build_schedule_url_for_direction')) {
			$schedule_url = OV_Trein_Dienstregeling::build_schedule_url_for_direction(
				$direction_ref,
				self::get_train_service_date_string(),
				self::get_train_schedule_page_url()
			);
		}
		if ($schedule_url === '') {
			self::cache_set($route_cache_key, array(), 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$connection_data = array(
			'ref' => $direction_ref,
			'name' => $name,
			'direction' => $direction_ref,
			'transportMode' => 'train',
			'scheduleUrl' => $schedule_url,
			'departure' => $departure,
			'destination' => $destination,
			'badge' => $badge,
			'lineCode' => $line_code,
			'trainType' => trim((string) $direction['train_type']),
		);
		$routes = array();
		$seen_sequences = array();
		foreach ($journeys as $route_station_codes) {
			if (count(array_unique($route_station_codes)) < 2) {
				continue;
			}
			$sequence_key = implode('|', $route_station_codes);
			if (isset($seen_sequences[$sequence_key])) {
				continue;
			}
			$seen_sequences[$sequence_key] = true;

			$geometry_parts = self::get_ns_route_geometry($route_station_codes, $api_key);
			if (empty($geometry_parts)) {
				continue;
			}
			$routes[] = array(
				'coordinates' => $geometry_parts,
				'connections' => array($connection_data),
			);
		}
		self::cache_set($route_cache_key, $routes, !empty($routes) ? 10 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS);
		return $routes;
	}

	private static function get_ns_route_api_key() {
		$settings = get_option('ovhi_live_delay_settings', array());
		return is_array($settings) && isset($settings['ns_virtual_train_api_key'])
			? trim((string) $settings['ns_virtual_train_api_key'])
			: '';
	}

	private static function get_ns_route_geometry(array $station_codes, $api_key) {
		$reverse_station_codes = array_reverse($station_codes);
		if (strcmp(implode('|', $station_codes), implode('|', $reverse_station_codes)) > 0) {
			$station_codes = $reverse_station_codes;
		}
		$cache_key = 'ovmap_ns_route_v2_' . md5(implode('|', $station_codes));
		$cached_geometry = self::cache_get($cache_key);
		if (is_array($cached_geometry)) {
			return $cached_geometry;
		}

		$url = add_query_arg(
			'stations',
			implode(',', $station_codes),
			'https://gateway.apiportal.ns.nl/Spoorkaart-API/api/v1/traject.geojson'
		);
		$response = wp_remote_get($url, array(
			'timeout' => 10,
			'headers' => array(
				'Accept' => 'application/geo+json',
				'Ocp-Apim-Subscription-Key' => $api_key,
			),
		));
		if (is_wp_error($response)) {
			error_log('Ovalino Map: NS route-aanvraag mislukt: ' . $response->get_error_message());
			self::cache_set($cache_key, array(), 5 * MINUTE_IN_SECONDS);
			return array();
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$data = json_decode(wp_remote_retrieve_body($response), true);
		if ($status < 200 || $status >= 300 || !is_array($data)) {
			error_log('Ovalino Map: NS route-aanvraag gaf HTTP ' . $status . '.');
			self::cache_set($cache_key, array(), 5 * MINUTE_IN_SECONDS);
			return array();
		}
		if (!isset($data['features']) && isset($data['payload']['features']) && is_array($data['payload']['features'])) {
			$data = $data['payload'];
		}

		$geometry_parts = array();
		foreach (isset($data['features']) && is_array($data['features']) ? $data['features'] : array() as $feature) {
			if (empty($feature['geometry']) || !is_array($feature['geometry'])) {
				continue;
			}
			$geometry = $feature['geometry'];
			$type = isset($geometry['type']) ? $geometry['type'] : '';
			$coordinate_sets = array();
			if ($type === 'LineString' && isset($geometry['coordinates']) && is_array($geometry['coordinates'])) {
				$coordinate_sets[] = $geometry['coordinates'];
			} elseif ($type === 'MultiLineString' && isset($geometry['coordinates']) && is_array($geometry['coordinates'])) {
				$coordinate_sets = $geometry['coordinates'];
			}
			foreach ($coordinate_sets as $coordinate_set) {
				$line = array();
				foreach ($coordinate_set as $position) {
					if (is_array($position) && isset($position['longitude'], $position['latitude'])) {
						$lon = $position['longitude'];
						$lat = $position['latitude'];
					} elseif (is_array($position) && isset($position[0], $position[1])) {
						$lon = $position[0];
						$lat = $position[1];
					} else {
						continue;
					}
					if (is_numeric($lat) && is_numeric($lon) && abs((float) $lat) <= 90 && abs((float) $lon) <= 180) {
						$line[] = array((float) $lat, (float) $lon);
					}
				}
				if (count($line) >= 2) {
					$geometry_parts[] = $line;
				}
			}
		}

		self::cache_set($cache_key, $geometry_parts, 12 * HOUR_IN_SECONDS);
		return $geometry_parts;
	}

	private static function get_train_service_date_string() {
		$now = current_datetime();
		if ((int) $now->format('G') < 5) {
			$now = $now->modify('-1 day');
		}
		return $now->format('Y-m-d');
	}

	private static function normalize_hidden_values($values) {
		if (!is_array($values)) {
			return array();
		}
		$values = array_values(array_filter(array_map('trim', $values), 'strlen'));
		sort($values);
		return $values;
	}

	private static function get_current_service_date_string() {
		// Fix: Gebruik een betrouwbare tijdzone-bewuste datumafhandeling via WordPress
		$current = current_datetime();
		$hours = (int) $current->format('G');
		
		// Indien vóór 04:00 uur 's nachts, valt de rit binnen de vorige OV-exploitatiedag
		if ($hours < 4) {
			return $current->modify('-1 day')->format('Y-m-d');
		}
		return $current->format('Y-m-d');
	}

	private static function get_platform_label($quay_code, $stopplace_name) {
		global $wpdb;
		$row = $wpdb->get_row($wpdb->prepare(
			"SELECT q.quay_name FROM " . self::table('ovhi', 'quays') . " q WHERE q.quay_code = %s",
			$quay_code
		));
		if ($row && !empty($row->quay_name)) {
			$name = trim($row->quay_name);
			if ($name === $stopplace_name) {
				return '';
			}
			if (preg_match('/\(Perron\s+([^)]+)\)/i', $name, $matches)) {
				return 'Perron: ' . $matches[1];
			}
			return 'Perron: ' . $name;
		}
		return '';
	}

	private static function clean_destination_text($value) {
		$value = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
		$value = trim(preg_replace('/\s+/', ' ', $value));
		if ($value === '') {
			return '';
		}

		$cleaned = preg_replace('/\s+via(?:\s+.*)?$/i', '', $value);
		$cleaned = preg_replace('/\s+niet(?:\s+.*)?$/i', '', $value);
		$cleaned = trim((string) $cleaned);

		return $cleaned !== '' ? $cleaned : $value;
	}

	private static function pick_primary_destination_local(array $destinations, $fallback = '') {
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

	private static function get_departure_line_name(array $item) {
		$line_name = trim(isset($item['public_code']) ? (string) $item['public_code'] : '');
		if ($line_name === '') {
			$line_name = trim(isset($item['line_name']) ? (string) $item['line_name'] : '');
		}
		if (strpos($line_name, ':') !== false) {
			$parts_ref = explode(':', $line_name);
			$line_name = end($parts_ref);
		}
		if (isset($item['transport_mode']) && $item['transport_mode'] === 'water'
			&& ($line_name === '' || strtolower($line_name) === 'veer' || empty($item['public_code']))) {
			return 'Veer';
		}
		return $line_name;
	}

	private static function get_batch_departures($quay_codes, $now, $two_hours_later, $service_dates, $hidden_lines = array(), $hidden_boat_lines = array()) {
		global $wpdb;
		if (empty($quay_codes) || empty($service_dates)) return array();

		$departures_by_quay = array();
		$timezone = wp_timezone();

		// Beide queries verwerken alleen de actuele OV-servicedag; beperk de SQL-resultaten
		// daarom tot beschikbaarheden die deze dag omvatten.
		$current_ov_service_date = self::get_service_date_for_timestamp($now);

		$placeholders = implode(',', array_fill(0, count($quay_codes), '%s'));
		$params = array_values($quay_codes);
		$params[] = $current_ov_service_date;
		$params[] = $current_ov_service_date;

		// 1. Haal de scheduled_stop_refs per quay op
		$assignments_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT quay_code, scheduled_stop_point_ref FROM " . self::table('ovhi', 'assignments') . " WHERE quay_code IN ($placeholders)",
				...$quay_codes
			),
			ARRAY_A
		);

		$scheduled_stops_by_quay = array();
		foreach ($assignments_rows as $row) {
			$scheduled_stops_by_quay[$row['quay_code']][] = $row['scheduled_stop_point_ref'];
		}

		// 2. Haal alle stop_lines op voor de quays
		$stop_lines_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sl.quay_code, sl.line_ref, sl.direction_type, sl.destination, l.public_code, l.line_name, l.transport_mode
				 FROM " . self::table('ovhi', 'stop_lines') . " sl
				 INNER JOIN " . self::table('ovhi', 'lines') . " l ON l.line_ref = sl.line_ref
				 WHERE sl.quay_code IN ($placeholders)",
				...$quay_codes
			),
			ARRAY_A
		);

		if (empty($stop_lines_rows)) {
			return array();
		}

		// Groepeer stop_lines per quay en lineRef + direction_type
		$items_by_quay = array();
		foreach ($stop_lines_rows as $row) {
			$q = $row['quay_code'];
			$key = $row['line_ref'] . '|' . $row['direction_type'];
			
			if (!isset($items_by_quay[$q])) {
				$items_by_quay[$q] = array();
			}
			if (!isset($items_by_quay[$q][$key])) {
				$items_by_quay[$q][$key] = array(
					'line_ref' => $row['line_ref'],
					'public_code' => $row['public_code'],
					'line_name' => $row['line_name'],
					'direction_type' => $row['direction_type'],
					'transport_mode' => isset($row['transport_mode']) ? $row['transport_mode'] : 'bus',
					'destinations' => array(),
				);
			}
			$dest_cleaned = self::clean_destination_text($row['destination']);
			if (!isset($items_by_quay[$q][$key]['destinations'][$dest_cleaned])) {
				$items_by_quay[$q][$key]['destinations'][$dest_cleaned] = 0;
			}
			$items_by_quay[$q][$key]['destinations'][$dest_cleaned]++;
		}

		// 3. Batch-opvraging van alle vertrektijden voor deze quays op de actuele servicedag
		$sql_deps = "
			SELECT ass.quay_code, so.offset_seconds, j.departure_seconds, j.journey_ref AS journey_ref,
			       COALESCE(NULLIF(j.journey_number, ''), SUBSTRING_INDEX(SUBSTRING_INDEX(SUBSTRING_INDEX(j.journey_ref, CHAR(58), -1), CHAR(45), -2), CHAR(45), 1)) AS journey_number,
			       a.from_date, a.to_date, a.valid_day_bits,
			       so.line_ref, so.direction_type
			FROM " . self::table('ovhi', 'stop_offsets') . " so
			INNER JOIN " . self::table('ovhi', 'assignments') . " ass ON ass.scheduled_stop_point_ref = so.scheduled_stop_point_ref
			INNER JOIN " . self::table('ovhi', 'journeys') . " j
				ON j.service_journey_pattern_ref = so.service_journey_pattern_ref
				AND j.time_demand_type_ref = so.time_demand_type_ref
			INNER JOIN " . self::table('ovhi', 'availability') . " a ON a.availability_ref = j.availability_ref
			WHERE ass.quay_code IN ($placeholders)
				AND so.for_boarding = 1
				AND a.to_date >= %s
				AND a.from_date <= %s
		";

		$departures_rows = $wpdb->get_results($wpdb->prepare($sql_deps, ...$params), ARRAY_A);

		// Alleen de huidige OV-servicedag controleren (zie boven)
		$service_date = $current_ov_service_date;

		if ($departures_rows) {
			// Eerst filteren op geldigheid voor de huidige servicedag, pas dáárna dedupliceren.
			// Zo niet, dan kan een rit die vandaag echt rijdt worden weggegooid omdat een
			// heel ander dagpatroon (bijv. een losse uitzonderingsdag met een latere from_date)
			// toevallig op hetzelfde kloktijdstip vertrekt.
			$valid_rows = array();
			foreach ($departures_rows as $row) {
				if (self::is_date_valid_for_availability($row, $service_date)) {
					$valid_rows[] = $row;
				}
			}

			// Filter duplicates: keep only the newest version of journeys with the same departure time at this stop
			$groups = array();
			foreach ($valid_rows as $row) {
				$key = $row['quay_code'] . '|' . $row['line_ref'] . '|' . $row['direction_type'] . '|' . $row['departure_seconds'];
				$groups[$key][] = $row;
			}
			$departures_rows = array();
			foreach ($groups as $key => $group) {
				if (count($group) > 1) {
					usort($group, function ($a, $b) {
						return strcmp($b['from_date'], $a['from_date']);
					});
				}
				$departures_rows[] = $group[0];
			}
		}

		$delay_map = self::get_bus_realtime_delay_map($departures_rows);

		$candidates_by_quay_line = array();
		foreach ($departures_rows as $row) {
			$line_ref = isset($row['line_ref']) ? trim((string) $row['line_ref']) : '';
			$q = $row['quay_code'];
			$dir = $row['direction_type'];
			$key = $q . '|' . $line_ref . '|' . $dir;

			$is_boat = isset($items_by_quay[$q][$line_ref . '|' . $dir]['transport_mode']) && $items_by_quay[$q][$line_ref . '|' . $dir]['transport_mode'] === 'water';
			if ($is_boat) {
				if ($line_ref !== '' && in_array($line_ref, $hidden_boat_lines, true)) {
					continue;
				}
			} else {
				if ($line_ref !== '' && in_array($line_ref, $hidden_lines, true)) {
					continue;
				}
			}

			$total_seconds = (int) $row['departure_seconds'] + (int) $row['offset_seconds'];
			$midnight = new DateTimeImmutable($service_date . ' 00:00:00', $timezone);
			$dt = $midnight->modify('+' . $total_seconds . ' seconds');
			if ($total_seconds < 5 * HOUR_IN_SECONDS) {
				$dt = $dt->modify('+1 day');
			}
			$ts = $dt->getTimestamp();

			// Realtime vertraging en uitval bepalen via robuuste delay_map
			$delay_seconds = 0;
			$is_cancelled = false;
			$delay_key = $row['journey_ref'] . '|' . $q;
			if (isset($delay_map[$delay_key])) {
				$delay_seconds = (int) $delay_map[$delay_key]['delay_seconds'];
				$is_cancelled = !empty($delay_map[$delay_key]['is_cancelled']);
			}

			// Blijf zichtbaar tot de geplande tijd is verstreken (bij voorloop) of tot een
			// minuut na de vertraagde vertrektijd (bij vertraging).
			$visibility_ts = self::calculate_visibility_cutoff($ts, $delay_seconds);

			if ($visibility_ts >= $now && $ts <= $two_hours_later) {
				$candidates_by_quay_line[$key][$ts] = array(
					'time' => $dt->format('H:i'),
					'timestamp' => $ts,
					'delay_seconds' => $delay_seconds,
					'is_cancelled' => $is_cancelled,
					'journey_number' => isset($row['journey_number']) ? trim((string) $row['journey_number']) : '',
				);
			}
		}

		// 4. Batch-opvraging van operationele bestemmingen
		$sql_dest = "
			SELECT DISTINCT slp.quay_code, slp.line_ref, slp.direction_type, slp.destination_display,
			                so.offset_seconds, j.journey_ref, j.departure_seconds, a.from_date, a.to_date, a.valid_day_bits
			FROM " . self::table('ovhi', 'stop_line_patterns') . " slp
			INNER JOIN " . self::table('ovhi', 'assignments') . " ass ON ass.quay_code = slp.quay_code
			INNER JOIN " . self::table('ovhi', 'stop_offsets') . " so
				ON so.service_journey_pattern_ref = slp.service_journey_pattern_ref
				AND so.scheduled_stop_point_ref = ass.scheduled_stop_point_ref
				AND so.line_ref = slp.line_ref
				AND so.direction_type = slp.direction_type
			INNER JOIN " . self::table('ovhi', 'journeys') . " j
				ON j.service_journey_pattern_ref = so.service_journey_pattern_ref
				AND j.time_demand_type_ref = so.time_demand_type_ref
			INNER JOIN " . self::table('ovhi', 'availability') . " a ON a.availability_ref = j.availability_ref
			WHERE slp.quay_code IN ($placeholders)
				AND a.to_date >= %s
				AND a.from_date <= %s
		";

		$dest_rows = $wpdb->get_results($wpdb->prepare($sql_dest, ...$params), ARRAY_A);

		if ($dest_rows) {
			// Eerst filteren op geldigheid voor de huidige servicedag, pas dáárna dedupliceren.
			// Zo niet, dan kan een rit die vandaag echt rijdt worden weggegooid omdat een
			// heel ander dagpatroon (bijv. een losse uitzonderingsdag met een latere from_date)
			// toevallig op hetzelfde kloktijdstip vertrekt.
			$valid_rows = array();
			foreach ($dest_rows as $row) {
				if (self::is_date_valid_for_availability($row, $current_ov_service_date)) {
					$valid_rows[] = $row;
				}
			}

			// Filter duplicates: keep only the newest version of journeys with the same departure time at this stop
			$groups = array();
			foreach ($valid_rows as $row) {
				$key = $row['quay_code'] . '|' . $row['line_ref'] . '|' . $row['direction_type'] . '|' . $row['departure_seconds'];
				$groups[$key][] = $row;
			}
			$dest_rows = array();
			foreach ($groups as $key => $group) {
				if (count($group) > 1) {
					usort($group, function ($a, $b) {
						return strcmp($b['from_date'], $a['from_date']);
					});
				}
				$dest_rows[] = $group[0];
			}
		}

		$dest_counts_by_quay_line = array();
		$seen = array();

		foreach ($dest_rows as $row) {
			$q = $row['quay_code'];
			$line_ref = $row['line_ref'];
			$dir = $row['direction_type'];
			$key = $q . '|' . $line_ref . '|' . $dir;
			$destination = self::clean_destination_text($row['destination_display']);
			if ($destination === '') {
				continue;
			}

			$service_date = $current_ov_service_date;
			$total_seconds = (int) $row['departure_seconds'] + (int) $row['offset_seconds'];
			$midnight = new DateTimeImmutable($service_date . ' 00:00:00', $timezone);
			$dt = $midnight->modify('+' . $total_seconds . ' seconds');
			if ($total_seconds < 5 * HOUR_IN_SECONDS) {
				$dt = $dt->modify('+1 day');
			}
			$ts = $dt->getTimestamp();

			if ($ts >= $now && $ts <= $two_hours_later) {
				$seen_key = $key . '|' . $destination . '|' . $row['journey_ref'] . '|' . $ts;
				if (!isset($seen[$seen_key])) {
					$seen[$seen_key] = true;
					if (!isset($dest_counts_by_quay_line[$key][$destination])) {
						$dest_counts_by_quay_line[$key][$destination] = 0;
					}
					$dest_counts_by_quay_line[$key][$destination]++;
				}
			}
		}

		$resolved_destination_by_quay_line = array();
		foreach ($dest_counts_by_quay_line as $key => $counts) {
			arsort($counts, SORT_NUMERIC);
			$top_count = reset($counts);
			$candidates = array();
			foreach ($counts as $destination => $count) {
				if ($count !== $top_count) {
					break;
				}
				$candidates[] = $destination;
			}
			usort($candidates, 'strcasecmp');
			$resolved_destination_by_quay_line[$key] = reset($candidates);
		}

		// 5. Selecteer ritten: meerdere ritten per publieke buslijn, één per bootrichting.
		$bus_lines_by_quay = array();
		$bus_candidates_by_line = array();
		$selected_departures = array();
		foreach ($items_by_quay as $q => $lines) {
			foreach ($lines as $line_key => $item) {
				$is_boat = isset($item['transport_mode']) && $item['transport_mode'] === 'water';
				if ($is_boat) {
					if (in_array($item['line_ref'], $hidden_boat_lines, true)) {
						continue;
					}
				} else {
					if (in_array($item['line_ref'], $hidden_lines, true)) {
						continue;
					}
				}

				$lookup_key = $q . '|' . $item['line_ref'] . '|' . $item['direction_type'];
				$line_name = self::get_departure_line_name($item);
				if (!$is_boat) {
					$line_identity_name = $line_name !== '' ? $line_name : (string) $item['line_ref'];
					$line_identity = function_exists('mb_strtolower')
						? mb_strtolower($line_identity_name, 'UTF-8')
						: strtolower($line_identity_name);
					$bus_lines_by_quay[$q][$line_identity] = true;
				}
				if (!isset($candidates_by_quay_line[$lookup_key])) {
					continue;
				}

				$departure_candidates = array();
				foreach ($candidates_by_quay_line[$lookup_key] as $departure) {
					$departure_candidates[] = array(
						'departure' => $departure,
						'item' => $item,
						'lookup_key' => $lookup_key,
						'line_name' => $line_name,
						'is_boat' => $is_boat,
					);
				}

				if ($is_boat) {
					usort($departure_candidates, function($a, $b) {
						return $a['departure']['timestamp'] <=> $b['departure']['timestamp'];
					});
					$selected_departures[$q] = isset($selected_departures[$q]) ? $selected_departures[$q] : array();
					$selected_departures[$q][] = reset($departure_candidates);
					continue;
				}

				$bus_candidates_by_line[$q][$line_identity] = isset($bus_candidates_by_line[$q][$line_identity])
					? array_merge($bus_candidates_by_line[$q][$line_identity], $departure_candidates)
					: $departure_candidates;
			}
		}

		foreach ($bus_candidates_by_line as $q => $lines) {
			$line_count = isset($bus_lines_by_quay[$q]) ? count($bus_lines_by_quay[$q]) : 0;
			$departure_limit = $line_count > 4 ? 1 : ($line_count >= 2 ? 2 : 3);
			foreach ($lines as $candidates) {
				usort($candidates, function($a, $b) {
					return $a['departure']['timestamp'] <=> $b['departure']['timestamp'];
				});
				$selected_departures[$q] = isset($selected_departures[$q]) ? $selected_departures[$q] : array();
				foreach (array_slice($candidates, 0, $departure_limit) as $candidate) {
					$selected_departures[$q][] = $candidate;
				}
			}
		}

		// 6. Bouw het resultaat op
		foreach ($selected_departures as $q => $departures) {
			foreach ($departures as $selected) {
				$item = $selected['item'];
				$lookup_key = $selected['lookup_key'];
				$departure = $selected['departure'];
				$fallback_destination = self::pick_primary_destination_local($item['destinations'], $item['line_name']);
				$destination = isset($resolved_destination_by_quay_line[$lookup_key]) ? $resolved_destination_by_quay_line[$lookup_key] : $fallback_destination;

				$departures_by_quay[$q][] = array(
					'line' => $selected['line_name'],
					'destination' => $destination,
					'time' => $departure['time'],
					'delay_seconds' => isset($departure['delay_seconds']) ? (int) $departure['delay_seconds'] : 0,
					'is_cancelled' => !empty($departure['is_cancelled']),
					'lineRef' => $item['line_ref'],
					'direction' => $item['direction_type'],
					'transport_mode' => $selected['is_boat'] ? 'water' : 'bus',
					'journey_number' => isset($departure['journey_number']) ? $departure['journey_number'] : '',
					'timestamp' => $departure['timestamp']
				);
			}
		}

		// Sorteer de ritten per halte chronologisch en verwijder timestamp
		foreach ($departures_by_quay as $q => &$deps) {
			usort($deps, function($a, $b) {
				return $a['timestamp'] <=> $b['timestamp'];
			});
			foreach ($deps as &$dep) {
				$dep['timestamp'] = isset($dep['timestamp']) ? (int) $dep['timestamp'] : 0;
			}
		}

		return $departures_by_quay;
	}

	/**
	 * Haalt realtime vertragingen en rituitval op voor een verzameling bus/boot-vertrekken.
	 *
	 * Matcht UITSLUITEND op lijn-gekwalificeerde varianten ("OPERATOR:LINE:JOURNEY", bv. "EBS:4247:868")
	 * en de exacte scheduled journey_ref zelf. Er wordt uitdrukkelijk NOOIT gematcht op kale ritnummers,
	 * om kruisbesmetting tussen verschillende lijnen met hetzelfde ritnummer te voorkomen.
	 * Handelt tevens verschillen in haltecodes ("NL:Q:..." vs puur numeriek) foutloos af.
	 *
	 * @param array $rows Lijst met vertrekrijen (quay_code, line_ref, journey_ref, journey_number)
	 * @return array Associatieve array met key 'journey_ref|quay_code' => ['delay_seconds' => int, 'is_cancelled' => bool]
	 */
	private static function get_bus_realtime_delay_map(array $rows) {
		global $wpdb;
		if (empty($rows)) {
			return array();
		}

		if (class_exists('OV_Halte_Importer') && is_callable(array('OV_Halte_Importer', 'maybe_sync_remote_realtime_delays'))) {
			OV_Halte_Importer::maybe_sync_remote_realtime_delays();
		}

		$realtime_table = $wpdb->prefix . 'ovhi_realtime_delays';
		static $table_exists = null;
		if ($table_exists === null) {
			$table_exists = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table));
		}
		if (!$table_exists) {
			return array();
		}

		$lookup_journey_refs = array();
		$scheduled_refs_by_lookup = array();
		$lookup_stop_codes = array();

		foreach ($rows as $r) {
			$journey_ref = isset($r['journey_ref']) ? trim((string) $r['journey_ref']) : '';
			$line_ref = isset($r['line_ref']) ? trim((string) $r['line_ref']) : '';
			$quay_code = isset($r['quay_code']) ? trim((string) $r['quay_code']) : '';
			if ($journey_ref === '' || $quay_code === '') {
				continue;
			}

			// Haltecode varianten (met en zonder NL:Q:)
			$lookup_stop_codes[] = $quay_code;
			if (preg_match('/^NL:Q:(\d+)$/i', $quay_code, $matches)) {
				$lookup_stop_codes[] = $matches[1];
			} elseif (preg_match('/^\d+$/', $quay_code)) {
				$lookup_stop_codes[] = 'NL:Q:' . $quay_code;
			}

			// Ritnummer bepalen uit query of fallback uit journey_ref
			$journey_number = isset($r['journey_number']) ? trim((string) $r['journey_number']) : '';
			if ($journey_number === '') {
				$parts = explode(':', $journey_ref);
				$last = end($parts);
				$subparts = explode('-', $last);
				if (count($subparts) >= 2) {
					$journey_number = $subparts[count($subparts) - 2];
				}
			}

			// Operator & line planning number bepalen uit line_ref (bv. "NL:EBS:Line:4247" -> "EBS", "4247")
			$line_parts = explode(':', (string) $line_ref);
			$operator = isset($line_parts[1]) ? $line_parts[1] : '';
			$line_planning_number = trim((string) end($line_parts));

			// Match UITSLUITEND op de lijn-gekwalificeerde kandidaat ("OPERATOR:LINE:JOURNEY")
			// en de exacte journey_ref zelf. Nooit op een kaal ritnummer, om te voorkomen dat ritten
			// van verschillende lijnen met hetzelfde ritnummer bij gedeelde haltes elkaar besmetten.
			$candidates = array($journey_ref);

			if ($operator !== '' && $line_planning_number !== '' && $journey_number !== '') {
				$j_norm = ctype_digit($journey_number) ? strval(intval($journey_number)) : $journey_number;
				$l_norm = ctype_digit($line_planning_number) ? strval(intval($line_planning_number)) : $line_planning_number;

				$candidates[] = $operator . ':' . $l_norm . ':' . $j_norm;
				if ($l_norm !== $line_planning_number || $j_norm !== $journey_number) {
					$candidates[] = $operator . ':' . $line_planning_number . ':' . $journey_number;
				}
			}

			foreach (array_values(array_unique(array_filter($candidates, 'strlen'))) as $cand) {
				$lookup_journey_refs[] = $cand;
				if (!isset($scheduled_refs_by_lookup[$cand])) {
					$scheduled_refs_by_lookup[$cand] = array();
				}
				$scheduled_refs_by_lookup[$cand][] = $journey_ref;
			}
		}

		$lookup_journey_refs = array_values(array_unique($lookup_journey_refs));
		$lookup_stop_codes = array_values(array_unique($lookup_stop_codes));

		if (empty($lookup_journey_refs) || empty($lookup_stop_codes)) {
			return array();
		}

		$placeholders_j = implode(',', array_fill(0, count($lookup_journey_refs), '%s'));
		$placeholders_s = implode(',', array_fill(0, count($lookup_stop_codes), '%s'));
		$params = array_merge($lookup_journey_refs, $lookup_stop_codes);

		$sql = "SELECT journey_ref, stop_code, delay_seconds, is_cancelled 
		        FROM $realtime_table 
		        WHERE journey_ref IN ($placeholders_j) 
		          AND stop_code IN ($placeholders_s)";

		$results = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
		if (empty($results)) {
			return array();
		}

		// Sorteer: meer specifieke referenties (meeste colons) overschrijven minder specifieke
		usort($results, function ($a, $b) {
			$a_spec = substr_count((string) $a['journey_ref'], ':');
			$b_spec = substr_count((string) $b['journey_ref'], ':');
			return $a_spec <=> $b_spec;
		});

		$map = array();
		foreach ($results as $row) {
			$delay_val = array(
				'delay_seconds' => isset($row['delay_seconds']) ? (int) $row['delay_seconds'] : 0,
				'is_cancelled'  => !empty($row['is_cancelled']),
			);

			$matched_refs = isset($scheduled_refs_by_lookup[$row['journey_ref']]) 
				? $scheduled_refs_by_lookup[$row['journey_ref']] 
				: array($row['journey_ref']);

			$stop_code_variants = array($row['stop_code']);
			if (preg_match('/^NL:Q:(\d+)$/i', $row['stop_code'], $m)) {
				$stop_code_variants[] = $m[1];
			} elseif (preg_match('/^\d+$/', $row['stop_code'])) {
				$stop_code_variants[] = 'NL:Q:' . $row['stop_code'];
			}
			$stop_code_variants = array_unique($stop_code_variants);

			foreach ($matched_refs as $m_ref) {
				foreach ($stop_code_variants as $sc_var) {
					$map[$m_ref . '|' . $sc_var] = $delay_val;
				}
			}
		}

		return $map;
	}

	private static function is_date_valid_for_availability(array $availability, $service_date) {
		$from_date = isset($availability['from_date']) ? (string) $availability['from_date'] : '';
		$to_date = isset($availability['to_date']) ? (string) $availability['to_date'] : '';
		$bits = isset($availability['valid_day_bits']) ? (string) $availability['valid_day_bits'] : '';

		// Check basis datumbereik
		if ($from_date === '' || $to_date === '' || $service_date < $from_date || $service_date > $to_date) {
			return false;
		}

		// Geen bits = dagelijks geldig
		if ($bits === '') {
			return true;
		}

		// Check valid_day_bits patroon (0=ongeldig, 1=geldig)
		$start = new DateTimeImmutable($from_date . ' 00:00:00');
		$date = new DateTimeImmutable($service_date . ' 00:00:00');
		$index = (int) $start->diff($date)->format('%a');

		return $index >= 0 && $index < strlen($bits) && $bits[$index] === '1';
	}

	private static function normalize_station_code($code) {
		return strtolower(trim((string) $code));
	}

	private static function get_train_delivery_range() {
		$upload = wp_upload_dir();
		$dir = trailingslashit($upload['basedir']) . 'ov-trein-dienstregeling';
		$file = $dir . '/delivery.dat';
		if (!file_exists($file)) {
			return array('', '');
		}
		$handle = fopen($file, 'rb');
		if (!$handle) {
			return array('', '');
		}
		$line = '';
		while (($line = fgets($handle)) !== false) {
			if ($line !== '' && $line[0] === '@') {
				break;
			}
		}
		fclose($handle);
		if ($line === '' || $line[0] !== '@') {
			return array('', '');
		}
		$parts = array_map('trim', explode(',', substr($line, 1)));
		if (count($parts) < 3) {
			return array('', '');
		}
		return array(self::iff_date_to_iso($parts[1]), self::iff_date_to_iso($parts[2]));
	}

	private static function iff_date_to_iso($ddmmyy) {
		$digits = preg_replace('/\D/', '', (string) $ddmmyy);
		if (strlen($digits) === 8) {
			$day = substr($digits, 0, 2);
			$month = substr($digits, 2, 2);
			$year = substr($digits, 4, 4);
			return $year . '-' . $month . '-' . $day;
		}
		if (strlen($digits) !== 6) {
			return '';
		}
		$day = substr($digits, 0, 2);
		$month = substr($digits, 2, 2);
		$year = '20' . substr($digits, 4, 2);
		return $year . '-' . $month . '-' . $day;
	}

	private static function footnote_matches_date(array $footnote, $service_date, $dataset_from) {
		$bits = isset($footnote['run_bits']) ? (string) $footnote['run_bits'] : '';
		if ($bits === '') {
			return true;
		}
		if ($dataset_from === '') {
			return true;
		}
		$start = new DateTimeImmutable($dataset_from . ' 00:00:00');
		$date = new DateTimeImmutable($service_date . ' 00:00:00');
		$index = (int) $start->diff($date)->format('%a');
		return $index >= 0 && $index < strlen($bits) && $bits[$index] === '1';
	}

	private static function get_batch_train_departures($station_codes, $now, $two_hours_later, $service_dates, $hidden_directions = array()) {
		global $wpdb;
		if (empty($station_codes) || empty($service_dates)) return array();

		if (class_exists('OV_Halte_Importer') && is_callable(array('OV_Halte_Importer', 'maybe_sync_remote_realtime_delays'))) {
			OV_Halte_Importer::maybe_sync_remote_realtime_delays();
		}

		$normalized_station_codes = array();
		foreach ($station_codes as $station_code) {
			$normalized = self::normalize_station_code($station_code);
			if ($normalized !== '') {
				$normalized_station_codes[] = $normalized;
			}
		}
		$normalized_station_codes = array_values(array_unique($normalized_station_codes));
		if (empty($normalized_station_codes)) {
			return array();
		}

		$departures_by_station = array();
		$seen_direction_per_station = array();

		// Gebruik alleen de huidige OV-servicedag: de +1 dag-correctie in timestamp_from_service_seconds
		// (voor ritten na middernacht met dep_sec < 5u) mag maar één keer worden toegepast.
		// Bij de volgende kalenderdag zou de correctie dubbel tellen en ritten twee dagen vooruit schuiven.
		$service_date = self::get_service_date_for_timestamp($now);
		$operational_window = self::get_train_operational_window($now);
		$window_start = $operational_window['start']->getTimestamp();
		$window_end = $operational_window['end']->getTimestamp();
		list($dataset_from, $dataset_to) = self::get_train_delivery_range();
		$footnotes_cache = array();

		$placeholders = implode(',', array_fill(0, count($normalized_station_codes), '%s'));
		$params = array_merge($normalized_station_codes);

		$sql = "
			SELECT so.station_code,
			       so.stop_order,
			       so.departure_seconds as dep_sec,
			       so.arrival_seconds as arr_sec,
			       d.train_type, d.line_code, d.destination_name as destination, j.journey_ref, j.train_number, j.direction_ref, j.footnote_ref,
			       rd.delay_seconds, rd.is_cancelled,
			       jm.max_stop_order
			FROM " . self::table('ovtd', 'journey_stops') . " so
			INNER JOIN " . self::table('ovtd', 'journeys') . " j ON j.journey_ref = so.journey_ref
			INNER JOIN " . self::table('ovtd', 'directions') . " d ON d.direction_ref = j.direction_ref
			INNER JOIN (
				SELECT journey_ref, MAX(stop_order) AS max_stop_order
				FROM " . self::table('ovtd', 'journey_stops') . "
				GROUP BY journey_ref
			) jm ON jm.journey_ref = so.journey_ref
			LEFT JOIN " . $wpdb->prefix . "ovhi_realtime_delays rd
				ON rd.journey_ref = j.journey_ref
				AND rd.stop_code = so.station_code
			WHERE LOWER(so.station_code) IN ($placeholders)
			ORDER BY so.station_code, so.departure_seconds ASC
		";

		$results = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

		// Fetch realtime delay rows for these results with the same resilient matching as the frontend
		$lookup_journey_refs = array();
		$scheduled_refs_by_lookup = array();
		$replacement_refs_by_lookup = array();
		$scheduled_train_refs = array();
		$scheduled_numbers = array();
		foreach ($results as $r) {
			$train_number = isset($r['train_number']) ? trim((string) $r['train_number']) : '';
			if ($train_number === '' || !ctype_digit($train_number)) {
				continue;
			}
			$normalized_train_number = (string) (int) $train_number;
			if ($normalized_train_number === '0') {
				continue;
			}
			$scheduled_numbers[$normalized_train_number] = true;
			$scheduled_ref = trim((string) $r['journey_ref']);
			$scheduled_train_refs[$normalized_train_number][$scheduled_ref] = true;
		}
		foreach ($results as $r) {
			$scheduled_ref = isset($r['journey_ref']) ? trim((string) $r['journey_ref']) : '';
			$train_number = isset($r['train_number']) ? trim((string) $r['train_number']) : '';
			if ($scheduled_ref === '') continue;
			$refs = array($scheduled_ref);
			if ($train_number !== '') {
				$refs[] = $train_number;
				$refs[] = 'NS:' . $train_number;
				if (ctype_digit($train_number)) {
					$normalized_train_number = (string) (int) $train_number;
					$refs[] = $normalized_train_number;
					$refs[] = 'NS:' . $normalized_train_number;
				}
			}
			if (strpos($scheduled_ref, ':') !== false) {
				$parts = explode(':', $scheduled_ref);
				$refs[] = end($parts);
			}
			foreach (array_values(array_unique(array_filter($refs, 'strlen'))) as $ref) {
				$lookup_journey_refs[] = $ref;
				if (!isset($scheduled_refs_by_lookup[$ref])) $scheduled_refs_by_lookup[$ref] = array();
				$scheduled_refs_by_lookup[$ref][] = $scheduled_ref;
			}
		}
		if (class_exists('OV_Trein_Dienstregeling')) {
			foreach ($scheduled_train_refs as $train_number => $journey_refs) {
				if (count($journey_refs) !== 1) {
					continue;
				}
				$scheduled_ref = (string) key($journey_refs);
				foreach (OV_Trein_Dienstregeling::get_replacement_train_number_variants($train_number) as $replacement_number) {
					if (isset($scheduled_numbers[$replacement_number])) {
						continue;
					}
					$lookup_journey_refs[] = $replacement_number;
					$scheduled_refs_by_lookup[$replacement_number][] = $scheduled_ref;
					$replacement_refs_by_lookup[$replacement_number][$scheduled_ref] = true;
				}
			}
		}
		$lookup_journey_refs = array_values(array_unique($lookup_journey_refs));

		$delay_map = array();
		$realtime_table = $wpdb->prefix . 'ovhi_realtime_delays';
		if (!empty($lookup_journey_refs) && (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table))) {
			$j_placeholders = implode(',', array_fill(0, count($lookup_journey_refs), '%s'));
			$all_station_codes = array();
			foreach ($normalized_station_codes as $sc) {
				$all_station_codes[] = strtolower($sc);
				$all_station_codes[] = strtoupper($sc);
				$all_station_codes[] = 'NL:Q:' . strtoupper($sc);
				if (preg_match('/^NL:Q:(\d+)$/i', $sc, $matches)) {
					$all_station_codes[] = $matches[1];
				} elseif (preg_match('/^\d+$/', $sc)) {
					$all_station_codes[] = 'NL:Q:' . $sc;
				}
			}
			$all_station_codes = array_values(array_unique($all_station_codes));
			$station_placeholders = implode(',', array_fill(0, count($all_station_codes), '%s'));

			$two_hours_ago = gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS));
			$params_delay = array_merge($lookup_journey_refs, $all_station_codes, array($two_hours_ago));
			$delay_rows = $wpdb->get_results($wpdb->prepare(
				"SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, is_extra_train, change_type FROM $realtime_table WHERE journey_ref IN ($j_placeholders) AND stop_code IN ($station_placeholders) AND updated_at >= %s",
				...$params_delay
			), ARRAY_A);
			if (!empty($delay_rows)) {
				foreach ($delay_rows as $d_row) {
					$change_type = isset($d_row['change_type']) ? (int) $d_row['change_type'] : 0;
					// The realtime daemon stores prioritized cancellation types as WT=62.
					$has_untyped_cancellation = $change_type === 0 && !empty($d_row['is_cancelled']);
					if ($change_type === 32) {
						$d_row['is_cancelled'] = 1;
					} elseif ($change_type === 39) {
						$d_row['is_cancelled'] = 0;
					} elseif (!in_array($change_type, array(25, 44, 62), true) && !$has_untyped_cancellation) {
						$d_row['is_cancelled'] = 0;
					}
					$source_ref = trim((string) $d_row['journey_ref']);
					$is_replacement = isset($replacement_refs_by_lookup[$source_ref]);
					if ($is_replacement) {
						continue;
					}
					$matched_refs = isset($scheduled_refs_by_lookup[$source_ref]) ? array_values(array_unique($scheduled_refs_by_lookup[$source_ref])) : array($source_ref);
					if (count($matched_refs) > 1) {
						$matched_refs = in_array($source_ref, $matched_refs, true) ? array($source_ref) : array();
					}
					foreach ($matched_refs as $matched_ref) {
						if ($is_replacement && !empty($d_row['service_date']) && (string) $d_row['service_date'] !== (string) $service_date) {
							continue;
						}
						$d_row['is_replacement'] = $is_replacement;
						$stop_code = strtolower(trim((string) $d_row['stop_code']));
						$stop_code_variants = array($stop_code);
						if (preg_match('/^nl:q:(\d+)$/i', $stop_code, $matches)) {
							$stop_code_variants[] = $matches[1];
						} elseif (preg_match('/^\d+$/', $stop_code)) {
							$stop_code_variants[] = 'nl:q:' . $stop_code;
						}
						foreach (array_unique($stop_code_variants) as $stop_code_variant) {
							$key = $matched_ref . '|' . $stop_code_variant;
							if (!isset($delay_map[$key]) || $is_replacement) {
								$delay_map[$key] = $d_row;
							}
						}
					}
				}
			}
		}

		foreach ($results as $row) {
			$station_code = self::normalize_station_code($row['station_code']);
			$direction_ref = $row['direction_ref'];
			if ($direction_ref !== '' && in_array($direction_ref, $hidden_directions, true)) {
				continue;
			}

			if (!isset($departures_by_station[$station_code])) {
				$departures_by_station[$station_code] = array();
				$seen_direction_per_station[$station_code] = array();
			}

			if (in_array($direction_ref, $seen_direction_per_station[$station_code], true)) {
				continue;
			}

			if ((int) $row['stop_order'] >= (int) $row['max_stop_order']) {
				continue;
			}

			$footnote_ref = isset($row['footnote_ref']) ? trim((string) $row['footnote_ref']) : '';
			if ($footnote_ref !== '') {
				if (!isset($footnotes_cache[$footnote_ref])) {
					$footnotes_cache[$footnote_ref] = $wpdb->get_row(
						$wpdb->prepare(
							'SELECT * FROM ' . self::table('ovtd', 'footnotes') . ' WHERE footnote_ref = %s',
							$footnote_ref
						),
						ARRAY_A
					);
				}
				$footnote = isset($footnotes_cache[$footnote_ref]) ? $footnotes_cache[$footnote_ref] : null;
				if ($footnote && !self::footnote_matches_date($footnote, $service_date, $dataset_from)) {
					continue;
				}
			}

			$departure_seconds = (int) $row['dep_sec'];
			if ($departure_seconds < 0) {
				$departure_seconds = (int) $row['arr_sec'];
			}
			if ($departure_seconds < 0) {
				continue;
			}

			$ts = self::timestamp_from_service_seconds($service_date, $departure_seconds);
			if ($ts < $window_start || $ts >= $window_end) {
				continue;
			}

			// Blijf zichtbaar tot de geplande tijd is verstreken (bij voorloop) of tot een
			// minuut na de vertraagde vertrektijd (bij vertraging). Probeer realtime-waarden
			// te halen uit de eerder opgehaalde delay_map (die zowel journey_ref als
			// train_number kan matchen). Val terug op de kolommen uit de query indien
			// geen realtime-waarde beschikbaar is.
			$key_for_delay = (isset($row['journey_ref']) ? $row['journey_ref'] : '') . '|' . strtolower($station_code);
			if ($key_for_delay !== '' && isset($delay_map[$key_for_delay])) {
				$delay_seconds = isset($delay_map[$key_for_delay]['delay_seconds']) ? (int) $delay_map[$key_for_delay]['delay_seconds'] : 0;
				$is_cancelled = !empty($delay_map[$key_for_delay]['is_cancelled']);
				if (!empty($delay_map[$key_for_delay]['is_replacement']) && !empty($delay_map[$key_for_delay]['expected_time'])) {
					try {
						$replacement_time = new DateTimeImmutable((string) $delay_map[$key_for_delay]['expected_time'], wp_timezone());
						$replacement_timestamp = $replacement_time->getTimestamp();
					} catch (Exception $e) {
						$replacement_timestamp = null;
					}
					if ($replacement_timestamp !== null) {
						$ts = $replacement_timestamp;
					}
				}
			} else {
				$delay_seconds = isset($row['delay_seconds']) ? (int) $row['delay_seconds'] : 0;
				$is_cancelled = !empty($row['is_cancelled']);
			}
			$visibility_ts = !empty($delay_map[$key_for_delay]['is_replacement'])
				? self::calculate_visibility_cutoff($ts, 0)
				: self::calculate_visibility_cutoff($ts, $delay_seconds);

			if ($visibility_ts >= $now && $ts <= $two_hours_later) {
				$timezone = wp_timezone();
				$dt = new DateTimeImmutable('@' . $ts);
				$dt = $dt->setTimezone($timezone);
				// Zelfde lijnaanduiding als de "Lijnen:"-badges op dit station:
				// lijncode indien bekend, anders het afgekorte treintype.
				$line_badge = class_exists('OV_Trein_Dienstregeling')
					? OV_Trein_Dienstregeling::get_line_badge($row['train_type'], $row['line_code'])
					: (string) $row['train_type'];
				$expected_time_label = '';
				if (!empty($delay_map[$key_for_delay]['expected_time']) && (int) $delay_seconds === 0) {
					try {
						$expected_time_label = (new DateTimeImmutable((string) $delay_map[$key_for_delay]['expected_time'], $timezone))->format('H:i');
					} catch (Exception $e) {
						$expected_time_label = '';
					}
				}
				$departures_by_station[$station_code][] = array(
					'line' => $line_badge,
					'destination' => $row['destination'],
					'time' => $dt->format('H:i'),
					'delay_seconds' => isset($delay_seconds) ? (int) $delay_seconds : 0,
					'expected_time' => $expected_time_label,
					'is_cancelled' => !empty($is_cancelled),
					'lineRef' => $direction_ref,
					'direction' => $direction_ref,
					'train_number' => isset($row['train_number']) ? (string) $row['train_number'] : '',
					'timestamp' => $ts
				);
				$seen_direction_per_station[$station_code][] = $direction_ref;
			}
		}

		// Sorteer de treinen chronologisch per station
		foreach ($departures_by_station as $station_code => &$deps) {
			usort($deps, function($a, $b) {
				return $a['timestamp'] <=> $b['timestamp'];
			});
			foreach ($deps as &$dep) {
				unset($dep['timestamp']);
			}
		}
		return $departures_by_station;
	}

	private static function get_active_departure_url($code, $type = 'bus') {
		global $wpdb;
		if ($type === 'bus') {
			$exists = $wpdb->get_var($wpdb->prepare(
				"SELECT 1 FROM " . self::table('ovhi', 'stop_offsets') . " WHERE scheduled_stop_point_ref IN (
					SELECT scheduled_stop_point_ref FROM " . self::table('ovhi', 'assignments') . " WHERE quay_code = %s
				) LIMIT 1",
				$code
			));
			return $exists ? home_url('/dienstregeling/?quay=' . $code) : '';
		} else {
			$exists = $wpdb->get_var($wpdb->prepare(
				"SELECT 1 FROM " . self::table('ovtd', 'journey_stops') . " WHERE station_code = %s LIMIT 1",
				$code
			));
			return $exists ? home_url('/treindienstregeling/?station=' . $code) : '';
		}
	}

	private static function get_train_directions_for_stations(array $station_codes, array $hidden_directions) {
		global $wpdb;
		$station_codes = array_values(array_unique(array_filter(array_map('trim', $station_codes), 'strlen')));
		if (empty($station_codes)) {
			return array();
		}

		$placeholders = implode(',', array_fill(0, count($station_codes), '%s'));
		$sql = "
			SELECT DISTINCT js.station_code, d.direction_ref as ref, d.destination_name as label, d.train_type, d.line_code
			FROM " . self::table('ovtd', 'journey_stops') . " js
			INNER JOIN " . self::table('ovtd', 'journeys') . " j ON j.journey_ref = js.journey_ref
			INNER JOIN " . self::table('ovtd', 'directions') . " d ON d.direction_ref = j.direction_ref
			WHERE js.station_code IN ($placeholders)
			ORDER BY js.station_code, d.direction_ref
		";
		$rows = $wpdb->get_results($wpdb->prepare($sql, $station_codes), ARRAY_A);

		$directions_by_station = array();
		foreach ((array) $rows as $row) {
			$station_key = strtolower(trim((string) $row['station_code']));
			$direction_ref = isset($row['ref']) ? trim((string) $row['ref']) : '';
			if ($direction_ref === '' || in_array($direction_ref, $hidden_directions, true)) {
				continue;
			}
			$row['badge'] = class_exists('OV_Trein_Dienstregeling')
				? OV_Trein_Dienstregeling::get_line_badge($row['train_type'], $row['line_code'])
				: (string) $row['train_type'];
			unset($row['station_code']);
			$directions_by_station[$station_key][$direction_ref] = $row;
		}

		foreach ($directions_by_station as $station_key => $directions) {
			$directions_by_station[$station_key] = array_values($directions);
		}
		return $directions_by_station;
	}

	/**
	 * Nauwkeurige RD (Rijksdriehoek) -> WGS84 conversie.
	 *
	 * De eerder gebruikte lineaire benadering week tientallen kilometers af
	 * van de werkelijke locatie. Dit is de gangbare polynomiale
	 * RD-benadering (nauwkeurig tot op ~1 meter), zodat stations ook binnen
	 * een strak ingezoomd kaartgebied op de juiste plek terechtkomen.
	 */
	private static function rd_to_wgs84($x, $y) {
		$x0 = 155000.0;
		$y0 = 463000.0;
		$phi0 = 52.15517440;
		$lam0 = 5.38720621;

		// [macht van dX, macht van dY, coëfficiënt]
		$k = array(
			array(0, 1, 3235.65389),
			array(2, 0, -32.58297),
			array(0, 2, -0.24750),
			array(2, 1, -0.84978),
			array(0, 3, -0.06550),
			array(2, 2, -0.01709),
			array(1, 0, -0.00738),
			array(4, 0, 0.00530),
			array(2, 3, -0.00039),
			array(4, 1, 0.00033),
			array(1, 1, -0.00012),
		);
		$l = array(
			array(1, 0, 5260.52916),
			array(1, 1, 105.94684),
			array(1, 2, 2.45656),
			array(3, 0, -0.81885),
			array(1, 3, 0.05594),
			array(3, 1, -0.05607),
			array(0, 1, 0.01199),
			array(3, 2, -0.00256),
			array(1, 4, 0.00128),
			array(0, 2, 0.00022),
			array(2, 0, -0.00022),
			array(5, 0, 0.00026),
		);

		$dx = ($x - $x0) * 0.00001;
		$dy = ($y - $y0) * 0.00001;

		$sum_phi = 0.0;
		foreach ($k as $term) {
			$sum_phi += $term[2] * pow($dx, $term[0]) * pow($dy, $term[1]);
		}
		$sum_lam = 0.0;
		foreach ($l as $term) {
			$sum_lam += $term[2] * pow($dx, $term[0]) * pow($dy, $term[1]);
		}

		$lat = $phi0 + ($sum_phi / 3600);
		$lon = $lam0 + ($sum_lam / 3600);

		return array('lat' => $lat, 'lon' => $lon);
	}

	private static function get_service_date_for_timestamp($ts) {
		$timezone = wp_timezone();
		$dt = new DateTimeImmutable('@' . $ts);
		$dt = $dt->setTimezone($timezone);
		$hours = (int) $dt->format('G');
		
		if ($hours < 5) {
			return $dt->modify('-1 day')->format('Y-m-d');
		}
		return $dt->format('Y-m-d');
	}

	private static function get_train_operational_window($now) {
		$timezone = wp_timezone();
		$dt_now = new DateTimeImmutable('@' . $now);
		$dt_now = $dt_now->setTimezone($timezone);
		$today_at_five = new DateTimeImmutable($dt_now->format('Y-m-d') . ' 05:00:00', $timezone);
		$start = $dt_now < $today_at_five ? $today_at_five->modify('-1 day') : $today_at_five;
		$end = $start->modify('+1 day');
		return array(
			'start' => $start,
			'end' => $end,
		);
	}

	private static function calculate_visibility_cutoff($scheduled_ts, $delay_seconds) {
		$delay_seconds = max(0, (int) $delay_seconds);
		$extra = defined('MINUTE_IN_SECONDS') ? MINUTE_IN_SECONDS : 60;
		if ($delay_seconds > 0) {
			return $scheduled_ts + $delay_seconds + $extra;
		}
		return $scheduled_ts;
	}

	private static function timestamp_from_service_seconds($service_date, $seconds) {
		$timezone = wp_timezone();
		$midnight = new DateTimeImmutable($service_date . ' 00:00:00', $timezone);
		$dt = $midnight->modify('+' . (int) $seconds . ' seconds');
		if ((int) $seconds < 5 * HOUR_IN_SECONDS) {
			$dt = $dt->modify('+1 day');
		}
		return $dt->getTimestamp();
	}

	private static function enqueue_assets() {
		wp_enqueue_style('leaflet-css', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css');
		wp_enqueue_style('leaflet-cluster-css', 'https://unpkg.com/leaflet.markercluster@1.5.0/dist/MarkerCluster.css');
		wp_enqueue_style('leaflet-cluster-default-css', 'https://unpkg.com/leaflet.markercluster@1.5.0/dist/MarkerCluster.Default.css');

		wp_enqueue_style(self::FRONTEND_STYLE);

		wp_enqueue_script('leaflet-js', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), null, true);
		wp_enqueue_script('leaflet-cluster-js', 'https://unpkg.com/leaflet.markercluster@1.5.0/dist/leaflet.markercluster.js', array('leaflet-js'), null, true);

		wp_enqueue_script(self::FRONTEND_SCRIPT);
	}

	public static function enqueue_assets_for_shortcode_page() {
		$queried_object = get_queried_object();
		if (!is_object($queried_object) || empty($queried_object->post_content)
			|| !has_shortcode($queried_object->post_content, 'ov_reisplanner_map')) {
			return;
		}
		self::enqueue_assets();
	}

	/**
	 * Ruim oude ovmap-transients uit wp_options in kleine batches op.
	 */
	public static function maybe_cleanup_legacy_db_transients() {
		if (get_option('ovmap_legacy_transients_cleaned_v1') === '1') {
			return;
		}
		global $wpdb;
		$like_val = $wpdb->esc_like('_transient_ovmap_') . '%';
		$like_timeout = $wpdb->esc_like('_transient_timeout_ovmap_') . '%';
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s LIMIT 1000",
				$like_val,
				$like_timeout
			)
		);
		if ($deleted === 0) {
			update_option('ovmap_legacy_transients_cleaned_v1', '1', false);
		}
	}

	private static function get_cache_dir() {
		static $resolved = null;
		if ($resolved !== null) {
			return $resolved;
		}
		$candidates = array();
		if (defined('WP_CONTENT_DIR')) {
			$candidates[] = rtrim(WP_CONTENT_DIR, '/\\') . '/cache/ovalino/ovmap';
		}
		if (function_exists('get_temp_dir')) {
			$candidates[] = rtrim(get_temp_dir(), '/\\') . '/ovalino-cache/ovmap';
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
			return wp_cache_get($key, 'ovalino_ovmap');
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
			return wp_cache_set($key, $value, 'ovalino_ovmap', $ttl);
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

	private static function maybe_gc_cache_dir($dir) {
		$marker = $dir . '/.gc_last';
		$now = time();
		if (is_file($marker) && ($now - (int) @filemtime($marker)) < 300) {
			return;
		}
		@touch($marker);
		$files = @glob($dir . '/*.json');
		if (!is_array($files)) {
			return;
		}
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
}

add_action('wp_enqueue_scripts', function() {
	wp_register_style('ovalino-map-style', plugins_url('assets/map.css', __FILE__), array(), Ovalino_Map::VERSION);
	wp_register_script('ovalino-map-script', plugins_url('assets/map.js', __FILE__), array('leaflet-js', 'leaflet-cluster-js'), Ovalino_Map::VERSION, true);
	Ovalino_Map::enqueue_assets_for_shortcode_page();
});

Ovalino_Map::init();
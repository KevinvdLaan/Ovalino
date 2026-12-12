<?php
/**
 * Plugin Name: OV Reisplanner
 * Description: Snelle, accurate en logische reisplanner op basis van OV Halte Importer en OV Trein Dienstregeling.
 * Version: 2.0.0
 * Author: Kevin van der Laan
 * License: GPL-2.0-or-later
 * Requires Plugins: ov-halte-importer, ov-trein-dienstregeling
 */

if (!defined('ABSPATH')) {
	exit;
}

class OV_Reisplanner {
	const VERSION = '2.0.0';
	const FRONTEND_STYLE = 'ovrp-frontend';
	const SERVICE_DAY_START_SECONDS = 14400; // 04:00 AM
	const DEFAULT_MIN_TRANSFER_SECONDS = 240; // 4 minuten
	const REALTIME_DEPARTURE_LOOKBACK_SECONDS = 3600;
	const MAX_TRANSFER_DISTANCE_METERS = 500;
	const MAX_NAMED_TRANSFER_DISTANCE_METERS = 1200;
	const INDEX_VERSION = '20261023-1';
	const ROUTING_VERSION = '20261023-4';

	const REGIONAL_TOWNS = array(
		'Aalden', 'Alteveer', 'Annen', 'Appelscha', 'Assen', 'Baflo', 'Barger-Compascuum', 'Beilen', 'Borger',
		'Bourtange', 'Coevorden', 'Delfzijl', 'De Punt', 'Diever', 'Dwingeloo', 'Eelde', 'Eelderwolde', 'Eemshaven',
		'Emmen', 'Emmer-Compascuum', 'Exloo', 'Foxhol', 'Gasselte', 'Gieten', 'Glimmen', 'Groningen', 'Haren',
		'Hoogeveen', 'Hoogezand', 'Klazienaveen', 'Leek', 'Loppersum', 'Marum', 'Meppel', 'Musselkanaal',
		'Nieuw-Buinen', 'Nieuw-Amsterdam', 'Norg', 'Pekela', 'Roden', 'Rolde', 'Sappemeer', 'Scheemda',
		'Schoonebeek', 'Sellingen', 'Stadskanaal', 'Ter Apel', 'Tynaarlo', 'Uithuizen', 'Uithuizermeeden',
		'Veendam', 'Vries', 'Winschoten', 'Winsum', 'Wildervank', 'Zuidlaren', 'Zuidwolde',
	);

	public static function init() {
		add_shortcode('ov_reisplanner', array(__CLASS__, 'render_shortcode'));
		add_action('wp_ajax_ovrp_autocomplete', array(__CLASS__, 'ajax_autocomplete'));
		add_action('wp_ajax_nopriv_ovrp_autocomplete', array(__CLASS__, 'ajax_autocomplete'));
		add_action('wp_ajax_ovrp_node_index', array(__CLASS__, 'ajax_node_index'));
		add_action('wp_ajax_nopriv_ovrp_node_index', array(__CLASS__, 'ajax_node_index'));
		add_action('wp_ajax_ovrp_route_details', array(__CLASS__, 'ajax_route_details'));
		add_action('wp_ajax_nopriv_ovrp_route_details', array(__CLASS__, 'ajax_route_details'));
		add_action('wp_ajax_ovrp_plan', array(__CLASS__, 'ajax_plan'));
		add_action('wp_ajax_nopriv_ovrp_plan', array(__CLASS__, 'ajax_plan'));
		add_action('updated_option_ovhi_import_info', array(__CLASS__, 'invalidate_route_data_caches'), 10, 3);
		add_action('updated_option_ovtd_import_info', array(__CLASS__, 'invalidate_route_data_caches'), 10, 3);
		add_action('ovrp_remove_legacy_route_graph', array(__CLASS__, 'remove_legacy_route_graph'));
		add_action('admin_init', array(__CLASS__, 'maybe_cleanup_legacy_db_transients'));
		self::maybe_schedule_legacy_graph_cleanup();
	}

	private static function table($prefix, $suffix) {
		global $wpdb;
		return $wpdb->prefix . $prefix . '_' . $suffix;
	}

	private static function table_exists($prefix, $suffix) {
		global $wpdb;
		$table = self::table($prefix, $suffix);
		return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
	}

	private static function maybe_schedule_legacy_graph_cleanup() {
		if (get_option('ovrp_graph_cleanup_version') === self::ROUTING_VERSION) {
			return;
		}
		if (!wp_next_scheduled('ovrp_remove_legacy_route_graph')) {
			wp_schedule_single_event(time() + 10, 'ovrp_remove_legacy_route_graph');
		}
	}

	public static function invalidate_route_data_caches($option = '', $old_value = null, $value = null) {
		$nodes_key = 'ovrp_nodes_' . self::VERSION . '_' . self::ROUTING_VERSION;
		$transfer_key = 'ovrp_auto_transfer_map_' . self::VERSION . '_' . self::ROUTING_VERSION;
		self::cache_delete($nodes_key);
		self::cache_delete($transfer_key);
		delete_transient($nodes_key);
		delete_transient($transfer_key);
	}

	public static function remove_legacy_route_graph() {
		global $wpdb;
		$legacy_table = $wpdb->prefix . 'ovrp_route_edges';
		$exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $legacy_table));
		if ($exists) {
			$wpdb->query('DROP TABLE ' . $legacy_table);
		}
		delete_option('ovrp_graph_version');
		delete_option('ovrp_graph_built_at');
		update_option('ovrp_graph_cleanup_version', self::ROUTING_VERSION, false);
	}

	private static function dependencies_available() {
		return self::table_exists('ovhi', 'journeys')
			&& self::table_exists('ovhi', 'stop_offsets')
			&& self::table_exists('ovtd', 'journeys')
			&& self::table_exists('ovtd', 'journey_stops');
	}

	private static function maybe_add_runtime_indexes() {
		$option_key = 'ovrp_index_version';
		if (get_option($option_key) === self::INDEX_VERSION) {
			return;
		}

		self::add_index_if_missing(
			self::table('ovhi', 'stop_offsets'),
			'ovrp_pattern_time_order',
			'(service_journey_pattern_ref, time_demand_type_ref, stop_order)'
		);
		self::add_index_if_missing(
			self::table('ovhi', 'stop_offsets'),
			'ovrp_scheduled_pattern_time',
			'(scheduled_stop_point_ref, service_journey_pattern_ref, time_demand_type_ref)'
		);
		self::add_index_if_missing(
			self::table('ovhi', 'journeys'),
			'ovrp_pattern_departure',
			'(service_journey_pattern_ref, time_demand_type_ref, departure_seconds)'
		);
		self::add_index_if_missing(
			self::table('ovtd', 'journey_stops'),
			'ovrp_station_order_journey',
			'(station_code, stop_order, journey_ref)'
		);

		update_option($option_key, self::INDEX_VERSION, false);
	}

	private static function add_index_if_missing($table, $index_name, $columns_sql) {
		global $wpdb;
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				'SHOW INDEX FROM ' . $table . ' WHERE Key_name = %s',
				$index_name
			)
		);
		if ($exists) {
			return;
		}
		$wpdb->query('ALTER TABLE ' . $table . ' ADD INDEX ' . $index_name . ' ' . $columns_sql);
	}

	/* =========================================================================
	   NODE & HALTE MANAGEMENT
	   ========================================================================= */

	public static function get_nodes() {
		global $wpdb;
		static $memory_cache = null;
		if (is_array($memory_cache)) {
			return $memory_cache;
		}

		$cache_key = 'ovrp_nodes_' . self::VERSION . '_' . self::ROUTING_VERSION;
		$cached = self::cache_get($cache_key);
		if (is_array($cached)) {
			$memory_cache = $cached;
			return $cached;
		}

		$nodes = array();

		// 1. Bus haltes (stopplaces met actieve lijnen)
		if (self::table_exists('ovhi', 'stopplaces') && self::table_exists('ovhi', 'quays') && self::table_exists('ovhi', 'assignments') && self::table_exists('ovhi', 'stop_offsets')) {
			$sql = '
				SELECT sp.stopplace_code, sp.stopplace_name, sp.town, sp.latitude, sp.longitude
				FROM ' . self::table('ovhi', 'stopplaces') . ' sp
				WHERE sp.stopplace_code IN (
					SELECT DISTINCT q.stopplace_code
					FROM ' . self::table('ovhi', 'quays') . ' q
					INNER JOIN ' . self::table('ovhi', 'assignments') . ' ass ON ass.quay_code = q.quay_code
					INNER JOIN ' . self::table('ovhi', 'stop_offsets') . ' so ON so.scheduled_stop_point_ref = ass.scheduled_stop_point_ref
				)
				ORDER BY sp.stopplace_name ASC, sp.town ASC
			';
			$rows = $wpdb->get_results($sql, ARRAY_A);
			if ($rows) {
				foreach ($rows as $row) {
					$name = trim((string) $row['stopplace_name']);
					$place = trim((string) $row['town']);
					$node = array(
						'mode' => 'bus',
						'ref' => (string) $row['stopplace_code'],
						'name' => $name !== '' ? $name : (string) $row['stopplace_code'],
						'place' => $place,
						'latitude' => (float) $row['latitude'],
						'longitude' => (float) $row['longitude'],
						'label' => self::format_node_label($name, (string) $row['stopplace_code']),
					);
					$nodes[self::node_key($node)] = $node;
				}
			}
		}

		// 2. Treinstations
		if (self::table_exists('ovtd', 'stations') && self::table_exists('ovtd', 'journey_stops')) {
			$sql = '
				SELECT DISTINCT s.station_code, s.station_name, s.x, s.y
				FROM ' . self::table('ovtd', 'stations') . ' s
				INNER JOIN ' . self::table('ovtd', 'journey_stops') . ' js ON js.station_code = s.station_code
				ORDER BY s.station_name ASC
			';
			$rows = $wpdb->get_results($sql, ARRAY_A);
			if ($rows) {
				foreach ($rows as $row) {
					$name = trim((string) $row['station_name']);
					$place = self::station_place_name($name);
					$coords = self::rd_to_wgs84((int) $row['x'], (int) $row['y']);
					$node = array(
						'mode' => 'train',
						'ref' => strtolower((string) $row['station_code']),
						'name' => $name !== '' ? $name : strtoupper((string) $row['station_code']),
						'place' => $place,
						'latitude' => $coords['lat'],
						'longitude' => $coords['lon'],
						'label' => self::format_node_label($name, (string) $row['station_code']),
					);
					$nodes[self::node_key($node)] = $node;
				}
			}
		}

		$memory_cache = $nodes;
		self::cache_set($cache_key, $nodes, DAY_IN_SECONDS);
		return $nodes;
	}

	public static function ajax_autocomplete() {
		nocache_headers();
		$query = isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
		$normalized = self::normalize_search_text($query);
		if ($normalized === '') {
			wp_send_json_success(array());
		}

		$nodes = self::get_nodes();
		$matches = array();
		$limit = 8;

		foreach ($nodes as $node) {
			$name = isset($node['name']) ? (string) $node['name'] : (string) $node['label'];
			$place = isset($node['place']) ? (string) $node['place'] : '';
			$type = $node['mode'] === 'train' ? 'Station' : 'Bushalte';

			$search_text = self::normalize_search_text($name . ' ' . $place . ' ' . $type);
			$name_norm = self::normalize_search_text($name);

			if (strpos($search_text, $normalized) !== false || strpos($name_norm, $normalized) === 0) {
				$matches[] = array(
					self::node_value($node),
					$name,
					$type,
					$place,
				);
				if (count($matches) >= $limit) {
					break;
				}
			}
		}

		wp_send_json_success($matches);
	}

	public static function ajax_node_index() {
		$bus_info = get_option('ovhi_import_info', array());
		$train_info = get_option('ovtd_import_info', array());
		$bus_rev = is_array($bus_info) && isset($bus_info['imported_at']) ? (string) $bus_info['imported_at'] : '';
		$train_rev = is_array($train_info) && isset($train_info['imported_at']) ? (string) $train_info['imported_at'] : '';
		$version = md5(self::VERSION . '|' . self::ROUTING_VERSION . '|' . $bus_rev . '|' . $train_rev);
		$cache_key = 'ovrp_node_index_' . $version;
		$nodes = self::cache_get($cache_key);

		if (!is_array($nodes)) {
			$nodes = array();
			foreach (self::get_nodes() as $node) {
				$name = isset($node['name']) ? (string) $node['name'] : (string) $node['label'];
				$place = isset($node['place']) ? (string) $node['place'] : '';
				$type = $node['mode'] === 'train' ? 'Station' : 'Bushalte';
				$nodes[] = array(
					self::node_value($node),
					$name,
					$type,
					$place,
					self::normalize_search_text($name),
					self::normalize_search_text($name . ' ' . $place . ' ' . $type),
				);
			}
			self::cache_set($cache_key, $nodes, DAY_IN_SECONDS);
		}

		wp_send_json_success(array('version' => $version, 'nodes' => $nodes));
	}

	/* =========================================================================
	   INSTANT AJAX ROUTING ENDPOINT
	   ========================================================================= */

	public static function ajax_plan() {
		check_ajax_referer('ovrp_plan_nonce', 'nonce');
		self::maybe_add_runtime_indexes();
		$from_val = isset($_POST['from']) ? sanitize_text_field(wp_unslash($_POST['from'])) : '';
		$to_val = isset($_POST['to']) ? sanitize_text_field(wp_unslash($_POST['to'])) : '';
		$when_val = isset($_POST['when']) ? sanitize_text_field(wp_unslash($_POST['when'])) : self::default_when_value();
		$limit = isset($_POST['limit']) ? max(1, min(10, (int) $_POST['limit'])) : 3;
		$page = isset($_POST['page']) ? max(0, (int) $_POST['page']) : 0;
		$min_transfer_min = isset($_POST['min_transfer']) ? max(1, (int) $_POST['min_transfer']) : 3;
		$max_transfers = isset($_POST['max_transfers']) ? max(0, min(4, (int) $_POST['max_transfers'])) : 4;
		$custom_transfers = isset($_POST['transfers']) ? sanitize_text_field(wp_unslash($_POST['transfers'])) : '';

		$from = self::parse_node_value($from_val);
		$to = self::parse_node_value($to_val);

		if (!$from || !$to) {
			wp_send_json_error(array('message' => 'Selecteer een geldig vertrek- en bestemmingspunt.'));
		}
		if (self::node_key($from) === self::node_key($to)) {
			wp_send_json_error(array('message' => 'Vertrek- en aankomstlocatie kunnen niet hetzelfde zijn.'));
		}

		$transfer_map = self::merge_transfer_maps(
			self::build_auto_transfer_map(),
			self::parse_transfer_map($custom_transfers)
		);
		$after_timestamp = self::parse_when_timestamp($when_val);
		$min_transfer_seconds = max(self::DEFAULT_MIN_TRANSFER_SECONDS, $min_transfer_min * MINUTE_IN_SECONDS);
		$request_limit = min(60, (($page + 1) * $limit) + 1);

		$search = self::route_search_service(
			$from,
			$to,
			$after_timestamp,
			$request_limit,
			$min_transfer_seconds,
			$max_transfers,
			$transfer_map
		);

		$html = self::render_results($search['itineraries'], array(), $min_transfer_seconds, $page, $limit);
		wp_send_json_success(array(
			'html' => $html,
			'count' => count($search['itineraries']),
			'cached' => !empty($search['cached']),
		));
	}

	/* =========================================================================
	   ROUTE SERVICE & CACHING
	   ========================================================================= */

	private static function route_search_service(array $from, array $to, $after_timestamp, $limit, $min_transfer_seconds, $max_transfers, array $transfer_map) {
		$cache_key = self::route_cache_key($from, $to, $after_timestamp, $limit, $min_transfer_seconds, $max_transfers, $transfer_map);
		$cached = self::cache_get($cache_key);
		if (is_array($cached)) {
			return array(
				'itineraries' => $cached,
				'cache_key' => $cache_key,
				'cached' => true,
			);
		}

		// 1. Probeer eerst de razendsnelle VPS/RAPTOR router als deze is ingeschakeld
		if (class_exists('OV_Reisplanner_VPS_Sync') && OV_Reisplanner_VPS_Sync::is_vps_router_enabled()) {
			$vps_limit = min(15, max($limit, $limit * 2));
			$vps_itineraries = OV_Reisplanner_VPS_Sync::plan_via_vps($from, $to, $after_timestamp, $vps_limit, $min_transfer_seconds, $max_transfers);
			if (is_array($vps_itineraries)) {
				$vps_itineraries = self::apply_realtime_to_vps_itineraries(
					$vps_itineraries,
					$limit,
					$min_transfer_seconds,
					$transfer_map
				);
				self::cache_set($cache_key, $vps_itineraries, 90);
				return array(
					'itineraries' => $vps_itineraries,
					'cache_key' => $cache_key,
					'cached' => false,
					'engine' => 'vps',
				);
			}
		}

		// 2. Lokale PHP router als VPS niet is ingeschakeld of bij onbereikbaarheid/timeout
		$itineraries = self::plan_fast($from, $to, $after_timestamp, $limit, $min_transfer_seconds, $max_transfers, $transfer_map);
		self::cache_set($cache_key, $itineraries, 90);

		return array(
			'itineraries' => $itineraries,
			'cache_key' => $cache_key,
			'cached' => false,
			'engine' => 'local_php',
		);
	}

	private static function apply_realtime_to_vps_itineraries(array $itineraries, $limit, $min_transfer_seconds, array $transfer_map) {
		$legs = array();
		foreach ($itineraries as $itinerary) {
			if (!empty($itinerary['legs']) && is_array($itinerary['legs'])) {
				$legs = array_merge($legs, $itinerary['legs']);
			}
		}
		if (empty($legs)) {
			return array();
		}

		$legs = self::attach_realtime_to_legs($legs);
		$legs_by_signature = array();
		foreach ($legs as $leg) {
			$legs_by_signature[self::itinerary_signature(array($leg))] = $leg;
		}

		$valid_itineraries = array();
		foreach ($itineraries as $itinerary) {
			if (empty($itinerary['legs']) || !is_array($itinerary['legs'])) {
				continue;
			}
			$updated_legs = array();
			$is_valid = true;
			foreach ($itinerary['legs'] as $leg) {
				$signature = self::itinerary_signature(array($leg));
				$updated_leg = isset($legs_by_signature[$signature]) ? $legs_by_signature[$signature] : $leg;
				if (!empty($updated_leg['realtime_is_cancelled'])) {
					$is_valid = false;
					break;
				}
				if (!empty($updated_legs)) {
					$previous_leg = end($updated_legs);
					$required_transfer = (int) $min_transfer_seconds;
					$from_key = self::node_key($previous_leg['to_node']);
					$to_key = self::node_key($updated_leg['from_node']);
					if ($from_key !== $to_key && !empty($transfer_map[$from_key])) {
						foreach ($transfer_map[$from_key] as $transfer) {
							if (self::node_key($transfer['node']) === $to_key) {
								$required_transfer += (int) $transfer['seconds'];
								break;
							}
						}
					}
					if (self::leg_departure_timestamp($updated_leg) < self::leg_arrival_timestamp($previous_leg) + $required_transfer) {
						$is_valid = false;
						break;
					}
				}
				$updated_legs[] = $updated_leg;
			}
			if ($is_valid) {
				$itinerary['legs'] = $updated_legs;
				$valid_itineraries[] = $itinerary;
			}
		}

		return self::rank_and_limit_itineraries($valid_itineraries, $limit);
	}

	private static function route_cache_key(array $from, array $to, $after_timestamp, $limit, $min_transfer_seconds, $max_transfers, array $transfer_map) {
		$parts = array(
			self::VERSION,
			self::ROUTING_VERSION,
			self::timetable_revision(),
			self::node_key($from),
			self::node_key($to),
			(string) (int) $after_timestamp,
			(string) (int) $limit,
			(string) (int) $min_transfer_seconds,
			(string) (int) $max_transfers,
		);
		return 'ovrp_route_' . md5(implode('|', $parts));
	}

	private static function timetable_revision() {
		$bus_info = get_option('ovhi_import_info', array());
		$train_info = get_option('ovtd_import_info', array());
		$bus_imported = is_array($bus_info) && isset($bus_info['imported_at']) ? (string) $bus_info['imported_at'] : '';
		$train_imported = is_array($train_info) && isset($train_info['imported_at']) ? (string) $train_info['imported_at'] : '';
		$realtime_updated = (string) get_option('ovhi_live_delay_last_sync', 0);
		return $bus_imported . '|' . $train_imported . '|' . $realtime_updated;
	}

	/* =========================================================================
	   FAST ROUTER: TARGETED INTERSECTION & HUB-BASED ROUTING
	   ========================================================================= */

	private static function plan_fast(array $from, array $to, $after_timestamp, $limit, $min_transfer_seconds, $max_transfers, array $transfer_map) {
		$from_terminals = self::terminal_nodes($from, $transfer_map);
		$to_terminals = self::terminal_nodes($to, $transfer_map);

		if (empty($from_terminals) || empty($to_terminals)) {
			return array();
		}

		$origin_cluster_keys = array();
		foreach ($from_terminals as $t) {
			$origin_cluster_keys[self::node_key($t['node'])] = true;
		}
		$dest_cluster_keys = array();
		foreach ($to_terminals as $t) {
			$dest_cluster_keys[self::node_key($t['node'])] = true;
		}

		$candidates = array();

		// 1. Directe verbindingen (0 overstappen)
		foreach ($from_terminals as $orig) {
			$orig_node = $orig['node'];
			$orig_walk = (int) $orig['seconds'];

			foreach ($to_terminals as $dest) {
				$dest_node = $dest['node'];
				$dest_walk = (int) $dest['seconds'];

				if ($orig_node['mode'] === 'bus' && $dest_node['mode'] === 'bus') {
					$legs = self::find_direct_bus_legs($orig_node['ref'], $dest_node['ref'], $after_timestamp + $orig_walk, $limit * 3);
					foreach ($legs as $leg) {
						$candidates[] = array('legs' => array($leg));
					}
				} elseif ($orig_node['mode'] === 'train' && $dest_node['mode'] === 'train') {
					$legs = self::find_direct_train_legs($orig_node['ref'], $dest_node['ref'], $after_timestamp + $orig_walk, $limit * 3);
					foreach ($legs as $leg) {
						$candidates[] = array('legs' => array($leg));
					}
				}
			}
		}

		// 2. 1-Overstap verbindingen (1 overstap)
		if ($max_transfers >= 1) {
			// A. Bus -> Bus overstappen
			foreach ($from_terminals as $orig) {
				if ($orig['node']['mode'] !== 'bus') continue;
				$orig_walk = (int) $orig['seconds'];

				foreach ($to_terminals as $dest) {
					if ($dest['node']['mode'] !== 'bus') continue;

					$bus_transfers = self::find_bus_bus_transfers(
						$orig['node']['ref'],
						$dest['node']['ref'],
						$after_timestamp + $orig_walk,
						$min_transfer_seconds,
						$limit * 2,
						$transfer_map,
						$origin_cluster_keys,
						$dest_cluster_keys
					);
					foreach ($bus_transfers as $itinerary) {
						$candidates[] = $itinerary;
					}
				}
			}

			// B. Bus -> Trein overstappen
			foreach ($from_terminals as $orig) {
				if ($orig['node']['mode'] !== 'bus') continue;
				$orig_walk = (int) $orig['seconds'];

				foreach ($to_terminals as $dest) {
					if ($dest['node']['mode'] !== 'train') continue;

					$bt_itins = self::find_bus_train_transfers(
						$orig['node']['ref'],
						$dest['node']['ref'],
						$after_timestamp + $orig_walk,
						$min_transfer_seconds,
						$limit * 2,
						$transfer_map,
						$origin_cluster_keys,
						$dest_cluster_keys
					);
					foreach ($bt_itins as $itinerary) {
						$candidates[] = $itinerary;
					}
				}
			}

			// C. Trein -> Bus overstappen
			foreach ($from_terminals as $orig) {
				if ($orig['node']['mode'] !== 'train') continue;
				$orig_walk = (int) $orig['seconds'];

				foreach ($to_terminals as $dest) {
					if ($dest['node']['mode'] !== 'bus') continue;

					$tb_itins = self::find_train_bus_transfers(
						$orig['node']['ref'],
						$dest['node']['ref'],
						$after_timestamp + $orig_walk,
						$min_transfer_seconds,
						$limit * 2,
						$transfer_map,
						$origin_cluster_keys,
						$dest_cluster_keys
					);
					foreach ($tb_itins as $itinerary) {
						$candidates[] = $itinerary;
					}
				}
			}

			// D. Trein -> Trein overstappen
			foreach ($from_terminals as $orig) {
				if ($orig['node']['mode'] !== 'train') continue;
				$orig_walk = (int) $orig['seconds'];

				foreach ($to_terminals as $dest) {
					if ($dest['node']['mode'] !== 'train') continue;

					$tt_itins = self::find_train_train_transfers(
						$orig['node']['ref'],
						$dest['node']['ref'],
						$after_timestamp + $orig_walk,
						$min_transfer_seconds,
						$limit * 2,
						$origin_cluster_keys,
						$dest_cluster_keys
					);
					foreach ($tt_itins as $itinerary) {
						$candidates[] = $itinerary;
					}
				}
			}
		}

		// 3. 2-Overstap verbindingen (indien nodig en toegestaan)
		if ($max_transfers >= 2) {
			$multi_itins = self::find_multi_modal_two_transfers(
				$from_terminals,
				$to_terminals,
				$after_timestamp,
				$min_transfer_seconds,
				min(24, max(12, (int) $limit * 4)),
				$transfer_map,
				$origin_cluster_keys,
				$dest_cluster_keys
			);
			foreach ($multi_itins as $itin) {
				$candidates[] = $itin;
			}
		}

		if (empty($candidates)) {
			return array();
		}

		// 4. Filtering & Anti-backtracking validatie
		$valid_itineraries = array();
		foreach ($candidates as $itinerary) {
			if (self::validate_logical_itinerary($itinerary, $origin_cluster_keys, $dest_cluster_keys, $transfer_map)) {
				$valid_itineraries[] = $itinerary;
			}
		}

		return self::rank_and_limit_itineraries($valid_itineraries, $limit);
	}

	private static function find_direct_bus_legs($from_stopplace, $to_stopplace, $after_timestamp, $limit = 20) {
		global $wpdb;
		$from_info = self::lookup_stop_refs_and_names(array($from_stopplace));
		$to_info = self::lookup_stop_refs_and_names(array($to_stopplace));

		if (empty($from_info['refs']) || empty($to_info['refs'])) {
			return array();
		}

		$from_ph = implode(',', array_fill(0, count($from_info['refs']), '%s'));
		$to_ph = implode(',', array_fill(0, count($to_info['refs']), '%s'));

		$patterns_sql = '
			SELECT DISTINCT fo.service_journey_pattern_ref, fo.time_demand_type_ref,
				fo.offset_seconds AS from_offset, fo.stop_order AS from_order,
				fd.offset_seconds AS to_offset, fd.stop_order AS to_order,
				fo.line_ref, fo.direction_type,
				fo.scheduled_stop_point_ref AS from_stop_ref,
				fd.scheduled_stop_point_ref AS to_stop_ref,
				l.public_code, l.line_name, l.colour, l.text_colour, l.transport_mode,
				slp.destination_display
			FROM ' . self::table('ovhi', 'stop_offsets') . ' fo
			INNER JOIN ' . self::table('ovhi', 'stop_offsets') . ' fd
				ON fd.service_journey_pattern_ref = fo.service_journey_pattern_ref
				AND fd.time_demand_type_ref = fo.time_demand_type_ref
				AND fd.stop_order > fo.stop_order
				AND fd.for_alighting = 1
			INNER JOIN ' . self::table('ovhi', 'assignments') . ' af ON af.scheduled_stop_point_ref = fo.scheduled_stop_point_ref
			LEFT JOIN ' . self::table('ovhi', 'lines') . ' l ON l.line_ref = fo.line_ref
			LEFT JOIN ' . self::table('ovhi', 'stop_line_patterns') . ' slp
				ON slp.quay_code = af.quay_code
				AND slp.line_ref = fo.line_ref
				AND slp.direction_type = fo.direction_type
				AND slp.service_journey_pattern_ref = fo.service_journey_pattern_ref
			WHERE fo.scheduled_stop_point_ref IN (' . $from_ph . ')
				AND fo.for_boarding = 1
				AND fd.scheduled_stop_point_ref IN (' . $to_ph . ')
		';
		$params = array_merge($from_info['refs'], $to_info['refs']);
		$pattern_rows = $wpdb->get_results($wpdb->prepare($patterns_sql, $params), ARRAY_A);

		if (empty($pattern_rows)) {
			return array();
		}

		$patterns_by_key = array();
		$pattern_keys = array();
		foreach ($pattern_rows as $p) {
			$k = $p['service_journey_pattern_ref'] . '|' . $p['time_demand_type_ref'];
			$patterns_by_key[$k] = $p;
			$pattern_keys[] = $p['service_journey_pattern_ref'];
		}
		$unique_patterns = array_values(array_unique($pattern_keys));

		$max_offset = 3600;
		foreach ($patterns_by_key as $p) {
			$fo = (int) $p['from_offset'];
			if ($fo > $max_offset) {
				$max_offset = $fo;
			}
		}

		$service_dates = self::candidate_service_dates($after_timestamp);
		$legs = array();

		foreach ($service_dates as $service_date) {
			$min_seconds = max(
				0,
				self::seconds_from_service_midnight($service_date, $after_timestamp)
					- self::REALTIME_DEPARTURE_LOOKBACK_SECONDS
			);
			$p_ph = implode(',', array_fill(0, count($unique_patterns), '%s'));

			$journeys_sql = '
				SELECT j.journey_ref, j.departure_seconds, j.service_journey_pattern_ref, j.time_demand_type_ref,
					a.from_date, a.to_date, a.valid_day_bits
				FROM ' . self::table('ovhi', 'journeys') . ' j
				INNER JOIN ' . self::table('ovhi', 'availability') . ' a ON a.availability_ref = j.availability_ref
				WHERE j.service_journey_pattern_ref IN (' . $p_ph . ')
					AND a.from_date <= %s
					AND a.to_date >= %s
					AND j.departure_seconds >= %d
				ORDER BY j.departure_seconds ASC
				LIMIT %d
			';
			$j_params = array_merge($unique_patterns, array($service_date, $service_date, max(0, $min_seconds - $max_offset - 300), $limit * 4));
			$journeys = $wpdb->get_results($wpdb->prepare($journeys_sql, $j_params), ARRAY_A);

			if (!$journeys) {
				continue;
			}

			foreach ($journeys as $j) {
				$k = $j['service_journey_pattern_ref'] . '|' . $j['time_demand_type_ref'];
				if (!isset($patterns_by_key[$k])) {
					continue;
				}
				$p = $patterns_by_key[$k];

				if (!self::availability_matches_date($j, $service_date)) {
					continue;
				}

				$dep_time = self::timestamp_from_service_seconds($service_date, (int) $j['departure_seconds'] + (int) $p['from_offset']);
				$arr_time = self::timestamp_from_service_seconds($service_date, (int) $j['departure_seconds'] + (int) $p['to_offset']);

				if ($arr_time <= $dep_time) {
					continue;
				}

				$from_name = isset($from_info['names'][$p['from_stop_ref']]) ? $from_info['names'][$p['from_stop_ref']] : $from_stopplace;
				$to_name = isset($to_info['names'][$p['to_stop_ref']]) ? $to_info['names'][$p['to_stop_ref']] : $to_stopplace;

				$legs[] = array(
					'mode' => 'bus',
					'service_mode' => isset($p['transport_mode']) ? strtolower((string) $p['transport_mode']) : 'bus',
					'journey_ref' => (string) $j['journey_ref'],
					'service_date' => $service_date,
					'base_departure_seconds' => (int) $j['departure_seconds'],
					'service_journey_pattern_ref' => (string) $p['service_journey_pattern_ref'],
					'time_demand_type_ref' => (string) $p['time_demand_type_ref'],
					'from_order' => (int) $p['from_order'],
					'to_order' => (int) $p['to_order'],
					'line' => trim((string) $p['public_code']) !== '' ? trim((string) $p['public_code']) : 'Bus',
					'line_name' => self::bus_direction_label($p),
					'colour' => self::sanitize_hex_colour(isset($p['colour']) ? (string) $p['colour'] : ''),
					'text_colour' => self::sanitize_hex_colour(isset($p['text_colour']) ? (string) $p['text_colour'] : ''),
					'from_node' => array('mode' => 'bus', 'ref' => $from_stopplace, 'label' => $from_name),
					'to_node' => array('mode' => 'bus', 'ref' => $to_stopplace, 'label' => $to_name),
					'departure_timestamp' => $dep_time,
					'arrival_timestamp' => $arr_time,
					'line_ref' => (string) $p['line_ref'],
					'direction_type' => (string) $p['direction_type'],
					'from_date' => (string) $j['from_date'],
				);
			}
		}

		$legs = self::filter_duplicate_legs($legs);
		$legs = self::add_notices_to_legs($legs);
		return self::sort_and_limit_legs($legs, $limit, $after_timestamp);
	}

	private static function find_direct_train_legs($from_station, $to_station, $after_timestamp, $limit = 20) {
		global $wpdb;
		$from_station = strtolower(trim((string) $from_station));
		$to_station = strtolower(trim((string) $to_station));

		if ($from_station === '' || $to_station === '') {
			return array();
		}

		$service_dates = self::candidate_service_dates($after_timestamp);
		$dataset_from = self::train_dataset_from();
		$legs = array();

		foreach ($service_dates as $service_date) {
			$min_seconds = max(
				0,
				self::seconds_from_service_midnight($service_date, $after_timestamp)
					- self::REALTIME_DEPARTURE_LOOKBACK_SECONDS
			);

			$sql = '
				SELECT j.journey_ref, j.train_number, j.footnote_ref, j.train_type, j.attributes,
					so.departure_seconds AS from_seconds, so.stop_order AS from_order,
					sd.arrival_seconds AS to_seconds, sd.stop_order AS to_order,
					d.direction_ref, fn.run_bits, s_from.station_name AS from_name, s_to.station_name AS to_name
				FROM ' . self::table('ovtd', 'journey_stops') . ' so
				INNER JOIN ' . self::table('ovtd', 'journey_stops') . ' sd
					ON sd.journey_ref = so.journey_ref
					AND sd.stop_order > so.stop_order
				INNER JOIN ' . self::table('ovtd', 'journeys') . ' j ON j.journey_ref = so.journey_ref
				LEFT JOIN ' . self::table('ovtd', 'directions') . ' d ON d.direction_ref = j.direction_ref
				LEFT JOIN ' . self::table('ovtd', 'footnotes') . ' fn ON fn.footnote_ref = j.footnote_ref
				LEFT JOIN ' . self::table('ovtd', 'stations') . ' s_from ON s_from.station_code = so.station_code
				LEFT JOIN ' . self::table('ovtd', 'stations') . ' s_to ON s_to.station_code = sd.station_code
				WHERE so.station_code = %s
					AND sd.station_code = %s
					AND so.departure_seconds >= %d
				ORDER BY so.departure_seconds ASC
				LIMIT %d
			';
			$rows = $wpdb->get_results($wpdb->prepare($sql, $from_station, $to_station, $min_seconds, $limit * 2), ARRAY_A);

			if (!$rows) {
				continue;
			}

			foreach ($rows as $row) {
				if (!self::footnote_matches_date($row, $service_date, $dataset_from)) {
					continue;
				}

				$dep_time = self::timestamp_from_service_seconds($service_date, (int) $row['from_seconds']);
				$arr_time = self::timestamp_from_service_seconds($service_date, (int) $row['to_seconds']);

				if ($arr_time <= $dep_time) {
					continue;
				}

				$train_type = isset($row['train_type']) ? trim((string) $row['train_type']) : 'Trein';
				$train_badge = self::train_badge($train_type);

				$legs[] = array(
					'mode' => 'train',
					'service_mode' => 'train',
					'journey_ref' => (string) $row['journey_ref'],
					'service_date' => $service_date,
					'from_order' => (int) $row['from_order'],
					'to_order' => (int) $row['to_order'],
					'line' => $train_badge,
					'line_name' => $train_type,
					'colour' => '#003082',
					'text_colour' => '#FFFFFF',
					'from_node' => array('mode' => 'train', 'ref' => $from_station, 'label' => (string) $row['from_name']),
					'to_node' => array('mode' => 'train', 'ref' => $to_station, 'label' => (string) $row['to_name']),
					'departure_timestamp' => $dep_time,
					'arrival_timestamp' => $arr_time,
					'attributes' => isset($row['attributes']) ? (string) $row['attributes'] : '',
				);
			}
		}

		$legs = self::filter_duplicate_legs($legs);
		return self::sort_and_limit_legs($legs, $limit, $after_timestamp);
	}

	private static function find_bus_bus_transfers($from_stopplace, $to_stopplace, $after_timestamp, $min_transfer_seconds, $limit, array $transfer_map, array $origin_cluster_keys, array $dest_cluster_keys) {
		global $wpdb;
		$from_info = self::lookup_stop_refs_and_names(array($from_stopplace));
		$to_info = self::lookup_stop_refs_and_names(array($to_stopplace));

		if (empty($from_info['refs']) || empty($to_info['refs'])) {
			return array();
		}

		$from_ph = implode(',', array_fill(0, count($from_info['refs']), '%s'));
		$from_patterns = $wpdb->get_col($wpdb->prepare('
			SELECT DISTINCT service_journey_pattern_ref
			FROM ' . self::table('ovhi', 'stop_offsets') . '
			WHERE scheduled_stop_point_ref IN (' . $from_ph . ') AND for_boarding = 1
		', $from_info['refs']));

		$to_ph = implode(',', array_fill(0, count($to_info['refs']), '%s'));
		$to_patterns = $wpdb->get_col($wpdb->prepare('
			SELECT DISTINCT service_journey_pattern_ref
			FROM ' . self::table('ovhi', 'stop_offsets') . '
			WHERE scheduled_stop_point_ref IN (' . $to_ph . ') AND for_alighting = 1
		', $to_info['refs']));

		if (empty($from_patterns) || empty($to_patterns)) {
			return array();
		}

		$fp_ph = implode(',', array_fill(0, count($from_patterns), '%s'));
		$tp_ph = implode(',', array_fill(0, count($to_patterns), '%s'));

		$from_stopplaces = $wpdb->get_col($wpdb->prepare('
			SELECT DISTINCT q.stopplace_code
			FROM ' . self::table('ovhi', 'stop_offsets') . ' fo
			INNER JOIN ' . self::table('ovhi', 'assignments') . ' af ON af.scheduled_stop_point_ref = fo.scheduled_stop_point_ref
			INNER JOIN ' . self::table('ovhi', 'quays') . ' q ON q.quay_code = af.quay_code
			WHERE fo.service_journey_pattern_ref IN (' . $fp_ph . ')
				AND fo.for_alighting = 1
		', $from_patterns));

		$to_stopplaces = $wpdb->get_col($wpdb->prepare('
			SELECT DISTINCT q.stopplace_code
			FROM ' . self::table('ovhi', 'stop_offsets') . ' to_stops
			INNER JOIN ' . self::table('ovhi', 'assignments') . ' ad ON ad.scheduled_stop_point_ref = to_stops.scheduled_stop_point_ref
			INNER JOIN ' . self::table('ovhi', 'quays') . ' q ON q.quay_code = ad.quay_code
			WHERE to_stops.service_journey_pattern_ref IN (' . $tp_ph . ')
				AND to_stops.for_boarding = 1
		', $to_patterns));

		if (empty($from_stopplaces) || empty($to_stopplaces)) {
			return array();
		}

		$common_stopplaces = array_values(array_unique(array_intersect($from_stopplaces, $to_stopplaces)));
		$linked_transfer_pairs = array();
		$seen_pairs = array();

		foreach ($common_stopplaces as $sp) {
			$linked_transfer_pairs[] = array('from_sp' => $sp, 'to_sp' => $sp, 'walk_seconds' => 0);
			$seen_pairs[$sp . '|' . $sp] = true;
		}

		if (empty($transfer_map)) {
			$transfer_map = self::build_auto_transfer_map();
		}

		$to_set = array_flip($to_stopplaces);
		foreach ($from_stopplaces as $f_sp) {
			$k = 'bus:' . $f_sp;
			if (!empty($transfer_map[$k])) {
				foreach ($transfer_map[$k] as $t) {
					if ($t['node']['mode'] === 'bus') {
						$target_sp = $t['node']['ref'];
						$pair_key = $f_sp . '|' . $target_sp;
						if (isset($to_set[$target_sp]) && !isset($seen_pairs[$pair_key])) {
							$linked_transfer_pairs[] = array(
								'from_sp' => $f_sp,
								'to_sp' => $target_sp,
								'walk_seconds' => (int) $t['seconds'],
							);
							$seen_pairs[$pair_key] = true;
						}
					}
				}
			}
		}

		$from_node = self::lookup_node(array('mode' => 'bus', 'ref' => $from_stopplace));
		$to_node = self::lookup_node(array('mode' => 'bus', 'ref' => $to_stopplace));
		$direct_dist = ($from_node && $to_node) ? self::coordinate_distance_meters($from_node, $to_node) : null;

		$valid_pairs = array();
		foreach ($linked_transfer_pairs as $pair) {
			$f_k = 'bus:' . $pair['from_sp'];
			$t_k = 'bus:' . $pair['to_sp'];
			if (isset($origin_cluster_keys[$f_k]) || isset($origin_cluster_keys[$t_k])) {
				continue;
			}
			if (isset($dest_cluster_keys[$f_k]) || isset($dest_cluster_keys[$t_k])) {
				continue;
			}
			$valid_pairs[] = $pair;
		}

		if (empty($valid_pairs)) {
			return array();
		}

		usort($valid_pairs, function ($a, $b) use ($from_node, $to_node, $direct_dist) {
			$score_a = self::calculate_transfer_detour_score($a['from_sp'], $from_node, $to_node, $direct_dist) + $a['walk_seconds'];
			$score_b = self::calculate_transfer_detour_score($b['from_sp'], $from_node, $to_node, $direct_dist) + $b['walk_seconds'];
			return $score_a <=> $score_b;
		});

		$top_pairs = array_slice($valid_pairs, 0, 8);
		$itineraries = array();

		foreach ($top_pairs as $pair) {
			$arr_sp = $pair['from_sp'];
			$dep_sp = $pair['to_sp'];
			$walk_sec = $pair['walk_seconds'];

			$leg1_candidates = self::find_direct_bus_legs($from_stopplace, $arr_sp, $after_timestamp, 4);
			$found_this_hub = 0;
			foreach ($leg1_candidates as $leg1) {
				$min_dep = self::leg_arrival_timestamp($leg1) + $walk_sec + $min_transfer_seconds;
				$leg2_candidates = self::find_direct_bus_legs($dep_sp, $to_stopplace, $min_dep, 2);
				foreach ($leg2_candidates as $leg2) {
					if (self::is_same_line_opposite_direction($leg1, $leg2)) {
						continue;
					}
					$itineraries[] = array('legs' => array($leg1, $leg2));
					$found_this_hub++;
					if ($found_this_hub >= 3) {
						break;
					}
				}
			}
			if (count($itineraries) >= $limit * 3) {
				break;
			}
		}

		return $itineraries;
	}

	private static function calculate_transfer_detour_score($transfer_sp, ?array $from_node, ?array $to_node, $direct_dist) {
		if (!$from_node || !$to_node || $direct_dist === null) {
			return 1000;
		}
		$t_node = self::lookup_node(array('mode' => 'bus', 'ref' => $transfer_sp));
		if (!$t_node) {
			return 2000;
		}
		$d1 = self::coordinate_distance_meters($from_node, $t_node);
		$d2 = self::coordinate_distance_meters($t_node, $to_node);
		if ($d1 === null || $d2 === null) {
			return 2000;
		}
		return max(0, (int) round(($d1 + $d2) - $direct_dist));
	}

	private static function find_bus_train_transfers($from_stopplace, $to_station, $after_timestamp, $min_transfer_seconds, $limit, array $transfer_map, array $origin_cluster_keys, array $dest_cluster_keys) {
		$station_nodes = self::get_train_stations_reachable_by_bus($from_stopplace, $transfer_map);
		$itineraries = array();

		foreach ($station_nodes as $st_info) {
			$st_code = $st_info['station_code'];
			$bus_sp = $st_info['bus_stopplace'];
			$walk_sec = $st_info['walk_seconds'];

			if (isset($origin_cluster_keys['train:' . $st_code]) || isset($dest_cluster_keys['train:' . $st_code])) {
				continue;
			}

			$leg1_candidates = self::find_direct_bus_legs($from_stopplace, $bus_sp, $after_timestamp, 4);
			$found_this_station = 0;
			foreach ($leg1_candidates as $leg1) {
				$min_dep = self::leg_arrival_timestamp($leg1) + $walk_sec + $min_transfer_seconds;
				$leg2_candidates = self::find_direct_train_legs($st_code, $to_station, $min_dep, 2);
				foreach ($leg2_candidates as $leg2) {
					$itineraries[] = array('legs' => array($leg1, $leg2));
					$found_this_station++;
					if ($found_this_station >= 3) {
						break;
					}
				}
			}
			if (count($itineraries) >= $limit * 3) {
				break;
			}
		}

		return $itineraries;
	}

	private static function find_train_bus_transfers($from_station, $to_stopplace, $after_timestamp, $min_transfer_seconds, $limit, array $transfer_map, array $origin_cluster_keys, array $dest_cluster_keys) {
		$station_nodes = self::get_train_stations_with_direct_bus_to($to_stopplace, $transfer_map);
		$itineraries = array();

		foreach ($station_nodes as $st_info) {
			$st_code = $st_info['station_code'];
			$bus_sp = $st_info['bus_stopplace'];
			$walk_sec = $st_info['walk_seconds'];

			if (isset($origin_cluster_keys['train:' . $st_code]) || isset($dest_cluster_keys['train:' . $st_code])) {
				continue;
			}

			$leg1_candidates = self::find_direct_train_legs($from_station, $st_code, $after_timestamp, 4);
			$found_this_station = 0;
			foreach ($leg1_candidates as $leg1) {
				$min_dep = self::leg_arrival_timestamp($leg1) + $walk_sec + $min_transfer_seconds;
				$leg2_candidates = self::find_direct_bus_legs($bus_sp, $to_stopplace, $min_dep, 2);
				foreach ($leg2_candidates as $leg2) {
					$itineraries[] = array('legs' => array($leg1, $leg2));
					$found_this_station++;
					if ($found_this_station >= 3) {
						break;
					}
				}
			}
			if (count($itineraries) >= $limit * 3) {
				break;
			}
		}

		return $itineraries;
	}

	private static function find_train_train_transfers($from_station, $to_station, $after_timestamp, $min_transfer_seconds, $limit, array $origin_cluster_keys, array $dest_cluster_keys) {
		global $wpdb;
		$from_station = strtolower(trim((string) $from_station));
		$to_station = strtolower(trim((string) $to_station));

		$sql = '
			SELECT DISTINCT s1.station_code
			FROM ' . self::table('ovtd', 'journey_stops') . ' s_orig
			INNER JOIN ' . self::table('ovtd', 'journey_stops') . ' s1
				ON s1.journey_ref = s_orig.journey_ref AND s1.stop_order > s_orig.stop_order
			INNER JOIN ' . self::table('ovtd', 'journey_stops') . ' s2
				ON s2.station_code = s1.station_code
			INNER JOIN ' . self::table('ovtd', 'journey_stops') . ' s_dest
				ON s_dest.journey_ref = s2.journey_ref AND s_dest.stop_order > s2.stop_order
			WHERE s_orig.station_code = %s
				AND s_dest.station_code = %s
			LIMIT 8
		';
		$intermediate_stations = $wpdb->get_col($wpdb->prepare($sql, $from_station, $to_station));

		if (empty($intermediate_stations)) {
			return array();
		}

		$itineraries = array();
		foreach ($intermediate_stations as $st_code) {
			$st_code = strtolower((string) $st_code);
			if (isset($origin_cluster_keys['train:' . $st_code]) || isset($dest_cluster_keys['train:' . $st_code])) {
				continue;
			}

			$leg1_candidates = self::find_direct_train_legs($from_station, $st_code, $after_timestamp, 4);
			foreach ($leg1_candidates as $leg1) {
				$min_dep = self::leg_arrival_timestamp($leg1) + $min_transfer_seconds;
				$leg2_candidates = self::find_direct_train_legs($st_code, $to_station, $min_dep, 2);
				foreach ($leg2_candidates as $leg2) {
					$itineraries[] = array('legs' => array($leg1, $leg2));
					if (count($itineraries) >= $limit) {
						break 2;
					}
				}
			}
		}

		return $itineraries;
	}

	private static function find_multi_modal_two_transfers(array $from_terminals, array $to_terminals, $after_timestamp, $min_transfer_seconds, $limit, array $transfer_map, array $origin_cluster_keys, array $dest_cluster_keys) {
		$itineraries = array();

		foreach ($from_terminals as $orig) {
			$orig_walk = (int) $orig['seconds'];

			if ($orig['node']['mode'] === 'bus') {
				$st1_list = self::get_train_stations_reachable_by_bus($orig['node']['ref'], $transfer_map);
				foreach ($st1_list as $st1) {
					$s1_code = $st1['station_code'];
					$s1_bus_sp = $st1['bus_stopplace'];
					$s1_walk = $st1['walk_seconds'];

					if (isset($origin_cluster_keys['train:' . $s1_code])) continue;

					foreach ($to_terminals as $dest) {
						if ($dest['node']['mode'] === 'train') {
							$leg1_candidates = self::find_direct_bus_legs($orig['node']['ref'], $s1_bus_sp, $after_timestamp + $orig_walk, 2);
							foreach ($leg1_candidates as $leg1) {
								$min_dep = self::leg_arrival_timestamp($leg1) + $s1_walk + $min_transfer_seconds;
								$tt_actual = self::find_train_train_transfers($s1_code, $dest['node']['ref'], $min_dep, $min_transfer_seconds, 1, $origin_cluster_keys, $dest_cluster_keys);
								foreach ($tt_actual as $sub) {
									$itineraries[] = array('legs' => array_merge(array($leg1), $sub['legs']));
									if (count($itineraries) >= $limit) return $itineraries;
								}
							}
						} elseif ($dest['node']['mode'] === 'bus') {
							$st2_list = self::get_train_stations_with_direct_bus_to($dest['node']['ref'], $transfer_map);
							foreach ($st2_list as $st2) {
								$s2_code = $st2['station_code'];
								$s2_bus_sp = $st2['bus_stopplace'];
								$s2_walk = $st2['walk_seconds'];

								if ($s1_code === $s2_code) continue;

								$leg1_candidates = self::find_direct_bus_legs($orig['node']['ref'], $s1_bus_sp, $after_timestamp + $orig_walk, 2);
								foreach ($leg1_candidates as $leg1) {
									$min_dep_train = self::leg_arrival_timestamp($leg1) + $s1_walk + $min_transfer_seconds;
									$train_legs = self::find_direct_train_legs($s1_code, $s2_code, $min_dep_train, 1);
									foreach ($train_legs as $leg2) {
										$min_dep_bus2 = self::leg_arrival_timestamp($leg2) + $s2_walk + $min_transfer_seconds;
										$bus2_legs = self::find_direct_bus_legs($s2_bus_sp, $dest['node']['ref'], $min_dep_bus2, 1);
										foreach ($bus2_legs as $leg3) {
											$itineraries[] = array('legs' => array($leg1, $leg2, $leg3));
											if (count($itineraries) >= $limit) return $itineraries;
										}
									}
								}
							}
						}
					}
				}
			} elseif ($orig['node']['mode'] === 'train') {
				foreach ($to_terminals as $dest) {
					if ($dest['node']['mode'] === 'bus') {
						$st2_list = self::get_train_stations_with_direct_bus_to($dest['node']['ref'], $transfer_map);
						foreach ($st2_list as $st2) {
							$s2_code = $st2['station_code'];
							$s2_bus_sp = $st2['bus_stopplace'];
							$s2_walk = $st2['walk_seconds'];

							if ($orig['node']['ref'] === $s2_code) continue;

							$train_transfers = self::find_train_train_transfers($orig['node']['ref'], $s2_code, $after_timestamp + $orig_walk, $min_transfer_seconds, 1, $origin_cluster_keys, $dest_cluster_keys);
							foreach ($train_transfers as $sub_tt) {
								$last_train_leg = end($sub_tt['legs']);
								$min_dep_bus = self::leg_arrival_timestamp($last_train_leg) + $s2_walk + $min_transfer_seconds;
								$bus_legs = self::find_direct_bus_legs($s2_bus_sp, $dest['node']['ref'], $min_dep_bus, 1);
								foreach ($bus_legs as $b_leg) {
									$itineraries[] = array('legs' => array_merge($sub_tt['legs'], array($b_leg)));
									if (count($itineraries) >= $limit) return $itineraries;
								}
							}
						}
					}
				}
			}
		}

		return $itineraries;
	}
	/* =========================================================================
	   ANTI-BACKTRACKING & LOGICAL ROUTE VALIDATION
	   ========================================================================= */

	private static function validate_logical_itinerary(array $itinerary, array $origin_cluster_keys, array $dest_cluster_keys, array $transfer_map) {
		$legs = isset($itinerary['legs']) ? $itinerary['legs'] : array();
		$num_legs = count($legs);

		if ($num_legs === 0) return false;
		if ($num_legs === 1) return true;

		$visited_stops = array();
		$first_leg = $legs[0];
		$last_leg = end($legs);
		$direct_dist = null;

		if (isset($first_leg['from_node']['latitude']) && isset($last_leg['to_node']['latitude'])) {
			$direct_dist = self::coordinate_distance_meters($first_leg['from_node'], $last_leg['to_node']);
		}

		foreach ($legs as $idx => $leg) {
			$leg_stops = self::get_leg_visited_stops($leg);

			// Regel 1: Latere ritten mogen NOOIT het herkomstcluster aandoen
			if ($idx > 0) {
				foreach ($leg_stops as $st) {
					if (isset($origin_cluster_keys[$st])) {
						return false; // Backtracking naar beginhalte gedetecteerd!
					}
				}
			}

			// Regel 1b: Eerdere ritten mogen NOOIT het bestemmingscluster aandoen
			if ($idx < $num_legs - 1) {
				foreach ($leg_stops as $st) {
					if (isset($dest_cluster_keys[$st])) {
						return false; // Reiziger reed al langs bestemming!
					}
				}
			}

			// Regel 2: Geen overstap op dezelfde lijn in tegengestelde richting
			if ($idx > 0) {
				$prev_leg = $legs[$idx - 1];
				if (self::is_same_line_opposite_direction($prev_leg, $leg)) {
					return false;
				}
			}

			// Regel 3: Geen lussen
			foreach ($leg_stops as $stop_pos => $st) {
				if ($idx > 0 && $stop_pos === 0) {
					continue;
				}
				if (isset($visited_stops[$st])) {
					return false; // Lus gedetecteerd!
				}
			}

			// Regel 4: Geen buitensporige geografische omweg via de overstaplocatie
			if ($idx > 0 && $direct_dist !== null && $direct_dist >= 2000) {
				$transfer_node = isset($leg['from_node']) ? $leg['from_node'] : null;
				if ($transfer_node && isset($transfer_node['latitude']) && (float) $transfer_node['latitude'] != 0.0) {
					$d_orig_tf = self::coordinate_distance_meters($first_leg['from_node'], $transfer_node);
					$d_tf_dest = self::coordinate_distance_meters($transfer_node, $last_leg['to_node']);
					if ($d_orig_tf !== null && $d_tf_dest !== null) {
						$total_via_tf = $d_orig_tf + $d_tf_dest;
						if ($total_via_tf > max(14000, (int) round($direct_dist * 2.6))) {
							return false; // Excessieve geografische omweg!
						}
					}
				}
			}

			foreach ($leg_stops as $st) {
				$visited_stops[$st] = true;
			}
		}

		return true;
	}

	private static function is_same_line_opposite_direction(array $leg1, array $leg2) {
		if ($leg1['mode'] !== $leg2['mode']) {
			return false;
		}

		if ($leg1['mode'] === 'bus') {
			$line1 = isset($leg1['line_ref']) ? $leg1['line_ref'] : (isset($leg1['line']) ? $leg1['line'] : '');
			$line2 = isset($leg2['line_ref']) ? $leg2['line_ref'] : (isset($leg2['line']) ? $leg2['line'] : '');
			if ($line1 !== '' && $line1 === $line2) {
				$dir1 = isset($leg1['direction_type']) ? $leg1['direction_type'] : '';
				$dir2 = isset($leg2['direction_type']) ? $leg2['direction_type'] : '';
				if ($dir1 !== '' && $dir2 !== '' && $dir1 !== $dir2) {
					return true;
				}
			}
		}

		return false;
	}

	private static function get_leg_visited_stops(array $leg) {
		global $wpdb;
		static $cache = array();

		$key = $leg['mode'] . ':' . $leg['journey_ref'] . ':' . $leg['from_order'] . ':' . $leg['to_order'];
		if (isset($cache[$key])) {
			return $cache[$key];
		}

		$stops = array();

		if ($leg['mode'] === 'bus') {
			$p_ref = isset($leg['service_journey_pattern_ref']) ? $leg['service_journey_pattern_ref'] : '';
			$t_ref = isset($leg['time_demand_type_ref']) ? $leg['time_demand_type_ref'] : '';
			if ($p_ref !== '' && $t_ref !== '') {
				$sql = '
					SELECT DISTINCT q.stopplace_code
					FROM ' . self::table('ovhi', 'stop_offsets') . ' so
					LEFT JOIN ' . self::table('ovhi', 'assignments') . ' ass ON ass.scheduled_stop_point_ref = so.scheduled_stop_point_ref
					LEFT JOIN ' . self::table('ovhi', 'quays') . ' q ON q.quay_code = ass.quay_code
					WHERE so.service_journey_pattern_ref = %s
						AND so.time_demand_type_ref = %s
						AND so.stop_order >= %d
						AND so.stop_order <= %d
					ORDER BY so.stop_order ASC
				';
				$res = $wpdb->get_col($wpdb->prepare($sql, $p_ref, $t_ref, (int) $leg['from_order'], (int) $leg['to_order']));
				if ($res) {
					foreach ($res as $sp) {
						if ($sp !== null && $sp !== '') {
							$stops[] = 'bus:' . $sp;
						}
					}
				}
			}
		} elseif ($leg['mode'] === 'train') {
			$j_ref = (string) $leg['journey_ref'];
			$sql = '
				SELECT js.station_code
				FROM ' . self::table('ovtd', 'journey_stops') . ' js
				WHERE js.journey_ref = %s
					AND js.stop_order >= %d
					AND js.stop_order <= %d
				ORDER BY js.stop_order ASC
			';
			$res = $wpdb->get_col($wpdb->prepare($sql, $j_ref, (int) $leg['from_order'], (int) $leg['to_order']));
			if ($res) {
				foreach ($res as $st) {
					if ($st !== null && $st !== '') {
						$stops[] = 'train:' . strtolower((string) $st);
					}
				}
			}
		}

		$cache[$key] = $stops;
		return $stops;
	}

	private static function rank_and_limit_itineraries(array $itineraries, $limit) {
		if (empty($itineraries)) {
			return array();
		}

		$itineraries = self::dedupe_itineraries($itineraries);

		$undominated = array();
		foreach ($itineraries as $i => $cand) {
			$cand_first = $cand['legs'][0];
			$cand_last = end($cand['legs']);
			$cand_dep = self::leg_departure_timestamp($cand_first);
			$cand_arr = self::leg_arrival_timestamp($cand_last);
			$cand_transfers = count($cand['legs']) - 1;

			$dominated = false;
			foreach ($itineraries as $j => $other) {
				if ($i === $j) continue;

				$other_first = $other['legs'][0];
				$other_last = end($other['legs']);
				$other_dep = self::leg_departure_timestamp($other_first);
				$other_arr = self::leg_arrival_timestamp($other_last);
				$other_transfers = count($other['legs']) - 1;

				// 1. Zelfde vertrektijd, maar andere optie arriveert eerder of heeft minder overstappen
				if ($other_dep === $cand_dep && $other_arr <= $cand_arr && $other_transfers <= $cand_transfers) {
					if ($other_arr < $cand_arr || $other_transfers < $cand_transfers) {
						$dominated = true;
						break;
					}
				}

				// 2. Andere optie vertrekt iets later (binnen 15 min), maar arriveert sneller/eerder (bijv. sneldienst vs stoptrein)
				if ($other_dep > $cand_dep && ($other_dep - $cand_dep) <= 900 && $other_arr <= $cand_arr && $other_transfers <= $cand_transfers) {
					$dominated = true;
					break;
				}

				// 3. Excessieve reistijd (meer dan dubbele reistijd vergeleken met een reëel alternatief)
				$cand_dur = $cand_arr - $cand_dep;
				$other_dur = $other_arr - $other_dep;
				if ($cand_dur > 2 * $other_dur && $cand_dur > 3600 && $other_dep <= $cand_dep) {
					$dominated = true;
					break;
				}
			}

			if (!$dominated) {
				$undominated[] = $cand;
			}
		}

		if (empty($undominated)) {
			$undominated = $itineraries;
		}

		usort($undominated, function ($a, $b) {
			$a_first = $a['legs'][0];
			$b_first = $b['legs'][0];
			$a_dep = self::leg_departure_timestamp($a_first);
			$b_dep = self::leg_departure_timestamp($b_first);

			if ($a_dep !== $b_dep) {
				return $a_dep <=> $b_dep;
			}

			$a_last = end($a['legs']);
			$b_last = end($b['legs']);
			$a_arr = self::leg_arrival_timestamp($a_last);
			$b_arr = self::leg_arrival_timestamp($b_last);
			if ($a_arr !== $b_arr) {
				return $a_arr <=> $b_arr;
			}

			$a_transfers = count($a['legs']) - 1;
			$b_transfers = count($b['legs']) - 1;
			return $a_transfers <=> $b_transfers;
		});

		return array_slice($undominated, 0, $limit);
	}

	private static function dedupe_itineraries(array $itineraries) {
		$seen = array();
		$result = array();
		foreach ($itineraries as $itin) {
			$sig = self::itinerary_signature($itin['legs']);
			if (isset($seen[$sig])) {
				continue;
			}
			$seen[$sig] = true;
			$result[] = $itin;
		}
		return $result;
	}

	private static function itinerary_signature(array $legs) {
		$parts = array();
		foreach ($legs as $leg) {
			$parts[] = implode(
				':',
				array(
					$leg['mode'],
					$leg['journey_ref'],
					self::node_key($leg['from_node']),
					self::node_key($leg['to_node']),
					self::leg_departure_timestamp($leg),
					self::leg_arrival_timestamp($leg),
				)
			);
		}
		return implode('|', $parts);
	}

	/* =========================================================================
	   HUB & TRANSFER MAP HELPERS
	   ========================================================================= */

	private static function get_train_stations_reachable_by_bus($from_stopplace, array $transfer_map) {
		global $wpdb;
		static $cache = array();
		if (isset($cache[$from_stopplace])) {
			return $cache[$from_stopplace];
		}

		$auto_map = self::build_auto_transfer_map();
		$station_bus_map = array();

		foreach ($auto_map as $node_key => $targets) {
			if (strpos($node_key, 'bus:') === 0) {
				$sp = substr($node_key, 4);
				foreach ($targets as $t) {
					if ($t['node']['mode'] === 'train') {
						$station_bus_map[$sp][] = array(
							'station_code' => $t['node']['ref'],
							'bus_stopplace' => $sp,
							'walk_seconds' => (int) $t['seconds'],
						);
					}
				}
			}
		}

		if (empty($station_bus_map)) {
			$cache[$from_stopplace] = array();
			return array();
		}

		$sp_list = array_keys($station_bus_map);
		$from_info = self::lookup_stop_refs_and_names(array($from_stopplace));
		if (empty($from_info['refs'])) {
			$cache[$from_stopplace] = array();
			return array();
		}

		$from_ph = implode(',', array_fill(0, count($from_info['refs']), '%s'));
		$dest_ph = implode(',', array_fill(0, count($sp_list), '%s'));

		$patterns = $wpdb->get_results($wpdb->prepare('
			SELECT DISTINCT service_journey_pattern_ref, time_demand_type_ref, stop_order
			FROM ' . self::table('ovhi', 'stop_offsets') . '
			WHERE scheduled_stop_point_ref IN (' . $from_ph . ') AND for_boarding = 1
		', $from_info['refs']), ARRAY_A);

		if (empty($patterns)) {
			$cache[$from_stopplace] = array();
			return array();
		}

		$conditions = array();
		$params = array();
		foreach ($patterns as $p) {
			$conditions[] = '(fd.service_journey_pattern_ref = %s AND fd.time_demand_type_ref = %s AND fd.stop_order > %d)';
			$params[] = $p['service_journey_pattern_ref'];
			$params[] = $p['time_demand_type_ref'];
			$params[] = (int) $p['stop_order'];
		}
		$where_cond = '(' . implode(' OR ', $conditions) . ')';
		$sql = '
			SELECT DISTINCT q.stopplace_code
			FROM ' . self::table('ovhi', 'stop_offsets') . ' fd
			INNER JOIN ' . self::table('ovhi', 'assignments') . ' ad ON ad.scheduled_stop_point_ref = fd.scheduled_stop_point_ref
			INNER JOIN ' . self::table('ovhi', 'quays') . ' q ON q.quay_code = ad.quay_code
			WHERE ' . $where_cond . '
				AND fd.for_alighting = 1
				AND q.stopplace_code IN (' . $dest_ph . ')
		';
		$params = array_merge($params, $sp_list);
		$reachable_sps = $wpdb->get_col($wpdb->prepare($sql, $params));

		$results = array();
		if ($reachable_sps) {
			foreach ($reachable_sps as $sp) {
				if (!empty($station_bus_map[$sp])) {
					$results = array_merge($results, $station_bus_map[$sp]);
				}
			}
		}

		$results = self::sort_station_transfer_candidates($results);
		$cache[$from_stopplace] = $results;
		return $results;
	}

	private static function get_train_stations_with_direct_bus_to($to_stopplace, array $transfer_map) {
		global $wpdb;
		static $cache = array();
		if (isset($cache[$to_stopplace])) {
			return $cache[$to_stopplace];
		}

		$auto_map = self::build_auto_transfer_map();
		$station_bus_map = array();

		foreach ($auto_map as $node_key => $targets) {
			if (strpos($node_key, 'bus:') === 0) {
				$sp = substr($node_key, 4);
				foreach ($targets as $t) {
					if ($t['node']['mode'] === 'train') {
						$station_bus_map[$sp][] = array(
							'station_code' => $t['node']['ref'],
							'bus_stopplace' => $sp,
							'walk_seconds' => (int) $t['seconds'],
						);
					}
				}
			}
		}

		if (empty($station_bus_map)) {
			$cache[$to_stopplace] = array();
			return array();
		}

		$sp_list = array_keys($station_bus_map);
		$to_info = self::lookup_stop_refs_and_names(array($to_stopplace));
		if (empty($to_info['refs'])) {
			$cache[$to_stopplace] = array();
			return array();
		}

		$orig_ph = implode(',', array_fill(0, count($sp_list), '%s'));
		$to_ph = implode(',', array_fill(0, count($to_info['refs']), '%s'));

		$patterns = $wpdb->get_results($wpdb->prepare('
			SELECT DISTINCT service_journey_pattern_ref, time_demand_type_ref, stop_order
			FROM ' . self::table('ovhi', 'stop_offsets') . '
			WHERE scheduled_stop_point_ref IN (' . $to_ph . ') AND for_alighting = 1
		', $to_info['refs']), ARRAY_A);

		if (empty($patterns)) {
			$cache[$to_stopplace] = array();
			return array();
		}

		$conditions = array();
		$params = array();
		foreach ($patterns as $p) {
			$conditions[] = '(fo.service_journey_pattern_ref = %s AND fo.time_demand_type_ref = %s AND fo.stop_order < %d)';
			$params[] = $p['service_journey_pattern_ref'];
			$params[] = $p['time_demand_type_ref'];
			$params[] = (int) $p['stop_order'];
		}
		$where_cond = '(' . implode(' OR ', $conditions) . ')';
		$sql = '
			SELECT DISTINCT q.stopplace_code
			FROM ' . self::table('ovhi', 'stop_offsets') . ' fo
			INNER JOIN ' . self::table('ovhi', 'assignments') . ' af ON af.scheduled_stop_point_ref = fo.scheduled_stop_point_ref
			INNER JOIN ' . self::table('ovhi', 'quays') . ' q ON q.quay_code = af.quay_code
			WHERE ' . $where_cond . '
				AND fo.for_boarding = 1
				AND q.stopplace_code IN (' . $orig_ph . ')
		';
		$params = array_merge($params, $sp_list);
		$from_sps = $wpdb->get_col($wpdb->prepare($sql, $params));

		$results = array();
		if ($from_sps) {
			foreach ($from_sps as $sp) {
				if (!empty($station_bus_map[$sp])) {
					$results = array_merge($results, $station_bus_map[$sp]);
				}
			}
		}

		$results = self::sort_station_transfer_candidates($results);
		$cache[$to_stopplace] = $results;
		return $results;
	}

	private static function sort_station_transfer_candidates(array $candidates) {
		usort($candidates, function ($a, $b) {
			if ($a['walk_seconds'] !== $b['walk_seconds']) {
				return $a['walk_seconds'] <=> $b['walk_seconds'];
			}
			if ($a['station_code'] !== $b['station_code']) {
				return strcmp($a['station_code'], $b['station_code']);
			}
			return strcmp($a['bus_stopplace'], $b['bus_stopplace']);
		});
		return $candidates;
	}

	public static function build_auto_transfer_map(?array $nodes = null) {
		static $memory_cache = null;
		if (is_array($memory_cache)) {
			return $memory_cache;
		}

		$cache_key = 'ovrp_auto_transfer_map_' . self::VERSION . '_' . self::ROUTING_VERSION;
		$cached = self::cache_get($cache_key);
		if (is_array($cached)) {
			$memory_cache = $cached;
			return $cached;
		}

		if ($nodes === null) {
			$nodes = self::get_nodes();
		}

		$map = array();
		$bus_nodes = array();
		$train_nodes = array();

		foreach ($nodes as $node) {
			if ($node['mode'] === 'bus') {
				$bus_nodes[] = $node;
			} elseif ($node['mode'] === 'train') {
				$train_nodes[] = $node;
			}
		}

		// 1. Bus <-> Trein overstappen
		foreach ($bus_nodes as $bus) {
			$bus_place = self::normalize_search_text(isset($bus['place']) ? $bus['place'] : '');
			$bus_name = self::normalize_search_text(isset($bus['name']) ? $bus['name'] : '');

			foreach ($train_nodes as $train) {
				$dist = self::coordinate_distance_meters($bus, $train);
				$name_matches = ($bus_place !== '' && $bus_place === self::normalize_search_text(isset($train['place']) ? $train['place'] : '') && self::bus_stop_matches_station($bus_name, $train));

				if ($dist !== null && $dist <= self::MAX_TRANSFER_DISTANCE_METERS) {
					$walk_sec = max(self::DEFAULT_MIN_TRANSFER_SECONDS, (int) ceil($dist / 1.1));
				} elseif ($name_matches && ($dist === null || $dist <= self::MAX_NAMED_TRANSFER_DISTANCE_METERS)) {
					$walk_sec = $dist === null
						? self::DEFAULT_MIN_TRANSFER_SECONDS
						: max(self::DEFAULT_MIN_TRANSFER_SECONDS, (int) ceil($dist / 1.1));
				} else {
					continue;
				}

				self::add_transfer($map, $bus, $train, $walk_sec);
				self::add_transfer($map, $train, $bus, $walk_sec);
			}
		}

		// 2. Bus <-> Bus loopoverstappen tussen nabijgelegen haltes (<= 250m, bijv. op stations/knooppunten)
		$grid = array();
		foreach ($bus_nodes as $bus) {
			$lat = isset($bus['latitude']) ? (float) $bus['latitude'] : 0.0;
			$lon = isset($bus['longitude']) ? (float) $bus['longitude'] : 0.0;
			if ($lat != 0.0 && $lon != 0.0) {
				$gx = (int) floor($lat * 200);
				$gy = (int) floor($lon * 200);
				$grid[$gx . ':' . $gy][] = $bus;
			}
		}

		foreach ($bus_nodes as $bus1) {
			$lat1 = isset($bus1['latitude']) ? (float) $bus1['latitude'] : 0.0;
			$lon1 = isset($bus1['longitude']) ? (float) $bus1['longitude'] : 0.0;
			if ($lat1 == 0.0 || $lon1 == 0.0) continue;

			$gx = (int) floor($lat1 * 200);
			$gy = (int) floor($lon1 * 200);

			for ($dx = -1; $dx <= 1; $dx++) {
				for ($dy = -1; $dy <= 1; $dy++) {
					$cell = ($gx + $dx) . ':' . ($gy + $dy);
					if (empty($grid[$cell])) continue;

					foreach ($grid[$cell] as $bus2) {
						if ($bus1['ref'] >= $bus2['ref']) continue;
						$d = self::coordinate_distance_meters($bus1, $bus2);
						if ($d !== null && $d <= 250) {
							$walk_sec = max(120, (int) ceil($d / 1.1));
							self::add_transfer($map, $bus1, $bus2, $walk_sec);
							self::add_transfer($map, $bus2, $bus1, $walk_sec);
						}
					}
				}
			}
		}

		$memory_cache = $map;
		self::cache_set($cache_key, $map, 12 * HOUR_IN_SECONDS);
		return $map;
	}

	private static function bus_stop_matches_station($bus_name_key, array $station) {
		$st_name_key = self::normalize_search_text(isset($station['name']) ? $station['name'] : '');
		$place_key = self::normalize_search_text(isset($station['place']) ? $station['place'] : '');
		if ($st_name_key === '' || $place_key === '') {
			return false;
		}

		$aliases = array(
			$st_name_key,
			'station ' . $st_name_key,
			$st_name_key . ' station',
			'station',
			'hoofdstation',
			'centraal station',
			$place_key . ' station',
			'station ' . $place_key,
		);

		foreach ($aliases as $alias) {
			if (self::normalized_phrase_matches($bus_name_key, $alias)) {
				return true;
			}
		}

		return false;
	}

	private static function normalized_phrase_matches($haystack, $needle) {
		$haystack = ' ' . self::normalize_search_text($haystack) . ' ';
		$needle = ' ' . self::normalize_search_text($needle) . ' ';
		return trim($needle) !== '' && strpos($haystack, $needle) !== false;
	}

	private static function add_transfer(array &$map, array $from, array $to, $seconds) {
		$k = self::node_key($from);
		if (!isset($map[$k])) {
			$map[$k] = array();
		}
		$target_k = self::node_key($to);
		foreach ($map[$k] as $idx => $existing) {
			if (self::node_key($existing['node']) === $target_k) {
				if ($seconds < $existing['seconds']) {
					$map[$k][$idx]['seconds'] = $seconds;
				}
				return;
			}
		}
		$map[$k][] = array('node' => $to, 'seconds' => (int) $seconds);
	}

	private static function merge_transfer_maps(array $primary, array $secondary) {
		$res = $primary;
		foreach ($secondary as $k => $entries) {
			if (!isset($res[$k])) {
				$res[$k] = array();
			}
			foreach ($entries as $entry) {
				self::add_transfer($res, self::parse_node_shorthand($k), $entry['node'], $entry['seconds']);
			}
		}
		return $res;
	}

	private static function parse_transfer_map($value) {
		$value = trim((string) $value);
		if ($value === '') return array();
		$map = array();
		foreach (explode(';', $value) as $part) {
			$part = trim($part);
			if ($part === '') continue;
			$tokens = array_map('trim', explode(',', $part));
			if (count($tokens) < 3) continue;
			$from = self::parse_node_shorthand($tokens[0]);
			$to = self::parse_node_shorthand($tokens[1]);
			$sec = (int) $tokens[2];
			if (!$from || !$to || $sec <= 0) continue;
			self::add_transfer($map, $from, $to, $sec);
			self::add_transfer($map, $to, $from, $sec);
		}
		return $map;
	}

	private static function parse_node_shorthand($value) {
		return self::parse_node_value($value);
	}

	private static function transfer_nodes(array $node, array $transfer_map) {
		$nodes = array(array('node' => $node, 'seconds' => 0));
		$k = self::node_key($node);
		if (!empty($transfer_map[$k])) {
			foreach ($transfer_map[$k] as $t) {
				$nodes[] = $t;
			}
		}
		return $nodes;
	}

	private static function terminal_nodes(array $node, array $transfer_map) {
		$nodes = array();
		foreach (self::transfer_nodes($node, $transfer_map) as $t) {
			$k = self::node_key($t['node']);
			if (!isset($nodes[$k])) {
				$nodes[$k] = $t;
			}
		}
		return array_values($nodes);
	}
	/* =========================================================================
	   REALTIME, NOTICES & DUPLICATE FILTERING
	   ========================================================================= */

	private static function leg_departure_timestamp(array $leg) {
		return isset($leg['effective_departure_timestamp']) ? (int) $leg['effective_departure_timestamp'] : (int) $leg['departure_timestamp'];
	}

	private static function leg_arrival_timestamp(array $leg) {
		return isset($leg['effective_arrival_timestamp']) ? (int) $leg['effective_arrival_timestamp'] : (int) $leg['arrival_timestamp'];
	}

	private static function sort_and_limit_legs(array $legs, $limit, $after_timestamp = null) {
		$legs = self::dedupe_legs($legs);
		$legs = self::attach_realtime_to_legs($legs);
		$legs = self::filter_cancelled_legs($legs);
		if ($after_timestamp !== null) {
			$legs = array_values(array_filter($legs, function ($leg) use ($after_timestamp) {
				return self::leg_departure_timestamp($leg) >= (int) $after_timestamp;
			}));
		}

		usort($legs, function ($a, $b) {
			$a_dep = self::leg_departure_timestamp($a);
			$b_dep = self::leg_departure_timestamp($b);
			if ($a_dep === $b_dep) {
				return self::leg_arrival_timestamp($a) <=> self::leg_arrival_timestamp($b);
			}
			return $a_dep <=> $b_dep;
		});

		return array_slice($legs, 0, $limit);
	}

	private static function dedupe_legs(array $legs) {
		$seen = array();
		$res = array();
		foreach ($legs as $leg) {
			$k = implode(':', array($leg['mode'], (string) $leg['journey_ref'], self::node_key($leg['from_node']), self::node_key($leg['to_node']), $leg['departure_timestamp']));
			if (isset($seen[$k])) continue;
			$seen[$k] = true;
			$res[] = $leg;
		}
		return $res;
	}

	private static function filter_duplicate_legs(array $legs) {
		if (count($legs) <= 1) return $legs;

		$grouped = array();
		foreach ($legs as $leg) {
			$k = implode(':', array($leg['mode'], isset($leg['line']) ? $leg['line'] : '', self::node_key($leg['from_node']), self::node_key($leg['to_node']), $leg['departure_timestamp']));
			if (!isset($grouped[$k])) {
				$grouped[$k] = array();
			}
			$grouped[$k][] = $leg;
		}

		$result = array();
		foreach ($grouped as $group) {
			if (count($group) === 1) {
				$result[] = $group[0];
				continue;
			}
			usort($group, function ($a, $b) {
				$a_from = isset($a['from_date']) ? (string) $a['from_date'] : '';
				$b_from = isset($b['from_date']) ? (string) $b['from_date'] : '';
				return strcmp($b_from, $a_from);
			});
			$result[] = $group[0];
		}

		return $result;
	}

	private static function attach_realtime_to_legs(array $legs) {
		if (empty($legs) || !self::table_exists('ovhi', 'realtime_delays')) {
			return $legs;
		}

		$journey_refs = array();
		foreach ($legs as $leg) {
			$journey_refs[] = (string) $leg['journey_ref'];
		}
		$delay_map = self::get_realtime_delay_map_for_leg_batch($journey_refs, $legs);

		foreach ($legs as $idx => $leg) {
			$from_k = $leg['mode'] . ':' . $leg['journey_ref'] . ':' . $leg['from_node']['ref'];
			$to_k = $leg['mode'] . ':' . $leg['journey_ref'] . ':' . $leg['to_node']['ref'];

			$from_delay = isset($delay_map[$from_k]) ? $delay_map[$from_k] : array('delay_seconds' => 0, 'is_cancelled' => false, 'has_realtime' => false);
			$to_delay = isset($delay_map[$to_k]) ? $delay_map[$to_k] : array('delay_seconds' => 0, 'is_cancelled' => false, 'has_realtime' => false);
			$available_delays = array();
			if (!empty($from_delay['has_realtime'])) {
				$available_delays[] = (int) $from_delay['delay_seconds'];
			}
			if (!empty($to_delay['has_realtime'])) {
				$available_delays[] = (int) $to_delay['delay_seconds'];
			}
			$delay_seconds = !empty($available_delays)
				? max($available_delays)
				: (isset($leg['realtime_delay_seconds']) ? (int) $leg['realtime_delay_seconds'] : (isset($leg['delay_seconds']) ? (int) $leg['delay_seconds'] : 0));
			$is_cancelled = !empty($from_delay['is_cancelled'])
				|| !empty($to_delay['is_cancelled'])
				|| !empty($leg['realtime_is_cancelled'])
				|| !empty($leg['is_cancelled']);

			$legs[$idx]['realtime_delay_seconds'] = $delay_seconds;
			$legs[$idx]['realtime_is_cancelled'] = $is_cancelled;
			$legs[$idx]['effective_departure_timestamp'] = (int) $leg['departure_timestamp'] + $delay_seconds;
			$legs[$idx]['effective_arrival_timestamp'] = (int) $leg['arrival_timestamp'] + $delay_seconds;
		}

		return $legs;
	}

	private static function filter_cancelled_legs(array $legs) {
		$res = array();
		foreach ($legs as $leg) {
			if (!empty($leg['realtime_is_cancelled'])) {
				continue;
			}
			$res[] = $leg;
		}
		return $res;
	}

	private static function get_realtime_delay_map_for_leg_batch(array $journey_refs, array $legs) {
		$journey_refs = array_values(array_unique(array_filter(array_map('strval', $journey_refs))));
		if (empty($journey_refs)) {
			return array();
		}

		if (class_exists('OV_Halte_Importer') && is_callable(array('OV_Halte_Importer', 'maybe_sync_remote_realtime_delays')) && is_callable(array('OV_Halte_Importer', 'get_realtime_delay_map'))) {
			$stop_codes = array();
			foreach ($legs as $leg) {
				if (!empty($leg['from_node']['ref'])) $stop_codes[] = (string) $leg['from_node']['ref'];
				if (!empty($leg['to_node']['ref'])) $stop_codes[] = (string) $leg['to_node']['ref'];
			}
			$stop_codes = array_values(array_unique(array_filter(array_map('trim', $stop_codes))));
			OV_Halte_Importer::maybe_sync_remote_realtime_delays();
			$rt_map = OV_Halte_Importer::get_realtime_delay_map($journey_refs, $stop_codes);
			$final = array();
			foreach ($legs as $leg) {
				$ref = (string) $leg['journey_ref'];
				$from_sp = (string) $leg['from_node']['ref'];
				$to_sp = (string) $leg['to_node']['ref'];
				$from_key = $ref . '|' . $from_sp;
				$to_key = $ref . '|' . $to_sp;
				$final[$leg['mode'] . ':' . $ref . ':' . $from_sp] = isset($rt_map[$from_key])
					? array_merge($rt_map[$from_key], array('has_realtime' => true))
					: array('delay_seconds' => 0, 'is_cancelled' => false, 'has_realtime' => false);
				$final[$leg['mode'] . ':' . $ref . ':' . $to_sp] = isset($rt_map[$to_key])
					? array_merge($rt_map[$to_key], array('has_realtime' => true))
					: array('delay_seconds' => 0, 'is_cancelled' => false, 'has_realtime' => false);
			}
			return $final;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'ovhi_realtime_delays';
		$ph = implode(',', array_fill(0, count($journey_refs), '%s'));
		$rows = $wpdb->get_results($wpdb->prepare('SELECT journey_ref, stop_code, delay_seconds, is_cancelled FROM ' . $table . ' WHERE journey_ref IN (' . $ph . ')', $journey_refs), ARRAY_A);

		$map = array();
		if ($rows) {
			foreach ($rows as $r) {
				$map[$r['journey_ref'] . '|' . $r['stop_code']] = array(
					'delay_seconds' => (int) $r['delay_seconds'],
					'is_cancelled' => !empty($r['is_cancelled']),
					'has_realtime' => true,
				);
			}
		}

		$final = array();
		foreach ($legs as $leg) {
			$ref = (string) $leg['journey_ref'];
			$from_sp = (string) $leg['from_node']['ref'];
			$to_sp = (string) $leg['to_node']['ref'];
			$final[$leg['mode'] . ':' . $ref . ':' . $from_sp] = isset($map[$ref . '|' . $from_sp]) ? $map[$ref . '|' . $from_sp] : array('delay_seconds' => 0, 'is_cancelled' => false, 'has_realtime' => false);
			$final[$leg['mode'] . ':' . $ref . ':' . $to_sp] = isset($map[$ref . '|' . $to_sp]) ? $map[$ref . '|' . $to_sp] : array('delay_seconds' => 0, 'is_cancelled' => false, 'has_realtime' => false);
		}
		return $final;
	}

	private static function add_notices_to_legs(array $legs) {
		if (empty($legs) || !self::table_exists('ovhi', 'notices') || !self::table_exists('ovhi', 'notice_assignments')) {
			foreach ($legs as $idx => $leg) {
				$legs[$idx]['notice'] = '';
			}
			return $legs;
		}

		$bus_refs = array();
		foreach ($legs as $leg) {
			if ($leg['mode'] === 'bus') {
				$bus_refs[] = (string) $leg['journey_ref'];
			}
		}

		foreach ($legs as $idx => $leg) {
			$legs[$idx]['notice'] = '';
		}

		if (empty($bus_refs)) {
			return $legs;
		}

		global $wpdb;
		$bus_refs = array_values(array_unique($bus_refs));
		$ph = implode(',', array_fill(0, count($bus_refs), '%s'));

		$sql = '
			SELECT na.noticed_object_ref AS journey_ref, GROUP_CONCAT(n.notice_text ORDER BY n.notice_id SEPARATOR " / ") AS footnote
			FROM ' . self::table('ovhi', 'notice_assignments') . ' na
			INNER JOIN ' . self::table('ovhi', 'notices') . ' n ON n.notice_id = na.notice_ref
			WHERE na.noticed_object_ref IN (' . $ph . ') AND na.name_of_ref_class = "ServiceJourney"
			GROUP BY na.noticed_object_ref
		';
		$rows = $wpdb->get_results($wpdb->prepare($sql, $bus_refs), ARRAY_A);
		$notes_map = array();
		if ($rows) {
			foreach ($rows as $r) {
				$notes_map[$r['journey_ref']] = $r['footnote'];
			}
		}

		foreach ($legs as $idx => $leg) {
			if ($leg['mode'] === 'bus' && isset($notes_map[$leg['journey_ref']])) {
				$legs[$idx]['notice'] = $notes_map[$leg['journey_ref']];
			}
		}

		return $legs;
	}

	private static function availability_matches_date(array $availability, $service_date) {
		$from_date = isset($availability['from_date']) ? (string) $availability['from_date'] : '';
		$to_date = isset($availability['to_date']) ? (string) $availability['to_date'] : '';
		$bits = isset($availability['valid_day_bits']) ? (string) $availability['valid_day_bits'] : '';
		if ($from_date === '' || $to_date === '' || $service_date < $from_date || $service_date > $to_date) {
			return false;
		}
		if ($bits === '') return true;
		$start = new DateTimeImmutable($from_date . ' 00:00:00');
		$date = new DateTimeImmutable($service_date . ' 00:00:00');
		$index = (int) $start->diff($date)->format('%a');
		return $index >= 0 && $index < strlen($bits) && $bits[$index] === '1';
	}

	private static function footnote_matches_date(array $footnote, $service_date, $dataset_from) {
		$bits = isset($footnote['run_bits']) ? (string) $footnote['run_bits'] : '';
		if ($bits === '') return true;
		$start = new DateTimeImmutable($dataset_from . ' 00:00:00');
		$date = new DateTimeImmutable($service_date . ' 00:00:00');
		$index = (int) $start->diff($date)->format('%a');
		return $index >= 0 && $index < strlen($bits) && $bits[$index] === '1';
	}

	public static function train_dataset_from() {
		$info = get_option('ovtd_import_info', array());
		$validity = is_array($info) && isset($info['validity']) ? (string) $info['validity'] : '';
		if (preg_match('/(\d{4}-\d{2}-\d{2})/', $validity, $matches)) {
			return $matches[1];
		}
		return gmdate('Y-m-d');
	}

	private static function candidate_service_dates($after_timestamp) {
		$tz = new DateTimeZone('Europe/Amsterdam');
		$dt = (new DateTimeImmutable('@' . (int) $after_timestamp))->setTimezone($tz);
		$dates = array();
		if ((int) $dt->format('H') < 4) {
			$dates[] = $dt->modify('-1 day')->format('Y-m-d');
		}
		$dates[] = $dt->format('Y-m-d');
		$dates[] = $dt->modify('+1 day')->format('Y-m-d');
		return array_values(array_unique($dates));
	}

	private static function seconds_from_service_midnight($service_date, $timestamp) {
		$tz = new DateTimeZone('Europe/Amsterdam');
		$service_start = (new DateTimeImmutable($service_date . ' 00:00:00', $tz))->getTimestamp();
		return (int) $timestamp - $service_start;
	}

	private static function timestamp_from_service_seconds($service_date, $seconds) {
		$tz = new DateTimeZone('Europe/Amsterdam');
		$service_start = (new DateTimeImmutable($service_date . ' 00:00:00', $tz))->getTimestamp();
		return $service_start + (int) $seconds;
	}

	private static function parse_when_timestamp($value) {
		$value = trim((string) $value);
		if ($value === '') return time();
		$tz = new DateTimeZone('Europe/Amsterdam');
		$parsed = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $value, $tz);
		if (!$parsed) {
			$parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i', $value, $tz);
		}
		if (!$parsed) {
			$ts = strtotime($value);
			return $ts !== false ? $ts : time();
		}
		return $parsed->getTimestamp();
	}

	private static function default_when_value() {
		return wp_date('Y-m-d\TH:i', time());
	}
	/* =========================================================================
	   DETAILS MODAL & INTERMEDIATE STOPS
	   ========================================================================= */

	public static function ajax_route_details() {
		check_ajax_referer('ovrp_route_details', 'nonce');
		$encoded = isset($_POST['itinerary']) ? sanitize_text_field(wp_unslash($_POST['itinerary'])) : '';
		$json = base64_decode($encoded, true);
		$payload = $json !== false ? json_decode($json, true) : null;

		if (!is_array($payload) || empty($payload) || count($payload) > 6) {
			wp_send_json_error(array('message' => 'Ongeldig reisdetail.'));
		}

		$itinerary = array('legs' => array());
		foreach ($payload as $item) {
			if (!is_array($item) || !in_array(isset($item['mode']) ? $item['mode'] : '', array('bus', 'train'), true)) {
				wp_send_json_error(array('message' => 'Ongeldig reisdeel.'));
			}
			$mode = $item['mode'];
			$from_node = isset($item['from']) ? self::parse_node_value(sanitize_text_field($item['from'])) : null;
			$to_node = isset($item['to']) ? self::parse_node_value(sanitize_text_field($item['to'])) : null;
			$journey_ref = isset($item['journey_ref']) ? sanitize_text_field($item['journey_ref']) : '';
			$from_order = isset($item['from_order']) ? absint($item['from_order']) : -1;
			$to_order = isset($item['to_order']) ? absint($item['to_order']) : -1;

			if (!$from_node || !$to_node || $from_node['mode'] !== $mode || $to_node['mode'] !== $mode || $journey_ref === '' || $to_order <= $from_order) {
				wp_send_json_error(array('message' => 'Ongeldig reisdeel.'));
			}

			$from_node = self::lookup_node($from_node) ?: $from_node;
			$to_node = self::lookup_node($to_node) ?: $to_node;

			$leg = array(
				'mode' => $mode,
				'service_mode' => isset($item['service_mode']) ? sanitize_key($item['service_mode']) : 'bus',
				'journey_ref' => $journey_ref,
				'from_node' => $from_node,
				'to_node' => $to_node,
				'from_order' => $from_order,
				'to_order' => $to_order,
				'line' => isset($item['line']) ? sanitize_text_field($item['line']) : '',
				'base_departure_seconds' => isset($item['base_departure_seconds']) ? (int) $item['base_departure_seconds'] : 0,
				'departure_timestamp' => isset($item['departure_timestamp']) ? (int) $item['departure_timestamp'] : 0,
				'arrival_timestamp' => isset($item['arrival_timestamp']) ? (int) $item['arrival_timestamp'] : 0,
				'attributes' => isset($item['attributes']) ? sanitize_text_field($item['attributes']) : '',
				'notice' => isset($item['notice']) ? sanitize_text_field($item['notice']) : '',
			);
			if ($mode === 'bus') {
				$leg['service_journey_pattern_ref'] = isset($item['pattern_ref']) ? sanitize_text_field($item['pattern_ref']) : '';
				$leg['time_demand_type_ref'] = isset($item['time_ref']) ? sanitize_text_field($item['time_ref']) : '';
			}
			$itinerary['legs'][] = $leg;
		}

		wp_send_json_success(array('html' => self::render_itinerary_detail_content($itinerary, array())));
	}

	private static function get_leg_detail_rows(array $leg) {
		if ($leg['mode'] === 'bus') {
			return self::get_bus_leg_detail_rows($leg);
		}
		if ($leg['mode'] === 'train') {
			return self::get_train_leg_detail_rows($leg);
		}
		return array();
	}

	private static function get_bus_leg_detail_rows(array $leg) {
		global $wpdb;
		$sql = '
			SELECT so.offset_seconds, s.stop_name, q.quay_name, q.stopplace_code, sp.stopplace_name
			FROM ' . self::table('ovhi', 'stop_offsets') . ' so
			INNER JOIN ' . self::table('ovhi', 'scheduled_stops') . ' s ON s.scheduled_stop_point_ref = so.scheduled_stop_point_ref
			LEFT JOIN ' . self::table('ovhi', 'assignments') . ' ass ON ass.scheduled_stop_point_ref = so.scheduled_stop_point_ref
			LEFT JOIN ' . self::table('ovhi', 'quays') . ' q ON q.quay_code = ass.quay_code
			LEFT JOIN ' . self::table('ovhi', 'stopplaces') . ' sp ON sp.stopplace_code = q.stopplace_code
			WHERE so.service_journey_pattern_ref = %s
				AND so.time_demand_type_ref = %s
				AND so.stop_order >= %d
				AND so.stop_order <= %d
			ORDER BY so.stop_order ASC, so.offset_seconds ASC
		';
		$rows = $wpdb->get_results(
			$wpdb->prepare($sql, $leg['service_journey_pattern_ref'], $leg['time_demand_type_ref'], (int) $leg['from_order'], (int) $leg['to_order']),
			ARRAY_A
		);

		if (!$rows) return array();

		$quay_counts = array();
		foreach ($rows as $r) {
			$sp = isset($r['stopplace_code']) ? (string) $r['stopplace_code'] : '';
			$qn = isset($r['quay_name']) ? trim((string) $r['quay_name']) : '';
			if ($sp !== '' && $qn !== '') {
				if (!isset($quay_counts[$sp])) $quay_counts[$sp] = array();
				$quay_counts[$sp][$qn] = true;
			}
		}

		$detail_rows = array();
		foreach ($rows as $r) {
			$sp = isset($r['stopplace_code']) ? (string) $r['stopplace_code'] : '';
			$platform = trim((string) $r['quay_name']);
			$show_plat = $platform !== '' && isset($quay_counts[$sp]) && count($quay_counts[$sp]) > 1;

			$name = trim((string) $r['stopplace_name']);
			if ($name === '') $name = trim((string) $r['stop_name']);
			if ($name === '') $name = 'Halte';

			$detail_rows[] = array(
				'name' => $name,
				'platform' => $show_plat ? 'perron ' . $platform : '',
				'time' => self::format_service_seconds((int) $leg['base_departure_seconds'] + (int) $r['offset_seconds']),
			);
		}
		return $detail_rows;
	}

	private static function get_train_leg_detail_rows(array $leg) {
		global $wpdb;
		$sql = '
			SELECT js.arrival_seconds, js.departure_seconds, s.station_name
			FROM ' . self::table('ovtd', 'journey_stops') . ' js
			LEFT JOIN ' . self::table('ovtd', 'stations') . ' s ON s.station_code = js.station_code
			WHERE js.journey_ref = %s
				AND js.stop_order >= %d
				AND js.stop_order <= %d
			ORDER BY js.stop_order ASC
		';
		$rows = $wpdb->get_results(
			$wpdb->prepare($sql, $leg['journey_ref'], (int) $leg['from_order'], (int) $leg['to_order']),
			ARRAY_A
		);

		if (!$rows) return array();

		$detail_rows = array();
		foreach ($rows as $r) {
			$sec = (int) $r['departure_seconds'];
			if ($sec < 0) $sec = (int) $r['arrival_seconds'];
			$detail_rows[] = array(
				'name' => trim((string) $r['station_name']) !== '' ? (string) $r['station_name'] : 'Station',
				'platform' => '',
				'time' => $sec >= 0 ? self::format_service_seconds($sec) : '',
			);
		}
		return $detail_rows;
	}

	private static function lookup_stop_refs_and_names(array $stopplace_codes) {
		global $wpdb;
		$stopplace_codes = array_values(array_unique(array_filter(array_map('trim', $stopplace_codes))));
		if (empty($stopplace_codes)) {
			return array('refs' => array(), 'stopplace_map' => array(), 'names' => array());
		}

		$ph = implode(',', array_fill(0, count($stopplace_codes), '%s'));
		$sql = '
			SELECT ass.scheduled_stop_point_ref, q.stopplace_code, sp.stopplace_name, s.stop_name
			FROM ' . self::table('ovhi', 'quays') . ' q
			INNER JOIN ' . self::table('ovhi', 'assignments') . ' ass ON ass.quay_code = q.quay_code
			LEFT JOIN ' . self::table('ovhi', 'stopplaces') . ' sp ON sp.stopplace_code = q.stopplace_code
			LEFT JOIN ' . self::table('ovhi', 'scheduled_stops') . ' s ON s.scheduled_stop_point_ref = ass.scheduled_stop_point_ref
			WHERE q.stopplace_code IN (' . $ph . ')
		';
		$rows = $wpdb->get_results($wpdb->prepare($sql, $stopplace_codes), ARRAY_A);

		$refs = array();
		$map = array();
		$names = array();

		if ($rows) {
			foreach ($rows as $r) {
				$ref = (string) $r['scheduled_stop_point_ref'];
				$refs[] = $ref;
				$map[$ref] = (string) $r['stopplace_code'];
				$name = trim((string) $r['stopplace_name']);
				if ($name === '') $name = trim((string) $r['stop_name']);
				$names[$ref] = $name !== '' ? $name : (string) $r['stopplace_code'];
			}
		}

		return array(
			'refs' => array_values(array_unique($refs)),
			'stopplace_map' => $map,
			'names' => $names,
		);
	}

	private static function parse_node_value($value) {
		$value = trim((string) $value);
		if ($value === '') return null;
		$parts = explode('|', $value, 2);
		if (count($parts) !== 2) return null;
		$mode = $parts[0];
		$ref = $parts[1];
		if (!in_array($mode, array('bus', 'train'), true) || $ref === '') {
			return null;
		}
		return array('mode' => $mode, 'ref' => $mode === 'train' ? strtolower($ref) : $ref, 'label' => $ref);
	}

	private static function node_by_value(array $nodes, $value) {
		$node = self::parse_node_value($value);
		if (!$node) return null;
		$k = self::node_key($node);
		return isset($nodes[$k]) ? $nodes[$k] : null;
	}

	private static function node_by_value_lazy($value) {
		$node = self::parse_node_value($value);
		if (!$node) return null;
		return self::lookup_node($node);
	}

	private static function lookup_node(array $node) {
		global $wpdb;
		static $cache = array();
		$k = self::node_key($node);
		if (array_key_exists($k, $cache)) {
			return $cache[$k];
		}

		if ($node['mode'] === 'bus' && self::table_exists('ovhi', 'stopplaces')) {
			$row = $wpdb->get_row($wpdb->prepare('SELECT stopplace_code, stopplace_name, town, latitude, longitude FROM ' . self::table('ovhi', 'stopplaces') . ' WHERE stopplace_code = %s LIMIT 1', $node['ref']), ARRAY_A);
			if ($row) {
				$name = trim((string) $row['stopplace_name']);
				$cache[$k] = array(
					'mode' => 'bus',
					'ref' => (string) $row['stopplace_code'],
					'name' => $name !== '' ? $name : (string) $row['stopplace_code'],
					'place' => trim((string) $row['town']),
					'latitude' => (float) $row['latitude'],
					'longitude' => (float) $row['longitude'],
					'label' => self::format_node_label($name, (string) $row['stopplace_code']),
				);
				return $cache[$k];
			}
		} elseif ($node['mode'] === 'train' && self::table_exists('ovtd', 'stations')) {
			$row = $wpdb->get_row($wpdb->prepare('SELECT station_code, station_name, x, y FROM ' . self::table('ovtd', 'stations') . ' WHERE station_code = %s LIMIT 1', $node['ref']), ARRAY_A);
			if ($row) {
				$name = trim((string) $row['station_name']);
				$coords = self::rd_to_wgs84((int) $row['x'], (int) $row['y']);
				$cache[$k] = array(
					'mode' => 'train',
					'ref' => strtolower((string) $row['station_code']),
					'name' => $name !== '' ? $name : strtoupper((string) $row['station_code']),
					'place' => self::station_place_name($name),
					'latitude' => $coords['lat'],
					'longitude' => $coords['lon'],
					'label' => self::format_node_label($name, (string) $row['station_code']),
				);
				return $cache[$k];
			}
		}

		$cache[$k] = null;
		return null;
	}

	private static function node_value(array $node) {
		return $node['mode'] . '|' . $node['ref'];
	}

	private static function node_key(array $node) {
		return $node['mode'] . ':' . $node['ref'];
	}

	private static function node_label(array $node, array $nodes = array()) {
		if (!empty($node['label']) && $node['label'] !== $node['ref']) {
			return $node['label'];
		}
		$k = self::node_key($node);
		if (isset($nodes[$k])) {
			return $nodes[$k]['label'];
		}
		$looked_up = self::lookup_node($node);
		if ($looked_up && !empty($looked_up['label'])) {
			return $looked_up['label'];
		}
		return !empty($node['label']) ? $node['label'] : $node['ref'];
	}

	private static function format_node_label($name, $fallback) {
		$name = trim((string) $name);
		return $name !== '' ? $name : trim((string) $fallback);
	}

	private static function bus_direction_label(array $row) {
		$dest = isset($row['destination_display']) ? trim((string) $row['destination_display']) : '';
		if ($dest === '' && isset($row['line_name'])) {
			$dest = trim((string) $row['line_name']);
		}
		if ($dest === '') return '';
		if (stripos($dest, 'richting ') === 0) return $dest;
		return 'richting ' . $dest;
	}

	private static function sanitize_hex_colour($value) {
		$value = strtoupper(trim((string) $value));
		$value = ltrim($value, '#');
		return preg_match('/^[0-9A-F]{6}$/', $value) ? '#' . $value : '';
	}

	private static function contrast_text_colour($background) {
		$background = ltrim(self::sanitize_hex_colour($background), '#');
		if (strlen($background) !== 6) return '#FFFFFF';
		$r = hexdec(substr($background, 0, 2));
		$g = hexdec(substr($background, 2, 2));
		$b = hexdec(substr($background, 4, 2));
		$lum = (($r * 299) + ($g * 587) + ($b * 114)) / 1000;
		return $lum >= 150 ? '#000000' : '#FFFFFF';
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
		return array('lat' => $lat, 'lon' => $lon);
	}

	private static function coordinate_distance_meters(array $first, array $second) {
		$lat1 = isset($first['latitude']) ? (float) $first['latitude'] : 0.0;
		$lon1 = isset($first['longitude']) ? (float) $first['longitude'] : 0.0;
		$lat2 = isset($second['latitude']) ? (float) $second['latitude'] : 0.0;
		$lon2 = isset($second['longitude']) ? (float) $second['longitude'] : 0.0;
		if ($lat1 == 0.0 || $lon1 == 0.0 || $lat2 == 0.0 || $lon2 == 0.0) return null;
		$dLat = deg2rad($lat2 - $lat1);
		$dLon = deg2rad($lon2 - $lon1);
		$a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
		$a = min(1.0, max(0.0, $a));
		return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
	}

	private static function station_place_name($station_name) {
		$name = trim((string) $station_name);
		if ($name === '') return '';
		$parts = preg_split('/\s+/', $name);
		if (!$parts || count($parts) < 2) return $name;
		$last_two = strtolower(implode(' ', array_slice($parts, -2)));
		if ($last_two === 'station noord') {
			array_pop($parts);
			array_pop($parts);
			return implode(' ', $parts);
		}
		$suffixes = array('centrum', 'centraal', 'oost', 'zuid', 'west', 'park', 'poort', 'europapark', 'haven', 'wijk');
		if (in_array(strtolower((string) end($parts)), $suffixes, true)) {
			array_pop($parts);
			return implode(' ', $parts);
		}
		return $name;
	}

	private static function normalize_search_text($value) {
		$value = strtolower(trim((string) $value));
		if (function_exists('remove_accents')) {
			$value = remove_accents($value);
		}
		$value = preg_replace('/[^a-z0-9]+/', ' ', $value);
		return trim((string) preg_replace('/\s+/', ' ', $value));
	}

	private static function train_badge($train_type) {
		$train_type = trim((string) $train_type);
		$map = array(
			'Intercity direct' => 'ICD',
			'Intercity' => 'IC',
			'Sprinter' => 'Spr',
			'Stoptrein' => 'Sto',
			'Sneltrein' => 'Snl',
		);
		return isset($map[$train_type]) ? $map[$train_type] : ($train_type !== '' ? mb_substr($train_type, 0, 3) : 'Trein');
	}

	private static function format_timestamp($timestamp) {
		return wp_date('H:i', $timestamp);
	}

	private static function format_service_seconds($seconds) {
		$seconds = (int) $seconds;
		$seconds = $seconds % DAY_IN_SECONDS;
		if ($seconds < 0) $seconds += DAY_IN_SECONDS;
		return sprintf('%02d:%02d', floor($seconds / HOUR_IN_SECONDS), floor(($seconds % HOUR_IN_SECONDS) / MINUTE_IN_SECONDS));
	}

	private static function duration_label($seconds) {
		$seconds = max(0, (int) $seconds);
		$hours = (int) floor($seconds / HOUR_IN_SECONDS);
		$minutes = (int) floor(($seconds % HOUR_IN_SECONDS) / MINUTE_IN_SECONDS);
		if ($hours > 0) {
			return $hours . 'u ' . sprintf('%02d', $minutes) . 'm';
		}
		return $minutes . 'm';
	}
	/* =========================================================================
	   FRONTEND RENDERING & SHORTCODE
	   ========================================================================= */

	public static function render_shortcode($atts) {
		$atts = shortcode_atts(
			array(
				'limit' => 3,
				'min_transfer' => 3,
				'max_transfers' => 4,
				'transfers' => '',
			),
			$atts,
			'ov_reisplanner'
		);

		if (!self::dependencies_available()) {
			return '<p>De reisplanner heeft eerst geimporteerde halte- en treindata nodig.</p>';
		}
		self::maybe_add_runtime_indexes();

		$from_val = isset($_GET['ovrp_from']) ? sanitize_text_field(wp_unslash($_GET['ovrp_from'])) : '';
		$to_val = isset($_GET['ovrp_to']) ? sanitize_text_field(wp_unslash($_GET['ovrp_to'])) : '';
		$when_val = isset($_GET['ovrp_when']) ? sanitize_text_field(wp_unslash($_GET['ovrp_when'])) : self::default_when_value();
		$from = self::parse_node_value($from_val);
		$to = self::parse_node_value($to_val);
		$page_size = max(1, min(10, (int) $atts['limit']));
		$page = isset($_GET['ovrp_page']) ? max(0, (int) $_GET['ovrp_page']) : 0;
		$request_limit = min(60, (($page + 1) * $page_size) + 1);
		$min_transfer_seconds = max(self::DEFAULT_MIN_TRANSFER_SECONDS, ((int) $atts['min_transfer']) * MINUTE_IN_SECONDS);
		$max_transfers = max(0, min(4, (int) $atts['max_transfers']));

		self::enqueue_frontend_style();

		$output = '<div class="ovrp-wrapper" data-min-transfer="' . esc_attr($atts['min_transfer']) . '" data-max-transfers="' . esc_attr($max_transfers) . '" data-limit="' . esc_attr($page_size) . '" data-plan-nonce="' . esc_attr(wp_create_nonce('ovrp_plan_nonce')) . '">';
		$output .= self::render_form($from_val, $to_val, $when_val);
		$output .= self::render_autocomplete_script();

		$output .= '<div class="ovrp-results-container">';
		if ($from && $to && self::node_key($from) === self::node_key($to)) {
			$output .= '<p>Kies twee verschillende haltes of stations.</p>';
		} elseif ($from && $to) {
			$transfer_map = self::merge_transfer_maps(
				self::build_auto_transfer_map(),
				self::parse_transfer_map((string) $atts['transfers'])
			);
			$after_timestamp = self::parse_when_timestamp($when_val);
			$search = self::route_search_service(
				$from,
				$to,
				$after_timestamp,
				$request_limit,
				$min_transfer_seconds,
				$max_transfers,
				$transfer_map
			);
			$output .= self::render_results($search['itineraries'], array(), $min_transfer_seconds, $page, $page_size);
		}
		$output .= '</div>';

		$output .= '</div>';
		return $output;
	}

	private static function render_form($from_value, $to_value, $when_value) {
		$action = esc_url(remove_query_arg(array('ovrp_from', 'ovrp_to', 'ovrp_when', 'ovrp_page')));
		$html = '<form class="ovrp-form" method="get" action="' . $action . '">';

		foreach ($_GET as $key => $value) {
			if (in_array($key, array('ovrp_from', 'ovrp_to', 'ovrp_when', 'ovrp_page'), true) || is_array($value)) {
				continue;
			}
			$html .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr(wp_unslash($value)) . '" />';
		}

		$html .= self::render_node_search('ovrp_from', 'Van', $from_value);
		$html .= '<button type="button" class="ovrp-swap-btn" title="Wissel van en naar" aria-label="Wissel van en naar">&#x21C5;</button>';
		$html .= self::render_node_search('ovrp_to', 'Naar', $to_value);
		$html .= '<div class="ovrp-when-wrap"><label>Vertrek vanaf<div class="ovrp-when-row"><input type="datetime-local" name="ovrp_when" value="' . esc_attr($when_value) . '" /><button type="button" class="ovrp-now-btn" title="Huidige tijd instellen">Nu</button></div></label></div>';
		$html .= '<button type="submit" class="ovrp-submit-btn">Plan reis</button>';
		$html .= '</form>';
		return $html;
	}

	private static function render_node_search($name, $label, $selected) {
		$selected_node = self::node_by_value_lazy($selected);
		$display_val = $selected_node ? $selected_node['name'] : '';
		$id = 'ovrp-search-' . sanitize_key($name);
		$suggestions_id = $id . '-suggestions';

		$html = '<div class="ovrp-search-field">';
		$html .= '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
		$html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($selected_node ? self::node_value($selected_node) : '') . '" data-ovrp-node-value />';
		$html .= '<input id="' . esc_attr($id) . '" type="search" value="' . esc_attr($display_val) . '" placeholder="Typ de eerste letters..." autocomplete="off" aria-autocomplete="list" aria-controls="' . esc_attr($suggestions_id) . '" aria-expanded="false" data-ovrp-node-search />';
		$html .= '<div id="' . esc_attr($suggestions_id) . '" class="ovrp-suggestions" role="listbox" data-ovrp-suggestions hidden></div>';
		$html .= '</div>';
		return $html;
	}

	private static function render_results(array $itineraries, array $nodes, $min_transfer_seconds, $page, $page_size) {
		if (empty($itineraries)) {
			return '<div class="ovrp-results"><p class="ovrp-no-results">Geen geplande reis gevonden voor dit tijdstip. Controleer de geselecteerde haltes of probeer een ander vertrekmoment.</p></div>';
		}

		$page = max(0, (int) $page);
		$page_size = max(1, (int) $page_size);
		$offset = $page * $page_size;
		$visible = array_slice($itineraries, $offset, $page_size);
		$has_prev = $page > 0;
		$has_next = count($itineraries) > ($offset + $page_size);

		if (empty($visible) && $page > 0) {
			return '<div class="ovrp-results">' . self::render_result_nav($page, $has_prev, false, $page_size) . '<p>Er zijn geen verdere geplande ritten gevonden.</p></div>';
		}

		$html = '<div class="ovrp-results">';
		$html .= '<p class="ovrp-note">Geplande opties ' . esc_html((string) ($offset + 1)) . '-' . esc_html((string) ($offset + count($visible))) . '.</p>';
		$html .= self::render_result_nav($page, $has_prev, $has_next, $page_size);

		foreach ($visible as $itinerary) {
			$first = $itinerary['legs'][0];
			$last = end($itinerary['legs']);
			$first_dep = self::leg_departure_timestamp($first);
			$last_arr = self::leg_arrival_timestamp($last);

			$service_modes = array();
			foreach ($itinerary['legs'] as $leg) {
				$service_modes[self::leg_mode_code($leg)] = true;
			}
			$badge_text = implode('+', array_keys($service_modes));
			$realtime_summary = self::itinerary_realtime_summary($itinerary);

			$html .= '<article class="ovrp-card" role="button" tabindex="0" aria-label="Toon alle tussenhaltes van deze reis">';
			$html .= '<div class="ovrp-card-head">';
			$html .= self::render_badge($first, 'ovrp-mobile-badge', $badge_text);
			$html .= '<span class="ovrp-card-trip">' . esc_html(self::format_timestamp($first_dep) . ' - ' . self::format_timestamp($last_arr)) . ' van ' . esc_html(self::node_label($first['from_node'], $nodes)) . ' naar ' . esc_html(self::node_label($last['to_node'], $nodes)) . '</span>';
			$html .= '<span class="ovrp-card-action">Alle haltes</span>';
			$html .= '</div>';

			$transfers_count = count($itinerary['legs']) - 1;
			$html .= '<div class="ovrp-card-meta">' . esc_html(self::duration_label($last_arr - $first_dep)) . ' / ' . esc_html((string) $transfers_count) . ' overstap(pen)';
			if (!empty($realtime_summary['label'])) {
				$html .= ' · <span class="ovrp-rt-badge">' . esc_html($realtime_summary['label']) . '</span>';
			}
			$html .= '</div>';

			$html .= '<div class="ovrp-mobile-card-stops">';
			foreach ($itinerary['legs'] as $index => $leg) {
				if ($index > 0) {
					$prev = $itinerary['legs'][$index - 1];
					$transfer_dur = self::leg_departure_timestamp($leg) - self::leg_arrival_timestamp($prev);
					$html .= '<div class="ovrp-transfer">Overstap: ' . esc_html(self::duration_label($transfer_dur)) . '</div>';
				}
				$html .= '<div class="ovrp-mobile-stop-row">';
				$html .= '<span>' . self::render_badge($leg, 'ovrp-badge', self::leg_mode_label($leg) . ' ' . $leg['line']) . ' ' . esc_html(self::node_label($leg['from_node'], $nodes)) . ' naar ' . esc_html(self::node_label($leg['to_node'], $nodes)) . '</span>';
				$html .= '<strong>' . esc_html(self::format_timestamp(self::leg_departure_timestamp($leg)) . '-' . self::format_timestamp(self::leg_arrival_timestamp($leg))) . '</strong>';
				if ($leg['line_name'] !== '') {
					$html .= '<small>' . esc_html($leg['line_name']) . '</small>';
				}
				$amenity_html = self::render_amenity_icons($leg);
				if ($amenity_html !== '') {
					$html .= '<div class="ovrp-amenities">' . $amenity_html . '</div>';
				}
				if (!empty($leg['notice'])) {
					$html .= '<div class="ovrp-leg-notice">⚠️ ' . esc_html($leg['notice']) . '</div>';
				}
				$html .= '</div>';
			}
			$html .= '</div>';

			$html .= self::render_itinerary_detail($itinerary, $nodes);
			$html .= '</article>';
		}

		$html .= self::render_result_nav($page, $has_prev, $has_next, $page_size);
		$html .= '</div>';
		return $html;
	}

	private static function render_result_nav($page, $has_previous, $has_next, $page_size) {
		if (!$has_previous && !$has_next) {
			return '';
		}
		$html = '<nav class="ovrp-result-nav" aria-label="Reisopties">';
		if ($has_previous) {
			$html .= '<a href="' . esc_url(self::page_url(max(0, (int) $page - 1))) . '" data-page="' . esc_attr(max(0, (int) $page - 1)) . '">&larr; Vorige ' . esc_html((string) $page_size) . ' ritten</a>';
		} else {
			$html .= '<span></span>';
		}
		if ($has_next) {
			$html .= '<a href="' . esc_url(self::page_url((int) $page + 1)) . '" data-page="' . esc_attr((int) $page + 1) . '">Volgende ' . esc_html((string) $page_size) . ' ritten &rarr;</a>';
		}
		$html .= '</nav>';
		return $html;
	}

	private static function page_url($page) {
		return add_query_arg('ovrp_page', (int) $page);
	}

	private static function render_badge(array $leg, $class_name, $label) {
		$background = isset($leg['colour']) ? self::sanitize_hex_colour((string) $leg['colour']) : '';
		$text = isset($leg['text_colour']) ? self::sanitize_hex_colour((string) $leg['text_colour']) : '';
		$style = '';
		if ($background !== '') {
			if ($text === '') {
				$text = self::contrast_text_colour($background);
			}
			$style = ' style="background-color:' . esc_attr($background) . ';color:' . esc_attr($text) . ';"';
		}
		return '<span class="' . esc_attr($class_name) . '"' . $style . '>' . esc_html($label) . '</span>';
	}

	private static function leg_mode_label(array $leg) {
		if ($leg['mode'] === 'train') {
			return 'Trein';
		}
		$service_mode = isset($leg['service_mode']) ? strtolower((string) $leg['service_mode']) : 'bus';
		if (in_array($service_mode, array('water', 'ferry', 'boat'), true)) return 'Veer';
		if (in_array($service_mode, array('tram', 'streetcar'), true)) return 'Tram';
		if (in_array($service_mode, array('metro', 'subway'), true)) return 'Metro';
		return 'Buslijn';
	}

	private static function leg_mode_code(array $leg) {
		$label = self::leg_mode_label($leg);
		$codes = array('Trein' => 'T', 'Veer' => 'V', 'Tram' => 'Tr', 'Metro' => 'M', 'Buslijn' => 'B');
		return isset($codes[$label]) ? $codes[$label] : 'OV';
	}

	private static function render_itinerary_detail(array $itinerary, array $nodes) {
		$payload = array();
		foreach ($itinerary['legs'] as $leg) {
			$item = array(
				'mode' => $leg['mode'],
				'journey_ref' => $leg['journey_ref'],
				'from' => self::node_value($leg['from_node']),
				'to' => self::node_value($leg['to_node']),
				'line' => $leg['line'],
				'service_mode' => isset($leg['service_mode']) ? $leg['service_mode'] : 'bus',
				'from_order' => $leg['from_order'],
				'to_order' => $leg['to_order'],
				'departure_timestamp' => self::leg_departure_timestamp($leg),
				'arrival_timestamp' => self::leg_arrival_timestamp($leg),
				'attributes' => isset($leg['attributes']) ? $leg['attributes'] : '',
				'notice' => isset($leg['notice']) ? $leg['notice'] : '',
			);
			if ($leg['mode'] === 'bus') {
				$item['pattern_ref'] = isset($leg['service_journey_pattern_ref']) ? $leg['service_journey_pattern_ref'] : '';
				$item['time_ref'] = isset($leg['time_demand_type_ref']) ? $leg['time_demand_type_ref'] : '';
				$item['base_departure_seconds'] = isset($leg['base_departure_seconds']) ? $leg['base_departure_seconds'] : 0;
			}
			$payload[] = $item;
		}
		$encoded = base64_encode((string) wp_json_encode($payload));
		return '<div class="ovrp-mobile-detail" data-itinerary="' . esc_attr($encoded) . '" data-nonce="' . esc_attr(wp_create_nonce('ovrp_route_details')) . '" hidden></div>';
	}

	private static function render_itinerary_detail_content(array $itinerary, array $nodes) {
		$html = '<div class="ovrp-mobile-detail-title">Volledige reis</div>';
		foreach ($itinerary['legs'] as $index => $leg) {
			if ($index > 0) {
				$prev = $itinerary['legs'][$index - 1];
				$transfer_dur = self::leg_departure_timestamp($leg) - self::leg_arrival_timestamp($prev);
				$html .= '<div class="ovrp-mobile-detail-row ovrp-mobile-detail-transfer"><span>Overstap</span><strong>' . esc_html(self::duration_label($transfer_dur)) . '</strong></div>';
			}
			$html .= '<div class="ovrp-mobile-detail-title">' . esc_html(self::leg_mode_label($leg) . ' ' . $leg['line']) . ': ' . esc_html(self::node_label($leg['from_node'], $nodes)) . ' naar ' . esc_html(self::node_label($leg['to_node'], $nodes)) . '</div>';
			$amenities = self::render_amenity_icons($leg);
			if ($amenities !== '') {
				$html .= '<div class="ovrp-amenities ovrp-detail-amenities">' . $amenities . '</div>';
			}
			if (!empty($leg['notice'])) {
				$html .= '<div class="ovrp-mobile-detail-notice">⚠️ ' . esc_html($leg['notice']) . '</div>';
			}
			$rows = self::get_leg_detail_rows($leg);
			foreach ($rows as $row) {
				$html .= '<div class="ovrp-mobile-detail-row">';
				$html .= '<span>' . esc_html($row['name']);
				if (!empty($row['platform'])) {
					$html .= '<small>' . esc_html($row['platform']) . '</small>';
				}
				$html .= '</span>';
				$html .= '<strong>' . esc_html($row['time']) . '</strong>';
				$html .= '</div>';
			}
		}
		return $html;
	}

	private static function render_amenity_icons(array $leg) {
		if ($leg['mode'] !== 'train' || empty($leg['attributes'])) {
			return '';
		}

		$raw = (string) $leg['attributes'];
		$codes = preg_split('/[\s,]+/', strtoupper($raw), -1, PREG_SPLIT_NO_EMPTY);
		if (empty($codes)) {
			return '';
		}

		$amenity_map = array(
			'ROL'  => array('title' => 'Rolstoel toegankelijk', 'svg' => '<path d="M12 2a2 2 0 100 4 2 2 0 000-4zm-1 6h2v5h3v2h-4a1 1 0 01-1-1V8zm-1 3a4 4 0 104 4h-2a2 2 0 11-2-2v-2z"/>'),
			'WIFI' => array('title' => 'WiFi in de trein', 'svg' => '<path d="M12 18a1.5 1.5 0 100 3 1.5 1.5 0 000-3zm-4.95-3.54a7 7 0 019.9 0l1.41-1.42a9 9 0 00-12.72 0l1.41 1.42zm-2.83-2.82a11 11 0 0115.56 0l1.41-1.42a13 13 0 00-18.38 0l1.41 1.42z"/>'),
			'WC'   => array('title' => 'Toilet aanwezig', 'svg' => '<path d="M7 3h2v5H7V3zm8 0h2v5h-2V3zm-9 7h12v2a6 6 0 01-12 0v-2zm2 8h8v3H8v-3z"/>'),
			'FTS'  => array('title' => 'Fiets meenemen toegestaan', 'svg' => '<path d="M5 14a4 4 0 100 8 4 4 0 000-8zm0 6a2 2 0 110-4 2 2 0 010 4zm14-6a4 4 0 100 8 4 4 0 000-8zm0 6a2 2 0 110-4 2 2 0 010 4zM12 9a2 2 0 100-4 2 2 0 000 4zm-1 2h2l2 4h-2l-1-2h-2l-1 2H7l4-4z"/>'),
			'STIL' => array('title' => 'Stiltezone', 'svg' => '<path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-2h2v2zm0-4h-2V7h2v6z"/>'),
		);

		$rendered = array();
		foreach ($codes as $code) {
			if (isset($amenity_map[$code]) && !isset($rendered[$code])) {
				$info = $amenity_map[$code];
				$rendered[$code] = '<span class="ovrp-amenity" data-title="' . esc_attr($info['title']) . '"><svg viewBox="0 0 24 24" fill="currentColor">' . $info['svg'] . '</svg></span>';
			}
		}

		return implode('', $rendered);
	}

	private static function itinerary_realtime_summary(array $itinerary) {
		$max_delay = 0;
		$cancelled = false;
		foreach ($itinerary['legs'] as $leg) {
			if (!empty($leg['realtime_is_cancelled'])) {
				$cancelled = true;
			}
			if (isset($leg['realtime_delay_seconds']) && $leg['realtime_delay_seconds'] > $max_delay) {
				$max_delay = $leg['realtime_delay_seconds'];
			}
		}

		$label = '';
		if ($cancelled) {
			$label = 'Rit vervallen';
		} elseif ($max_delay >= 60) {
			$label = '+ ' . self::duration_label($max_delay);
		}
		return array('label' => $label, 'delay_seconds' => $max_delay, 'cancelled' => $cancelled);
	}

	private static function render_autocomplete_script() {
		$bus_info = get_option('ovhi_import_info', array());
		$train_info = get_option('ovtd_import_info', array());
		$bus_rev = is_array($bus_info) && isset($bus_info['imported_at']) ? (string) $bus_info['imported_at'] : '';
		$train_rev = is_array($train_info) && isset($train_info['imported_at']) ? (string) $train_info['imported_at'] : '';
		$index_version = md5(self::VERSION . '|' . self::ROUTING_VERSION . '|' . $bus_rev . '|' . $train_rev);

		return '<script>
(function(){
	var nodeIndex = [];
	var nodeIndexReady = false;
	var nodeIndexStorageKey = "ovrp-node-index-' . esc_js($index_version) . '";
	var ajaxUrl = "' . esc_url(admin_url('admin-ajax.php')) . '";

	try {
		var stored = localStorage.getItem(nodeIndexStorageKey);
		if(stored){
			var parsed = JSON.parse(stored);
			if(Array.isArray(parsed)){
				nodeIndex = parsed;
				nodeIndexReady = true;
			}
		}
	} catch(e) {}

	function normalize(val){
		return (val || "").toString().toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[^a-z0-9]+/g, " ").trim();
	}

	var nodeIndexPromise = nodeIndexReady ? Promise.resolve(nodeIndex) : fetch(ajaxUrl + "?action=ovrp_node_index", { credentials: "same-origin" })
		.then(function(r){ return r.json(); })
		.then(function(json){
			if(json && json.success && Array.isArray(json.data.nodes)){
				nodeIndex = json.data.nodes;
				nodeIndexReady = true;
				try { localStorage.setItem(nodeIndexStorageKey, JSON.stringify(nodeIndex)); } catch(e) {}
			}
			return nodeIndex;
		});

	function clearSuggestions(box, state){
		box.innerHTML = "";
		box.hidden = true;
		if(state){ state.activeIndex = -1; state.matches = []; }
	}

	document.querySelectorAll(".ovrp-search-field").forEach(function(field){
		var input = field.querySelector("[data-ovrp-node-search]");
		var hidden = field.querySelector("[data-ovrp-node-value]");
		var box = field.querySelector("[data-ovrp-suggestions]");
		var state = { matches: [], activeIndex: -1, searchToken: 0, fallbackTimer: null };

		function selectNode(node){
			if(!node) return;
			input.value = node[1];
			hidden.value = node[0];
			input.dispatchEvent(new Event("change", {bubbles:true}));
			hidden.dispatchEvent(new Event("change", {bubbles:true}));
			clearSuggestions(box, state);
			input.setAttribute("aria-expanded", "false");
		}

		function renderMatches(){
			if(!state.matches.length){ clearSuggestions(box, state); input.setAttribute("aria-expanded", "false"); return; }
			box.innerHTML = state.matches.map(function(node, idx){
				var activeClass = idx === state.activeIndex ? " class=\"is-active\" aria-selected=\"true\"" : "";
				return "<button type=\"button\" role=\"option\" data-index=\"" + idx + "\"" + activeClass + "><strong>" + escapeHtml(node[1]) + "</strong><span>" + escapeHtml(node[2] + (node[3] ? " | " + node[3] : "")) + "</span></button>";
			}).join("");
			box.hidden = false;
			input.setAttribute("aria-expanded", "true");
		}

		function findMatches(){
			if(!nodeIndexReady) return [];
			var q = normalize(input.value);
			if(!q) return [];
			return nodeIndex.filter(function(node){
				var name = node[4] || "";
				var searchable = node[5] || "";
				return name.indexOf(q) === 0 || searchable.indexOf(q) !== -1;
			}).slice(0, 8);
		}

		function updateHighlight(){
			box.querySelectorAll("button").forEach(function(btn, idx){
				if(idx === state.activeIndex){
					btn.classList.add("is-active");
					btn.setAttribute("aria-selected", "true");
					btn.scrollIntoView({ block: "nearest" });
				} else {
					btn.classList.remove("is-active");
					btn.removeAttribute("aria-selected");
				}
			});
		}

		input.addEventListener("input", function(){
			hidden.value = "";
			var q = input.value.trim();
			if(q.length < 1){ clearSuggestions(box, state); input.setAttribute("aria-expanded", "false"); return; }
			state.searchToken++;
			var currentToken = state.searchToken;

			if(!nodeIndexReady){
				clearTimeout(state.fallbackTimer);
				state.fallbackTimer = setTimeout(function(){
					fetch(ajaxUrl + "?action=ovrp_autocomplete&q=" + encodeURIComponent(q), { credentials: "same-origin" })
						.then(function(r){ return r.json(); })
						.then(function(json){
							if(currentToken !== state.searchToken || !json || !json.success) return;
							state.matches = json.data;
							state.activeIndex = -1;
							renderMatches();
						});
				}, 60);
				return;
			}
			state.matches = findMatches();
			state.activeIndex = -1;
			renderMatches();
		});

		input.addEventListener("keydown", function(e){
			var buttons = box.querySelectorAll("button");
			if(box.hidden || !buttons.length) return;
			if(e.key === "ArrowDown"){
				e.preventDefault();
				state.activeIndex = (state.activeIndex + 1) % buttons.length;
				updateHighlight();
			} else if(e.key === "ArrowUp"){
				e.preventDefault();
				state.activeIndex = (state.activeIndex - 1 + buttons.length) % buttons.length;
				updateHighlight();
			} else if(e.key === "Enter"){
				if(state.activeIndex >= 0 && state.activeIndex < buttons.length){
					e.preventDefault();
					selectNode(state.matches[state.activeIndex]);
				}
			} else if(e.key === "Escape"){
				e.preventDefault();
				clearSuggestions(box, state);
				input.setAttribute("aria-expanded", "false");
			}
		});

		box.addEventListener("click", function(e){
			var btn = e.target.closest("button[data-index]");
			if(btn){
				e.preventDefault();
				selectNode(state.matches[parseInt(btn.getAttribute("data-index"), 10)]);
			}
		});

		input.addEventListener("blur", function(){
			setTimeout(function(){ clearSuggestions(box, state); input.setAttribute("aria-expanded", "false"); }, 150);
		});
	});

	document.querySelectorAll(".ovrp-swap-btn").forEach(function(btn){
		btn.addEventListener("click", function(){
			var form = btn.closest("form");
			if(!form) return;
			var fromSearch = form.querySelector("#ovrp-search-ovrp_from");
			var fromHidden = form.querySelector("[name=\"ovrp_from\"]");
			var toSearch = form.querySelector("#ovrp-search-ovrp_to");
			var toHidden = form.querySelector("[name=\"ovrp_to\"]");
			if(fromSearch && toSearch && fromHidden && toHidden){
				var tmpText = fromSearch.value;
				var tmpVal = fromHidden.value;
				fromSearch.value = toSearch.value;
				fromHidden.value = toHidden.value;
				toSearch.value = tmpText;
				toHidden.value = tmpVal;
			}
		});
	});

	function getLocalNowString(){
		var d = new Date();
		var pad = function(n){ return (n < 10 ? "0" : "") + n; };
		return d.getFullYear() + "-" + pad(d.getMonth() + 1) + "-" + pad(d.getDate()) + "T" + pad(d.getHours()) + ":" + pad(d.getMinutes());
	}

	document.querySelectorAll(".ovrp-now-btn").forEach(function(btn){
		btn.addEventListener("click", function(e){
			e.preventDefault();
			var form = btn.closest("form");
			if(!form) return;
			var whenInput = form.querySelector("[name=\"ovrp_when\"]");
			if(whenInput){
				whenInput.value = getLocalNowString();
			}
			var fromHidden = form.querySelector("[name=\"ovrp_from\"]");
			var toHidden = form.querySelector("[name=\"ovrp_to\"]");
			if(fromHidden && fromHidden.value && toHidden && toHidden.value){
				if(form.requestSubmit){
					form.requestSubmit();
				} else {
					form.dispatchEvent(new Event("submit", {cancelable:true}));
				}
			}
		});
	});

	document.querySelectorAll(".ovrp-form input[name=\"ovrp_when\"]").forEach(function(inp){
		if(!inp.value){
			inp.value = getLocalNowString();
		}
	});

	document.querySelectorAll(".ovrp-form").forEach(function(form){
		form.addEventListener("submit", function(e){
			var wrapper = form.closest(".ovrp-wrapper");
			var fromHidden = form.querySelector("[name=\"ovrp_from\"]");
			var toHidden = form.querySelector("[name=\"ovrp_to\"]");
			var whenInput = form.querySelector("[name=\"ovrp_when\"]");
			var fromSearch = form.querySelector("#ovrp-search-ovrp_from");
			var toSearch = form.querySelector("#ovrp-search-ovrp_to");

			if(!fromHidden.value && fromSearch && fromSearch.value.trim()){
				var qFrom = normalize(fromSearch.value);
				var matchFrom = nodeIndex.find(function(n){ return normalize(n[1]) === qFrom; });
				if(matchFrom){ fromHidden.value = matchFrom[0]; }
			}
			if(!toHidden.value && toSearch && toSearch.value.trim()){
				var qTo = normalize(toSearch.value);
				var matchTo = nodeIndex.find(function(n){ return normalize(n[1]) === qTo; });
				if(matchTo){ toHidden.value = matchTo[0]; }
			}

			if(!fromHidden.value || !toHidden.value){
				return;
			}

			e.preventDefault();
			var resultsContainer = wrapper ? wrapper.querySelector(".ovrp-results-container") : null;
			if(resultsContainer){
				resultsContainer.innerHTML = "<div class=\"ovrp-loading\"><div class=\"ovrp-spinner\"></div><span>Reisopties berekenen...</span></div>";
			}

			var body = new FormData();
			body.append("action", "ovrp_plan");
			body.append("nonce", wrapper ? wrapper.getAttribute("data-plan-nonce") || "" : "");
			body.append("from", fromHidden.value);
			body.append("to", toHidden.value);
			body.append("when", whenInput ? whenInput.value : "");
			body.append("limit", wrapper ? wrapper.getAttribute("data-limit") || "3" : "3");
			body.append("min_transfer", wrapper ? wrapper.getAttribute("data-min-transfer") || "3" : "3");
			body.append("max_transfers", wrapper ? wrapper.getAttribute("data-max-transfers") || "4" : "4");

			var newUrl = form.action + (form.action.indexOf("?") === -1 ? "?" : "&") + "ovrp_from=" + encodeURIComponent(fromHidden.value) + "&ovrp_to=" + encodeURIComponent(toHidden.value) + "&ovrp_when=" + encodeURIComponent(whenInput ? whenInput.value : "");
			try { window.history.pushState(null, "", newUrl); } catch(err) {}

			fetch(ajaxUrl, { method: "POST", credentials: "same-origin", body: body })
				.then(function(r){ return r.json(); })
				.then(function(json){
					if(resultsContainer){
						if(json && json.success && json.data && json.data.html){
							resultsContainer.innerHTML = json.data.html;
							initCards();
							bindPagination(wrapper);
						} else {
							resultsContainer.innerHTML = "<p class=\"ovrp-no-results\">" + escapeHtml(json && json.data && json.data.message ? json.data.message : "Geen geplande reis gevonden.") + "</p>";
						}
					}
				})
				.catch(function(){
					if(resultsContainer){
						resultsContainer.innerHTML = "<p class=\"ovrp-no-results\">Het opvragen van reisopties is mislukt of duurde te lang. Probeer het later opnieuw.</p>";
					}
				});
		});
	});

	function bindPagination(wrapper){
		if(!wrapper) return;
		wrapper.querySelectorAll(".ovrp-result-nav a[data-page]").forEach(function(link){
			link.addEventListener("click", function(e){
				e.preventDefault();
				var page = link.getAttribute("data-page");
				var form = wrapper.querySelector(".ovrp-form");
				if(!form) return;
				var fromHidden = form.querySelector("[name=\"ovrp_from\"]");
				var toHidden = form.querySelector("[name=\"ovrp_to\"]");
				var whenInput = form.querySelector("[name=\"ovrp_when\"]");
				var resultsContainer = wrapper.querySelector(".ovrp-results-container");

				if(resultsContainer){
					resultsContainer.innerHTML = "<div class=\"ovrp-loading\"><div class=\"ovrp-spinner\"></div><span>Volgende ritten ophalen...</span></div>";
				}

				var body = new FormData();
				body.append("action", "ovrp_plan");
				body.append("nonce", wrapper.getAttribute("data-plan-nonce") || "");
				body.append("from", fromHidden.value);
				body.append("to", toHidden.value);
				body.append("when", whenInput ? whenInput.value : "");
				body.append("limit", wrapper.getAttribute("data-limit") || "3");
				body.append("page", page);

				var pagedUrl = form.action + (form.action.indexOf("?") === -1 ? "?" : "&") + "ovrp_from=" + encodeURIComponent(fromHidden.value) + "&ovrp_to=" + encodeURIComponent(toHidden.value) + "&ovrp_when=" + encodeURIComponent(whenInput ? whenInput.value : "") + "&ovrp_page=" + encodeURIComponent(page);
				try { window.history.pushState(null, "", pagedUrl); } catch(err) {}

				fetch(ajaxUrl, { method: "POST", credentials: "same-origin", body: body })
					.then(function(r){ return r.json(); })
					.then(function(json){
						if(resultsContainer && json && json.success && json.data && json.data.html){
							resultsContainer.innerHTML = json.data.html;
							initCards();
							bindPagination(wrapper);
						}
					});
			});
		});
	}

	var modal;
	function getModal(){
		if(modal) return modal;
		modal = document.createElement("div");
		modal.className = "ovrp-modal";
		modal.innerHTML = "<div class=\"ovrp-modal-panel\" role=\"dialog\" aria-modal=\"true\" aria-label=\"Volledige reis\"><div class=\"ovrp-modal-head\"><div class=\"ovrp-modal-title\">Volledige reis</div><button type=\"button\" class=\"ovrp-modal-close\" aria-label=\"Sluit venster\">&times;</button></div><div class=\"ovrp-modal-content\"></div></div>";
		document.body.appendChild(modal);
		modal.querySelector(".ovrp-modal-close").addEventListener("click", closeModal);
		modal.addEventListener("click", function(e){ if(e.target === modal) closeModal(); });
		return modal;
	}
	function closeModal(){
		if(modal) modal.classList.remove("is-open");
	}

	function initCards(){
		document.querySelectorAll(".ovrp-card").forEach(function(card){
			if(card.dataset.ovrpDetailReady === "1") return;
			card.dataset.ovrpDetailReady = "1";
			card.addEventListener("click", function(){
				var detail = card.querySelector(".ovrp-mobile-detail");
				if(!detail) return;
				var activeModal = getModal();
				var content = activeModal.querySelector(".ovrp-modal-content");
				activeModal.classList.add("is-open");
				activeModal.querySelector(".ovrp-modal-close").focus();

				if(detail.dataset.ovrpLoaded === "1"){
					content.innerHTML = detail.innerHTML;
					return;
				}
				content.textContent = "Halteoverzicht laden...";
				var body = new FormData();
				body.append("action", "ovrp_route_details");
				body.append("nonce", detail.getAttribute("data-nonce") || "");
				body.append("itinerary", detail.getAttribute("data-itinerary") || "");

				fetch(ajaxUrl, { method: "POST", credentials: "same-origin", body: body })
					.then(function(r){ return r.json(); })
					.then(function(json){
						if(json && json.success && json.data && typeof json.data.html === "string"){
							detail.innerHTML = json.data.html;
							detail.dataset.ovrpLoaded = "1";
							content.innerHTML = detail.innerHTML;
						} else {
							content.textContent = "Halteoverzicht kon niet worden geladen.";
						}
					})
					.catch(function(err){ content.textContent = "Halteoverzicht kon niet worden geladen."; });
			});
			card.addEventListener("keydown", function(e){
				if(e.key === "Enter" || e.key === " "){
					e.preventDefault();
					card.click();
				}
			});
		});
	}

	initCards();
	bindPagination(document.querySelector(".ovrp-wrapper"));
	document.addEventListener("DOMContentLoaded", function(){
		initCards();
		bindPagination(document.querySelector(".ovrp-wrapper"));
	});
	document.addEventListener("keydown", function(e){ if(e.key === "Escape") closeModal(); });

	function escapeHtml(val){
		return (val || "").replace(/[&<>"]/g, function(c){
			var map = {"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;"}; map[String.fromCharCode(39)] = "&#039;"; return map[c];
		});
	}
})();
</script>';
	}

	private static function enqueue_frontend_style() {
		wp_register_style(self::FRONTEND_STYLE, false, array(), self::VERSION);
		wp_enqueue_style(self::FRONTEND_STYLE);
		wp_add_inline_style(
			self::FRONTEND_STYLE,
			'.ovrp-wrapper{max-width:100%;color:#861121;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
			.ovrp-form{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin:0 0 22px}
			.ovrp-form label,.ovrp-search-field{display:flex;flex-direction:column;gap:5px;font-weight:700;font-size:14px}
			.ovrp-search-field{position:relative}
			.ovrp-form select,.ovrp-form input{min-width:240px;max-width:100%;padding:10px 12px;border:1px solid rgba(134,17,33,.24);border-radius:10px;background:#fff;color:#471018;font-size:14px;box-sizing:border-box}
			.ovrp-when-row{display:flex;gap:6px;align-items:center}
			.ovrp-when-row input{flex:1;min-width:180px}
			.ovrp-now-btn{padding:10px 14px;border:1px solid rgba(134,17,33,.24);border-radius:10px;background:#fff;color:#861121;font-weight:700;font-size:13px;cursor:pointer;min-height:42px;box-sizing:border-box;transition:all .15s ease}
			.ovrp-now-btn:hover{background:rgba(134,17,33,.08);border-color:#861121}
			.ovrp-form select:focus,.ovrp-form input:focus{border-color:#861121;outline:2px solid rgba(134,17,33,.2)}
			.ovrp-swap-btn{width:40px;height:40px;border-radius:50%;border:1px solid rgba(134,17,33,.25);background:#fff;color:#861121;font-size:18px;line-height:1;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;margin-bottom:2px;transition:all .15s ease}
			.ovrp-swap-btn:hover{background:rgba(134,17,33,.08);transform:rotate(180deg)}
			.ovrp-submit-btn{padding:10px 22px;border:0;border-radius:999px;background:#861121;color:#fff;font-weight:700;font-size:14px;cursor:pointer;min-height:42px;box-shadow:0 4px 12px rgba(134,17,33,.25);transition:background .15s ease}
			.ovrp-submit-btn:hover{background:#6e0d1a}
			.ovrp-suggestions{position:absolute;z-index:100;left:0;right:0;top:100%;margin-top:5px;border:1px solid rgba(134,17,33,.18);border-radius:12px;background:#fff;box-shadow:0 12px 30px rgba(40,10,15,.16);overflow:hidden}
			.ovrp-suggestions button{display:block;width:100%;padding:10px 12px;border:0;border-bottom:1px solid rgba(134,17,33,.08);border-radius:0;background:#fff;color:#471018;text-align:left;cursor:pointer;box-sizing:border-box}
			.ovrp-suggestions button.is-active,.ovrp-suggestions button:hover,.ovrp-suggestions button:focus{background:rgba(134,17,33,.08);outline:none}
			.ovrp-suggestions strong{display:block;font-size:14px}
			.ovrp-suggestions span{display:block;margin-top:2px;font-size:12px;opacity:.75}
			.ovrp-note{font-size:13px;opacity:.78;margin-bottom:10px}
			.ovrp-result-nav{display:flex;justify-content:space-between;gap:12px;align-items:center;margin:12px 0 16px}
			.ovrp-result-nav a{display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:8px 16px;border-radius:999px;background:rgba(134,17,33,.09);color:#861121;text-decoration:none;font-weight:700;font-size:13px;transition:background .15s ease}
			.ovrp-result-nav a:hover{background:rgba(134,17,33,.16)}
			.ovrp-card{border:1px solid rgba(134,17,33,.15);border-radius:14px;background:#fff;box-shadow:0 4px 16px rgba(0,0,0,.06);padding:14px 16px;margin:0 0 14px;cursor:pointer;transition:transform .15s ease,box-shadow .15s ease}
			.ovrp-card:hover{transform:translateY(-2px);box-shadow:0 6px 20px rgba(0,0,0,.1)}
			.ovrp-card:focus{outline:2px solid rgba(134,17,33,.4);outline-offset:2px}
			.ovrp-card-head{display:flex;align-items:center;gap:10px;margin:0 0 8px;font-size:15px;color:#861121;font-weight:700}
			.ovrp-card-trip{flex:1 1 auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
			.ovrp-card-action{margin-left:auto;font-size:12px;line-height:1;color:#861121;opacity:.75;text-decoration:underline}
			.ovrp-card-meta{font-size:13px;line-height:1.35;color:#861121;opacity:.8;margin:0 0 8px}
			.ovrp-rt-badge{font-weight:700;color:#c2410c}
			.ovrp-mobile-badge{width:32px;height:32px;min-width:32px;border-radius:50%;background:#861121;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:11px;line-height:1;font-weight:700}
			.ovrp-mobile-card-stops{border-top:1px solid rgba(134,17,33,.1);padding-top:8px}
			.ovrp-mobile-stop-row{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;border-top:1px solid rgba(134,17,33,.08);padding:8px 0;font-size:13px;line-height:1.3;color:#861121}
			.ovrp-mobile-stop-row:first-child{border-top:0}
			.ovrp-mobile-stop-row strong{font-weight:700;font-size:13px;white-space:nowrap}
			.ovrp-mobile-stop-row small{display:block;margin-top:2px;opacity:.75}
			.ovrp-leg-notice{font-size:12px;opacity:.9;color:#b45309;margin-top:4px;padding-left:34px;white-space:normal}
			.ovrp-transfer{border-top:1px solid rgba(134,17,33,.08);padding:6px 0;font-size:12px;font-weight:600;opacity:.8;color:#5c101c}
			.ovrp-badge{display:inline-flex;align-items:center;min-height:24px;padding:2px 10px;border-radius:999px;background:rgba(134,17,33,.09);font-weight:700;font-size:12px}
			.ovrp-loading{display:flex;align-items:center;gap:12px;padding:24px 0;font-size:14px;font-weight:600}
			.ovrp-spinner{width:22px;height:22px;border:3px solid rgba(134,17,33,.2);border-top-color:#861121;border-radius:50%;animation:ovrp-spin .7s linear infinite}
			@keyframes ovrp-spin{to{transform:rotate(360deg)}}
			.ovrp-no-results{padding:16px 0;font-size:14px;color:#861121}
			.ovrp-mobile-detail{display:none}
			.ovrp-modal{position:fixed;inset:0;z-index:99999;display:none;align-items:flex-end;justify-content:center;background:rgba(20,12,14,.55);padding:18px;box-sizing:border-box}
			.ovrp-modal.is-open{display:flex}
			.ovrp-modal-panel{width:100%;max-width:540px;max-height:85vh;overflow:auto;background:#fff;border-radius:18px;box-shadow:0 18px 60px rgba(0,0,0,.3);padding:18px;color:#861121;box-sizing:border-box}
			.ovrp-modal-head{display:flex;align-items:center;gap:12px;margin:0 0 12px}
			.ovrp-modal-title{font-weight:700;font-size:17px;line-height:1.25;color:#861121;margin-right:auto}
			.ovrp-modal-close{width:36px;height:36px;border:0;border-radius:50%;background:#861121;color:#fff;font-size:20px;line-height:1;display:inline-flex;align-items:center;justify-content:center;cursor:pointer}
			.ovrp-mobile-detail-title{font-weight:700;font-size:15px;line-height:1.3;color:#861121;margin:12px 0 8px}
			.ovrp-mobile-detail-title:first-child{margin-top:0}
			.ovrp-mobile-detail-notice{font-size:12px;opacity:.9;color:#b45309;margin:4px 0 10px;padding:6px 10px;background:rgba(180,83,9,.08);border-radius:6px;border-left:3px solid #b45309}
			.ovrp-mobile-detail-row{display:flex;justify-content:space-between;gap:14px;border-top:1px solid rgba(134,17,33,.1);padding:8px 0;font-size:13px;line-height:1.25;color:#861121}
			.ovrp-mobile-detail-row strong{font-weight:700;white-space:nowrap}
			.ovrp-mobile-detail-row small{display:block;margin-top:2px;font-size:12px;opacity:.75}
			.ovrp-mobile-detail-transfer{background:rgba(134,17,33,.05);padding-left:8px;padding-right:8px;border-radius:6px}
			.ovrp-amenities{display:inline-flex;flex-wrap:wrap;gap:6px;margin-top:6px}
			.ovrp-amenity{position:relative;display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;min-width:24px;border-radius:50%;background:#861121;padding:5px;box-sizing:border-box;cursor:help;transition:all .2s ease}
			.ovrp-amenity:hover{transform:translateY(-2px);box-shadow:0 4px 10px rgba(134,17,33,.3)}
			.ovrp-amenity svg{display:block;width:100%;height:100%}
			.ovrp-detail-amenities{margin-bottom:10px}
			.ovrp-detail-amenities .ovrp-amenity{width:28px;height:28px;min-width:28px;padding:6px}
			.ovrp-amenity::after{content:attr(data-title);position:absolute;bottom:125%;left:50%;transform:translateX(-50%) scale(.85);background:#2b0b10;color:#fff;padding:5px 9px;border-radius:6px;font-size:11px;font-weight:700;white-space:nowrap;opacity:0;pointer-events:none;transition:all .2s ease;z-index:100;box-shadow:0 5px 15px rgba(0,0,0,.2)}
			.ovrp-amenity:hover::after{opacity:1;transform:translateX(-50%) scale(1)}
			@media (max-width:700px){
				.ovrp-form{display:block}
				.ovrp-form label,.ovrp-search-field{margin-bottom:12px}
				.ovrp-form select,.ovrp-form input,.ovrp-submit-btn{width:100%;min-width:0}
				.ovrp-swap-btn{margin:0 auto 12px;display:flex}
			}'
		);
	}

	/**
	 * Ruim oude ovrp-transients uit wp_options in kleine batches op.
	 */
	public static function maybe_cleanup_legacy_db_transients() {
		if (get_option('ovrp_legacy_transients_cleaned_v1') === '1') {
			return;
		}
		global $wpdb;
		$like_val = $wpdb->esc_like('_transient_ovrp_') . '%';
		$like_timeout = $wpdb->esc_like('_transient_timeout_ovrp_') . '%';
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s LIMIT 1000",
				$like_val,
				$like_timeout
			)
		);
		if ($deleted === 0) {
			update_option('ovrp_legacy_transients_cleaned_v1', '1', false);
		}
	}

	private static function get_cache_dir() {
		static $resolved = null;
		if ($resolved !== null) {
			return $resolved;
		}
		$candidates = array();
		if (defined('WP_CONTENT_DIR')) {
			$candidates[] = rtrim(WP_CONTENT_DIR, '/\\') . '/cache/ovalino/ovrp';
		}
		if (function_exists('get_temp_dir')) {
			$candidates[] = rtrim(get_temp_dir(), '/\\') . '/ovalino-cache/ovrp';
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
			return wp_cache_get($key, 'ovalino_ovrp');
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
			return wp_cache_set($key, $value, 'ovalino_ovrp', $ttl);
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

	private static function cache_delete($key) {
		if (function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()) {
			wp_cache_delete($key, 'ovalino_ovrp');
		}
		$dir = self::get_cache_dir();
		if ($dir !== '') {
			$file = $dir . '/' . md5((string) $key) . '.json';
			if (is_file($file)) {
				@unlink($file);
			}
		}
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

require_once __DIR__ . '/class-ovrp-vps-sync.php';
OV_Reisplanner_VPS_Sync::init();
OV_Reisplanner::init();

<?php
/**
 * Plugin Name: OV Trein Dienstregeling
 * Description: Toon treindienstregelingen voor ritten die minimaal één keer in Groningen of Drenthe stoppen, op basis van de NS IFF-dataset.
 * Version: 1.3.7
 * Author: Kevin van der Laan
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
	exit;
}

class OV_Trein_Dienstregeling {
	const VERSION = '1.3.7';
	const OPTION_IMPORT_INFO = 'ovtd_import_info';
	const OPTION_HIDDEN_DIRECTIONS = 'ovtd_hidden_directions';
	const OPTION_HIDDEN_SCHEDULE_DIRECTIONS = 'ovtd_hidden_schedule_directions';
	const OPTION_IMPORT_STATE = 'ovtd_import_state';
	const OPTION_DIRECTION_SIGNATURE = 'ovtd_direction_signature';
	const NONCE_UPLOAD = 'ovtd_upload_datasets';
	const NONCE_IMPORT = 'ovtd_import_step';
	const NONCE_SETTINGS = 'ovtd_save_settings';
	const FRONTEND_STYLE = 'ovtd-frontend';
	const FALLBACK_COLOR = '#861121';
	const DIRECTION_SIGNATURE_VERSION = 8;
	const SERVICE_DAY_START_SECONDS = 18000;
	const IMPORT_TIME_BUDGET = 18;
	const IMPORT_TRIP_BATCH = 400;

	/** Stations in Groningen/Drenthe (RD-bbox + handmatige controle). */
	const REGIONAL_STATION_CODES = array(
		'apg', 'asn', 'bdm', 'bl', 'co', 'dln', 'dz', 'dzw', 'emn', 'emnz', 'gbg', 'gerp', 'gn', 'gnn',
		'hgv', 'hgz', 'hrn', 'hrnt', 'kw', 'lp', 'mp', 'mth', 'na', 'nsch', 'sda', 'stm', 'swd', 'vdm',
		'ws', 'wsm', 'zb', 'fwd',
	);

	const TRAIN_TYPE_SORT = array(
		'Intercity direct' => 10,
		'Intercity' => 20,
		'Sprinter' => 30,
		'Sneltrein' => 40,
		'Stoptrein' => 50,
		'Nachttrein' => 60,
		'Eurostar' => 70,
		'ICE' => 80,
		'EuroCity' => 90,
	);

	public static function init() {
		register_activation_hook(__FILE__, array(__CLASS__, 'activate'));
		add_action('admin_menu', array(__CLASS__, 'admin_menu'));
		add_action('admin_post_ovtd_upload', array(__CLASS__, 'handle_upload'));
		add_action('wp_ajax_ovtd_import_step', array(__CLASS__, 'ajax_import_step'));
		add_action('wp_ajax_ovtd_get_train_composition', array(__CLASS__, 'ajax_get_train_composition'));
		add_action('wp_ajax_nopriv_ovtd_get_train_composition', array(__CLASS__, 'ajax_get_train_composition'));
		add_action('admin_post_ovtd_save_settings', array(__CLASS__, 'save_settings'));
		add_action('admin_post_ovtd_rebuild_meta', array(__CLASS__, 'handle_rebuild_meta'));
		add_shortcode('ov_trein_dienstregeling', array(__CLASS__, 'render_shortcode_safely'));
		add_action('admin_enqueue_scripts', array(__CLASS__, 'admin_enqueue_assets'));
	}

	public static function admin_enqueue_assets($hook) {
		if (strpos($hook, 'ov-trein-dienstregeling') !== false) {
			wp_enqueue_media();
		}
	}

	public static function activate() {
		self::create_tables();
		self::migrate_tables();
	}

	private static function table($suffix) {
		global $wpdb;
		return $wpdb->prefix . 'ovtd_' . $suffix;
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$sql = array();
		$sql[] = 'CREATE TABLE ' . self::table('stations') . " (
			station_code varchar(12) NOT NULL,
			station_name varchar(255) NOT NULL default '',
			is_regional tinyint(1) NOT NULL default 0,
			x int(11) NOT NULL default 0,
			y int(11) NOT NULL default 0,
			attributes varchar(255) NOT NULL default '',
			PRIMARY KEY (station_code)
		) $charset;";

		$sql[] = 'CREATE TABLE ' . self::table('directions') . " (
			direction_ref varchar(64) NOT NULL,
			series_key varchar(40) NOT NULL default '',
			direction_bucket varchar(10) NOT NULL default '',
			train_type varchar(80) NOT NULL default '',
			line_code varchar(20) NOT NULL default '',
			departure_name varchar(255) NOT NULL default '',
			destination_name varchar(255) NOT NULL default '',
			operator_code varchar(10) NOT NULL default '',
			operator_name varchar(255) NOT NULL default '',
			label varchar(255) NOT NULL default '',
			sort_key int(11) NOT NULL default 0,
			PRIMARY KEY (direction_ref),
			KEY sort_key (sort_key)
		) $charset;";

		$sql[] = 'CREATE TABLE ' . self::table('footnotes') . " (
			footnote_ref varchar(10) NOT NULL,
			run_bits longtext NOT NULL,
			not_run_bits longtext NOT NULL,
			PRIMARY KEY (footnote_ref)
		) $charset;";

		$sql[] = 'CREATE TABLE ' . self::table('journeys') . " (
			journey_ref varchar(20) NOT NULL,
			direction_ref varchar(64) NOT NULL default '',
			company_code varchar(10) NOT NULL default '',
			train_number varchar(20) NOT NULL default '',
			line_code varchar(20) NOT NULL default '',
			transport_code varchar(10) NOT NULL default '',
			footnote_ref varchar(10) NOT NULL default '',
			attributes varchar(255) NOT NULL default '',
			departure_seconds int(11) NOT NULL default 0,
			arrival_seconds int(11) NOT NULL default 0,
			PRIMARY KEY (journey_ref),
			KEY direction_ref (direction_ref),
			KEY departure_seconds (departure_seconds)
		) $charset;";

		$sql[] = 'CREATE TABLE ' . self::table('journey_stops') . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			journey_ref varchar(20) NOT NULL default '',
			stop_order int(11) NOT NULL default 0,
			station_code varchar(12) NOT NULL default '',
			arrival_seconds int(11) NOT NULL default -1,
			departure_seconds int(11) NOT NULL default -1,
			arrival_platform varchar(8) NOT NULL default '',
			departure_platform varchar(8) NOT NULL default '',
			platform varchar(8) NOT NULL default '',
			PRIMARY KEY (id),
			UNIQUE KEY journey_stop (journey_ref, stop_order),
			KEY station_code (station_code)
		) $charset;";

		foreach ($sql as $statement) {
			dbDelta($statement);
		}

		// Migraties (bv. nieuwe kolommen op bestaande tabellen) hingen voorheen
		// alleen af van de activation hook, die niet opnieuw vuurt als de
		// plugin-bestanden simpelweg worden overschreven zonder de plugin te
		// deactiveren/activeren. Door dit hier ook te doen, herstelt het
		// tabelschema zichzelf zodra create_tables() ergens wordt aangeroepen
		// (o.a. bij elk bezoek aan de beheerpagina).
		self::migrate_tables();
	}
	
	private static function migrate_tables() {
		global $wpdb;

		$table = self::table('stations');
		$columns = $wpdb->get_results("DESCRIBE $table");
		$column_names = wp_list_pluck($columns, 'Field');

		// Add x column if it doesn't exist
		if (!in_array('x', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table ADD COLUMN x int(11) NOT NULL default 0 AFTER is_regional");
		}

		// Add y column if it doesn't exist
		if (!in_array('y', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table ADD COLUMN y int(11) NOT NULL default 0 AFTER x");
		}

		// Add attributes column if it doesn't exist
		if (!in_array('attributes', $column_names, true)) {
			$wpdb->query("ALTER TABLE $table ADD COLUMN attributes varchar(255) NOT NULL default '' AFTER y");
		}

		$table_journeys = self::table('journeys');
		$columns_journeys = $wpdb->get_results("DESCRIBE $table_journeys");
		$column_names_journeys = wp_list_pluck($columns_journeys, 'Field');

		if (!in_array('attributes', $column_names_journeys, true)) {
			$wpdb->query("ALTER TABLE $table_journeys ADD COLUMN attributes varchar(255) NOT NULL default '' AFTER footnote_ref");
		}

		// Add line_code column to the directions table if it doesn't exist yet.
		// The field contains the supplied line number or the train-series
		// fallback used in labels and badges.
		$table_directions = self::table('directions');
		$columns_directions = $wpdb->get_results("DESCRIBE $table_directions");
		$column_names_directions = wp_list_pluck($columns_directions, 'Field');

		if (!in_array('line_code', $column_names_directions, true)) {
			$wpdb->query("ALTER TABLE $table_directions ADD COLUMN line_code varchar(20) NOT NULL default '' AFTER train_type");
		}

		// Add platform columns to journey_stops if they do not exist yet.
		$table_stops = self::table('journey_stops');
		$columns_stops = $wpdb->get_results("DESCRIBE $table_stops");
		$column_names_stops = wp_list_pluck($columns_stops, 'Field');

		if (!in_array('arrival_platform', $column_names_stops, true)) {
			$wpdb->query("ALTER TABLE $table_stops ADD COLUMN arrival_platform varchar(8) NOT NULL default '' AFTER departure_seconds");
		}
		if (!in_array('departure_platform', $column_names_stops, true)) {
			$wpdb->query("ALTER TABLE $table_stops ADD COLUMN departure_platform varchar(8) NOT NULL default '' AFTER arrival_platform");
		}
		if (!in_array('platform', $column_names_stops, true)) {
			$wpdb->query("ALTER TABLE $table_stops ADD COLUMN platform varchar(8) NOT NULL default '' AFTER departure_platform");
		}
	}

	public static function admin_menu() {
		add_submenu_page(
			'ovalino-menu',
			'OV Trein Dienstregeling',
			'OV Trein Dienstregeling',
			'manage_options',
			'ov-trein-dienstregeling',
			array(__CLASS__, 'render_admin_page')
		);
	}

	public static function render_admin_page() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om deze pagina te bekijken.', 'ovtd'));
		}

		self::create_tables();
		$info = get_option(self::OPTION_IMPORT_INFO, array());
		$notice = isset($_GET['ovtd_notice']) ? sanitize_text_field(wp_unslash($_GET['ovtd_notice'])) : '';
		$message = isset($_GET['ovtd_message']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['ovtd_message']))) : '';
		$logo_url = plugins_url('ovalinologo.png', dirname(__DIR__) . '/ov-halte-importer/ov-halte-importer.php');
		$import_state = get_option(self::OPTION_IMPORT_STATE, array());
		$needs_import = !empty($import_state['file']) && empty($import_state['finished']);
		?>
		<div class="wrap">
			<div style="display:flex; align-items:center; gap: 20px; margin-bottom: 20px; margin-top: 10px;">
				<?php if (file_exists(dirname(__DIR__) . '/ov-halte-importer/ovalinologo.png')) : ?>
					<img src="<?php echo esc_url($logo_url); ?>" alt="Ovalino Logo" style="height: 50px; width: auto;" />
				<?php endif; ?>
				<h1 style="margin:0;">OV Trein Dienstregeling</h1>
			</div>
			<?php if ($notice === 'success') : ?>
				<div class="notice notice-success"><p>Dataset opgeslagen. De gefilterde import wordt nu op de achtergrond uitgevoerd.</p></div>
			<?php elseif ($notice === 'error') : ?>
				<div class="notice notice-error"><p><?php echo $message ? esc_html($message) : 'De upload of import is mislukt.'; ?></p></div>
			<?php elseif (isset($_GET['ovtd_rebuilt'])) : ?>
				<div class="notice notice-success"><p>Stamdata en richtingen zijn opnieuw opgebouwd. Stations: <?php echo esc_html((string) self::count_table('stations')); ?>, regionaal: <?php echo esc_html((string) self::count_regional_stations()); ?>, richtingen: <?php echo esc_html((string) self::count_table('directions')); ?>.</p></div>
			<?php endif; ?>

			<p>Upload de NS IFF-bestanden (.dat). Alleen ritten die minimaal één station in Groningen of Drenthe aandoen worden opgeslagen.</p>
			<p>Bij elke nieuwe import worden eerder geüploade bestanden en alle treingegevens in de database definitief verwijderd.</p>
			<p>Verplicht: <code>delivery.dat</code>, <code>stations.dat</code>, <code>company.dat</code>, <code>trnsmode.dat</code>, <code>footnote.dat</code> en <code>timetbls.dat</code> (of <code>timetbls_new.dat</code>).</p>

			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="ovtd_upload" />
				<?php wp_nonce_field(self::NONCE_UPLOAD); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ovtd_dataset_zip">IFF-bestanden</label></th>
						<td>
							<input type="file" id="ovtd_dataset_zip" name="ovtd_dataset_zip" accept=".zip,.dat" />
							<p class="description">Eén zip met alle .dat-bestanden, of selecteer meerdere .dat-bestanden hieronder.</p>
							<input type="file" name="ovtd_dataset_files[]" accept=".dat" multiple />
						</td>
					</tr>
				</table>
				<?php submit_button('Datasets uploaden'); ?>
			</form>

			<div id="ovtd-import-progress" style="<?php echo $needs_import ? '' : 'display:none;'; ?> max-width: 900px; margin: 24px 0;">
				<h2>Import voortgang</h2>
				<p id="ovtd-import-status">Wachten op start…</p>
				<progress id="ovtd-import-bar" max="100" value="0" style="width:100%; height: 22px;"></progress>
			</div>

			<?php if (!empty($info)) : ?>
				<h2>Laatste import</h2>
				<table class="widefat striped" style="max-width: 900px;">
					<tbody>
						<tr><td><strong>Datum</strong></td><td><?php echo !empty($info['imported_at']) ? esc_html($info['imported_at']) : '-'; ?></td></tr>
						<tr><td><strong>Geldigheid</strong></td><td><?php echo esc_html(isset($info['validity']) ? $info['validity'] : '-'); ?></td></tr>
						<tr><td><strong>Stations</strong></td><td><?php echo esc_html((string) (isset($info['counts']['stations']) ? $info['counts']['stations'] : 0)); ?></td></tr>
						<tr><td><strong>Regionale stations</strong></td><td><?php echo esc_html((string) (isset($info['counts']['regional_stations']) ? $info['counts']['regional_stations'] : 0)); ?></td></tr>
						<tr><td><strong>Richtingen</strong></td><td><?php echo esc_html((string) (isset($info['counts']['directions']) ? $info['counts']['directions'] : 0)); ?></td></tr>
						<tr><td><strong>Ritten opgeslagen</strong></td><td><?php echo esc_html((string) (isset($info['counts']['journeys']) ? $info['counts']['journeys'] : 0)); ?></td></tr>
						<tr><td><strong>Ritten overgeslagen</strong></td><td><?php echo esc_html((string) (isset($info['counts']['skipped']) ? $info['counts']['skipped'] : 0)); ?></td></tr>
					</tbody>
				</table>
			<?php endif; ?>

			<h2>Shortcode</h2>
			<p>Gebruik op een WordPress-pagina: <code>[ov_trein_dienstregeling]</code></p>

			<?php if (self::is_data_available()) : ?>
				<h2>Stamdata herstellen</h2>
				<p>Als stations of richtingen ontbreken maar de ritten wel zijn opgeslagen, kun je stamdata en richtingen opnieuw opbouwen uit de geüploade .dat-bestanden (zonder opnieuw de hele dienstregeling te importeren).</p>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<input type="hidden" name="action" value="ovtd_rebuild_meta" />
					<?php wp_nonce_field('ovtd_rebuild_meta'); ?>
					<?php submit_button('Stamdata en richtingen opnieuw opbouwen', 'secondary'); ?>
				</form>
			<?php endif; ?>

			<h2>Richtingen verbergen</h2>
			<?php self::render_settings_form(); ?>
		</div>
		<script>
		(function(){
			var wrap = document.getElementById('ovtd-import-progress');
			if (!wrap || wrap.style.display === 'none') { return; }
			var status = document.getElementById('ovtd-import-status');
			var bar = document.getElementById('ovtd-import-bar');
			function step(){
				var body = new FormData();
				body.append('action', 'ovtd_import_step');
				body.append('_ajax_nonce', '<?php echo esc_js(wp_create_nonce(self::NONCE_IMPORT)); ?>');
				fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
					.then(function(r){ return r.json(); })
					.then(function(data){
						if (!data || !data.success) {
							status.textContent = (data && data.data && data.data.message) ? data.data.message : 'Import mislukt.';
							return;
						}
						var p = data.data;
						status.textContent = p.message || 'Bezig…';
						bar.value = p.percent || 0;
						if (!p.done) { step(); }
						else { status.textContent = p.message || 'Import voltooid.'; bar.value = 100; }
					})
					.catch(function(){ status.textContent = 'Import mislukt (netwerkfout).'; });
			}
			step();
		})();
		</script>
		<?php
	}

	private static function render_settings_form() {
		$directions = self::get_directions(true);
		$hidden_completely = self::get_hidden_directions();
		$hidden_schedule = self::get_hidden_schedule_directions();
		if (empty($directions)) {
			echo '<p>Nog geen richtingen beschikbaar. Voer eerst een import uit.</p>';
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
			<input type="hidden" name="action" value="ovtd_save_settings" />
			<?php wp_nonce_field(self::NONCE_SETTINGS); ?>

			<h2>Vervoerder Logo's</h2>
			<p>Upload of kies een logo voor elke vervoerder in de database. Deze worden rechtsboven de dienstregeling getoond.</p>
			<table class="form-table" style="max-width: 900px; margin-bottom: 20px;">
				<?php
				$operators = self::get_operators();
				$logos = get_option('ovtd_operator_logos', array());
				foreach ($operators as $op) :
					$code = $op['operator_code'];
					$name = $op['operator_name'];
					$value = isset($logos[$code]) ? $logos[$code] : '';
					?>
					<tr>
						<th scope="row" style="width: 200px;"><label for="logo_<?php echo esc_attr($code); ?>"><?php echo esc_html($name); ?> (<?php echo esc_html($code); ?>)</label></th>
						<td>
							<div style="display: flex; align-items: center; gap: 10px;">
								<input type="text" name="operator_logos[<?php echo esc_attr($code); ?>]" id="logo_<?php echo esc_attr($code); ?>" value="<?php echo esc_url($value); ?>" class="regular-text" placeholder="https://..." />
								<button type="button" class="button ov-upload-logo-btn" data-target="logo_<?php echo esc_attr($code); ?>">Selecteer logo</button>
								<button type="button" class="button ov-clear-logo-btn" data-target="logo_<?php echo esc_attr($code); ?>">Verwijder</button>
								<img src="<?php echo esc_url($value); ?>" id="preview_logo_<?php echo esc_attr($code); ?>" style="max-height: 40px; max-width: 100px; display: <?php echo $value ? 'block' : 'none'; ?>; object-fit: contain;" />
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<hr />

			<h2>Richtingen & Dienstregelingen Beheren</h2>
			<p>Beheer hier per richting hoe deze op de website wordt getoond:</p>
			<ul style="list-style: disc; margin-left: 20px; color: #555;">
				<li><strong>Alleen uit dienstregeling verbergen:</strong> Verbergt de richting in het keuzemenu van de volledige dienstregelingstabel. De vertrektijden worden wel getoond op halteborden en op de kaart (zonder doorklik-link).</li>
				<li><strong>Helemaal verbergen:</strong> Verbergt de richting overal volledig (niet in het keuzemenu, niet op halteborden en niet op de kaart).</li>
			</ul>
			<table class="widefat striped" style="max-width: 950px; margin-bottom: 20px;">
				<thead>
					<tr>
						<th>Richting</th>
						<th style="width: 220px; text-align: center;">Alleen uit dienstregeling verbergen<br /><span style="font-weight:normal; font-size:11px;">(tijden wel tonen, zonder link)</span></th>
						<th style="width: 170px; text-align: center;">Helemaal verbergen<br /><span style="font-weight:normal; font-size:11px;">(overal onzichtbaar)</span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($directions as $direction) :
						$ref = $direction['direction_ref'];
					?>
						<tr>
							<td><strong><?php echo esc_html($direction['label']); ?></strong></td>
							<td style="text-align: center;">
								<label>
									<input type="checkbox" name="hidden_schedule_directions[]" value="<?php echo esc_attr($ref); ?>" <?php checked(in_array($ref, $hidden_schedule, true)); ?> />
									Verberg tabel
								</label>
							</td>
							<td style="text-align: center;">
								<label>
									<input type="checkbox" name="hidden_directions[]" value="<?php echo esc_attr($ref); ?>" <?php checked(in_array($ref, $hidden_completely, true)); ?> />
									Overal verbergen
								</label>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button('Instellingen opslaan'); ?>
		</form>

		<script>
		jQuery(document).ready(function($){
			$('.ov-upload-logo-btn').click(function(e) {
				e.preventDefault();
				var targetId = $(this).data('target');
				var input = $('#' + targetId);
				var preview = $('#preview_' + targetId);
				var mediaUploader = wp.media({
					title: 'Kies of upload een logo',
					button: {
						text: 'Logo gebruiken'
					},
					multiple: false
				});
				mediaUploader.on('select', function() {
					var attachment = mediaUploader.state().get('selection').first().toJSON();
					input.val(attachment.url);
					preview.attr('src', attachment.url).show();
				});
				mediaUploader.open();
			});
			$('.ov-clear-logo-btn').click(function(e) {
				e.preventDefault();
				var targetId = $(this).data('target');
				$('#' + targetId).val('');
				$('#preview_' + targetId).attr('src', '').hide();
			});
		});
		</script>
		<?php
	}

	public static function handle_rebuild_meta() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om dit uit te voeren.', 'ovtd'));
		}
		check_admin_referer('ovtd_rebuild_meta');

		try {
			self::reimport_reference_data_from_dataset();
			self::reassign_journey_direction_refs();
			self::finalize_directions();
			update_option(self::OPTION_DIRECTION_SIGNATURE, self::DIRECTION_SIGNATURE_VERSION, false);
		} catch (Exception $exception) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => 'ov-trein-dienstregeling',
						'ovtd_notice' => 'error',
						'ovtd_message' => rawurlencode($exception->getMessage()),
					),
					admin_url('admin.php')
				)
			);
			exit;
		}

		wp_safe_redirect(add_query_arg(array('page' => 'ov-trein-dienstregeling', 'ovtd_rebuilt' => '1'), admin_url('admin.php')));
		exit;
	}

	public static function save_settings() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om dit uit te voeren.', 'ovtd'));
		}
		check_admin_referer(self::NONCE_SETTINGS);

		$hidden = isset($_POST['hidden_directions']) && is_array($_POST['hidden_directions']) ? wp_unslash($_POST['hidden_directions']) : array();
		$hidden = array_values(array_unique(array_filter(array_map('sanitize_text_field', $hidden))));
		update_option(self::OPTION_HIDDEN_DIRECTIONS, $hidden, false);

		$hidden_schedule = isset($_POST['hidden_schedule_directions']) && is_array($_POST['hidden_schedule_directions']) ? wp_unslash($_POST['hidden_schedule_directions']) : array();
		$hidden_schedule = array_values(array_unique(array_filter(array_map('sanitize_text_field', $hidden_schedule))));
		update_option(self::OPTION_HIDDEN_SCHEDULE_DIRECTIONS, $hidden_schedule, false);

		$logos = isset($_POST['operator_logos']) && is_array($_POST['operator_logos']) ? wp_unslash($_POST['operator_logos']) : array();
		$sanitized_logos = array();
		foreach ($logos as $op_code => $url) {
			$sanitized_logos[sanitize_text_field($op_code)] = esc_url_raw($url);
		}
		update_option('ovtd_operator_logos', $sanitized_logos, false);

		wp_safe_redirect(add_query_arg(array('page' => 'ov-trein-dienstregeling', 'updated' => 'true'), admin_url('admin.php')));
		exit;
	}

	public static function handle_upload() {
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Je hebt geen rechten om dit uit te voeren.', 'ovtd'));
		}
		@set_time_limit(0);
		wp_raise_memory_limit('admin');
		check_admin_referer(self::NONCE_UPLOAD);

		require_once ABSPATH . 'wp-admin/includes/file.php';

		self::purge_all_import_data();
		wp_mkdir_p(self::dataset_dir());

		$saved = self::save_uploaded_datasets();
		if (is_wp_error($saved)) {
			self::redirect_admin('error', $saved->get_error_message());
		}

		try {
			self::create_tables();
			self::import_reference_files(self::dataset_dir());
			$timetable = self::find_timetable_file(self::dataset_dir());
			if (!$timetable) {
				throw new Exception('timetbls.dat of timetbls_new.dat ontbreekt.');
			}
			update_option(
				self::OPTION_IMPORT_STATE,
				array(
					'file' => $timetable,
					'offset' => 0,
					'finished' => false,
					'skipped' => 0,
					'stored' => 0,
					'total_trips' => 0,
					'pending_trip' => null,
				),
				false
			);
		} catch (Exception $exception) {
			self::redirect_admin('error', $exception->getMessage());
		}

		self::redirect_admin('success');
	}

	public static function ajax_import_step() {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => 'Geen rechten.'), 403);
		}
		check_ajax_referer(self::NONCE_IMPORT);

		@set_time_limit(0);
		wp_raise_memory_limit('admin');

		$state = get_option(self::OPTION_IMPORT_STATE, array());
		if (empty($state['file']) || !empty($state['finished'])) {
			wp_send_json_success(array('done' => true, 'percent' => 100, 'message' => 'Geen openstaande import.'));
		}

		try {
			$result = self::import_timetable_chunk($state);
			update_option(self::OPTION_IMPORT_STATE, $result['state'], false);

			if (!empty($result['state']['finished'])) {
				self::ensure_reference_data();
				self::reassign_journey_direction_refs();
				self::finalize_directions();
				if (self::count_table('directions') < 1 && self::count_table('journeys') > 0) {
					self::reassign_journey_direction_refs();
					self::finalize_directions();
				}
				$delivery = self::parse_delivery_header(self::dataset_dir() . '/delivery.dat');
				update_option(
					self::OPTION_IMPORT_INFO,
					array(
						'imported_at' => current_time('mysql'),
						'validity' => $delivery ? ($delivery['from'] . ' t/m ' . $delivery['to']) : '',
						'counts' => array(
							'stations' => (int) self::count_table('stations'),
							'regional_stations' => (int) self::count_regional_stations(),
							'directions' => (int) self::count_table('directions'),
							'journeys' => (int) $result['state']['stored'],
							'skipped' => (int) $result['state']['skipped'],
						),
					),
					false
				);
				update_option(self::OPTION_DIRECTION_SIGNATURE, self::DIRECTION_SIGNATURE_VERSION, false);
				delete_option(self::OPTION_IMPORT_STATE);
			}

			wp_send_json_success(
				array(
					'done' => !empty($result['state']['finished']),
					'percent' => (int) $result['percent'],
					'message' => $result['message'],
				)
			);
		} catch (Exception $exception) {
			wp_send_json_error(array('message' => $exception->getMessage()));
		}
	}

	public static function ajax_get_train_composition() {
		$train_number = isset($_POST['train_number']) ? trim(sanitize_text_field(wp_unslash($_POST['train_number']))) : '';
		$station_code = isset($_POST['station_code']) ? trim(sanitize_text_field(wp_unslash($_POST['station_code']))) : '';
		$timestamp = isset($_POST['timestamp']) ? absint($_POST['timestamp']) : 0;
		if (!preg_match('/^\d{1,8}$/', $train_number) || !preg_match('/^[A-Za-z0-9]{2,12}$/', $station_code) || $timestamp <= 0 || abs($timestamp - time()) > DAY_IN_SECONDS) {
			wp_send_json_error(array('message' => 'Ongeldige trein- of stationgegevens.'), 400);
		}
		if (!class_exists('OV_Halte_Importer') || !is_callable(array('OV_Halte_Importer', 'enrich_train_departure_for_external_display'))) {
			wp_send_json_error(array('message' => 'De NS Virtual Train-koppeling is niet beschikbaar.'), 503);
		}

		$item = array('popup_departure' => array(
			'train_number' => $train_number,
			'timestamp' => $timestamp,
		));
		$enriched = OV_Halte_Importer::enrich_train_departure_for_external_display($item, $station_code);
		$units = isset($enriched['composition']) && is_array($enriched['composition']) ? $enriched['composition'] : array();
		$composition = array();
		foreach ($units as $unit) {
			if (!is_array($unit)) {
				continue;
			}
			$type = isset($unit['type']) ? trim((string) $unit['type']) : '';
			$designation = isset($unit['designation']) ? trim((string) $unit['designation']) : '';
			$number = isset($unit['number']) ? trim((string) $unit['number']) : '';
			$composition[] = array(
				'label' => trim(implode(' ', array_filter(array($type, $designation, $number)))),
				'image_url' => !empty($unit['image_url']) ? esc_url_raw((string) $unit['image_url']) : '',
			);
		}
		$train_details = isset($enriched['virtual_train_details']) && is_array($enriched['virtual_train_details'])
			? $enriched['virtual_train_details']
			: array();
		$facilities = isset($train_details['facilities']) && is_array($train_details['facilities'])
			? array_values(array_filter($train_details['facilities'], 'is_string'))
			: array();
		wp_send_json_success(array(
			'train_type' => isset($enriched['train_type']) ? trim((string) $enriched['train_type']) : '',
			'composition' => $composition,
			'information' => array(
				'crowd' => isset($train_details['crowd']) && is_scalar($train_details['crowd']) ? trim((string) $train_details['crowd']) : '',
				'seats' => isset($train_details['seats']) && is_numeric($train_details['seats']) && (int) $train_details['seats'] >= 0 ? (int) $train_details['seats'] : null,
				'bicycle_spaces' => isset($train_details['bicycle_spaces']) && is_numeric($train_details['bicycle_spaces']) && (int) $train_details['bicycle_spaces'] >= 0 ? (int) $train_details['bicycle_spaces'] : null,
				'facilities' => $facilities,
			),
		));
	}

	private static function count_table($suffix) {
		global $wpdb;
		return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table($suffix));
	}

	private static function count_regional_stations() {
		global $wpdb;
		return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('stations') . ' WHERE is_regional = 1');
	}

	private static function save_uploaded_datasets() {
		$dataset_dir = self::dataset_dir();
		$required = array('delivery.dat', 'stations.dat', 'company.dat', 'trnsmode.dat', 'footnote.dat');
		$saved_files = array();

		if (!empty($_FILES['ovtd_dataset_zip']['tmp_name']) && is_uploaded_file($_FILES['ovtd_dataset_zip']['tmp_name'])) {
			$zip_path = $_FILES['ovtd_dataset_zip']['tmp_name'];
			$name = strtolower((string) $_FILES['ovtd_dataset_zip']['name']);
			if (substr($name, -4) === '.zip' && class_exists('ZipArchive')) {
				$zip = new ZipArchive();
				if ($zip->open($zip_path) !== true) {
					return new WP_Error('ovtd_zip', 'Zip-bestand kon niet worden geopend.');
				}
				for ($i = 0; $i < $zip->numFiles; $i++) {
					$entry = $zip->getNameIndex($i);
					if (substr($entry, -1) === '/') {
						continue;
					}
					$base = strtolower(basename($entry));
					if (substr($base, -4) !== '.dat') {
						continue;
					}
					$target = trailingslashit($dataset_dir) . $base;
					copy('zip://' . $zip_path . '#' . $entry, $target);
					$saved_files[] = $base;
				}
				$zip->close();
			} elseif (substr($name, -4) === '.dat') {
				$target = trailingslashit($dataset_dir) . sanitize_file_name(basename($name));
				if (!move_uploaded_file($zip_path, $target)) {
					return new WP_Error('ovtd_upload', 'Upload mislukt.');
				}
				$saved_files[] = basename($target);
			}
		}

		if (!empty($_FILES['ovtd_dataset_files']['tmp_name']) && is_array($_FILES['ovtd_dataset_files']['tmp_name'])) {
			foreach ($_FILES['ovtd_dataset_files']['tmp_name'] as $index => $tmp) {
				if (empty($tmp) || !is_uploaded_file($tmp)) {
					continue;
				}
				$base = strtolower(sanitize_file_name((string) $_FILES['ovtd_dataset_files']['name'][$index]));
				$target = trailingslashit($dataset_dir) . $base;
				if (!move_uploaded_file($tmp, $target)) {
					return new WP_Error('ovtd_upload', 'Upload mislukt voor ' . $base);
				}
				$saved_files[] = $base;
			}
		}

		if (empty($saved_files)) {
			return new WP_Error('ovtd_upload', 'Geen .dat-bestanden ontvangen.');
		}

		foreach ($required as $file) {
			if (!file_exists(trailingslashit($dataset_dir) . $file)) {
				return new WP_Error('ovtd_missing', 'Bestand ontbreekt: ' . $file);
			}
		}
		if (!self::find_timetable_file($dataset_dir)) {
			return new WP_Error('ovtd_missing', 'timetbls.dat of timetbls_new.dat ontbreekt.');
		}

		return true;
	}

	private static function find_timetable_file($dir) {
		$new = trailingslashit($dir) . 'timetbls_new.dat';
		$old = trailingslashit($dir) . 'timetbls.dat';
		if (file_exists($new)) {
			return $new;
		}
		if (file_exists($old)) {
			return $old;
		}
		return '';
	}

	private static function import_reference_files($dir) {
		self::$station_names = array();
		self::$regional_codes = array();
		self::seed_regional_station_codes();

		$imported_stations = self::import_stations(trailingslashit($dir) . 'stations.dat');
		if ($imported_stations < 1) {
			throw new Exception('Geen stations ingelezen uit stations.dat. Controleer of het bestand in de upload zit.');
		}

		self::import_companies(trailingslashit($dir) . 'company.dat');
		self::import_trnsmodes(trailingslashit($dir) . 'trnsmode.dat');
		self::import_footnotes(trailingslashit($dir) . 'footnote.dat');
		self::import_attributes(trailingslashit($dir) . 'trnsattr.dat');
		self::import_station_attributes(trailingslashit($dir) . 'stationattributes.dat', trailingslashit($dir) . 'attributesonstation.dat');
	}

	/**
	 * Herstelt ontbrekende stamdata (bijv. als alleen de dienstregeling opnieuw is geïmporteerd).
	 */
	private static function ensure_reference_data() {
		global $wpdb;

		self::create_tables();
		$dir = trailingslashit(self::dataset_dir());

		$station_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('stations'));
		if ($station_count < 1 && file_exists($dir . 'stations.dat')) {
			self::$station_names = array();
			self::seed_regional_station_codes();
			self::import_stations($dir . 'stations.dat');
		}

		if (empty(self::$companies) && file_exists($dir . 'company.dat')) {
			self::import_companies($dir . 'company.dat');
		}
		if (empty(self::$trnsmodes) && file_exists($dir . 'trnsmode.dat')) {
			self::import_trnsmodes($dir . 'trnsmode.dat');
		}

		$footnote_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('footnotes'));
		if ($footnote_count < 1 && file_exists($dir . 'footnote.dat')) {
			self::import_footnotes($dir . 'footnote.dat');
		}

		self::load_runtime_maps();
	}

	/**
	 * Leest stations, vervoerders en voetnoten opnieuw in uit de geüploade dataset.
	 */
	private static function reimport_reference_data_from_dataset() {
		self::create_tables();
		$dir = trailingslashit(self::dataset_dir());
		if (!is_dir($dir)) {
			throw new Exception('Geen geüploade dataset gevonden. Upload eerst alle .dat-bestanden opnieuw.');
		}
		if (!file_exists($dir . 'stations.dat')) {
			throw new Exception('stations.dat ontbreekt in de uploadmap. Upload de dataset opnieuw (inclusief stations.dat).');
		}

		self::$station_names = array();
		self::$regional_codes = array();
		self::$companies = array();
		self::$trnsmodes = array();
		self::seed_regional_station_codes();

		$imported_stations = self::import_stations($dir . 'stations.dat');
		if ($imported_stations < 1) {
			throw new Exception('Geen stations ingelezen uit stations.dat. Controleer het bestand.');
		}

		if (file_exists($dir . 'company.dat')) {
			self::import_companies($dir . 'company.dat');
		}
		if (file_exists($dir . 'trnsmode.dat')) {
			self::import_trnsmodes($dir . 'trnsmode.dat');
		}
		if (file_exists($dir . 'footnote.dat')) {
			$wpdb = $GLOBALS['wpdb'];
			$wpdb->query('DELETE FROM ' . self::table('footnotes'));
			self::import_footnotes($dir . 'footnote.dat');
		}
		if (file_exists($dir . 'trnsattr.dat')) {
			self::import_attributes($dir . 'trnsattr.dat');
		}
		if (file_exists($dir . 'stationattributes.dat') && file_exists($dir . 'attributesonstation.dat')) {
			self::import_station_attributes($dir . 'stationattributes.dat', $dir . 'attributesonstation.dat');
		}

		self::load_runtime_maps();
	}

	private static function normalize_station_code($code) {
		return strtolower(trim((string) $code));
	}

	private static function seed_regional_station_codes() {
		foreach (self::REGIONAL_STATION_CODES as $code) {
			self::$regional_codes[self::normalize_station_code($code)] = true;
		}
	}

	private static function is_regional_station($station_code) {
		$station_code = self::normalize_station_code($station_code);
		if ($station_code === '') {
			return false;
		}
		if (!empty(self::$regional_codes[$station_code])) {
			return true;
		}
		if (in_array($station_code, self::REGIONAL_STATION_CODES, true)) {
			return true;
		}
		return false;
	}

	private static function import_stations($file) {
		global $wpdb;

		$regional = array_flip(array_map(array(__CLASS__, 'normalize_station_code'), self::REGIONAL_STATION_CODES));
		$table = self::table('stations');
		$imported = 0;
		$parsed_count = 0;
		$handle = self::open_dat_file($file);

		while (($line = fgets($handle)) !== false) {
			$parsed = self::parse_station_line($line);
			if (!$parsed) {
				continue;
			}
			$parsed_count++;

			$code = $parsed['station_code'];
			$name = $parsed['station_name'];
			$is_regional = isset($regional[$code]) ? 1 : 0;
			if (!$is_regional && $parsed['country'] === 'NL') {
				$is_regional = self::coordinates_in_region($parsed['x'], $parsed['y']) ? 1 : 0;
			}

			self::$station_names[$code] = $name;
			if ($is_regional) {
				self::$regional_codes[$code] = true;
			}

			$result = $wpdb->replace(
				$table,
				array(
					'station_code' => $code,
					'station_name' => $name,
					'is_regional' => $is_regional,
					'x' => $parsed['x'],
					'y' => $parsed['y'],
				),
				array('%s', '%s', '%d', '%d', '%d')
			);
			if ($result === false) {
				$error = $wpdb->last_error !== '' ? $wpdb->last_error : 'onbekende databasefout';
				fclose($handle);
				throw new Exception('Station ' . $code . ' kon niet worden opgeslagen: ' . $error);
			}
			$imported++;
		}
		fclose($handle);

		if ($parsed_count < 1) {
			throw new Exception('Geen geldige stationrecords gevonden in stations.dat. Controleer de bestandsindeling en codering.');
		}
		return $imported;
	}

	private static function normalize_dat_line($line) {
		if (!is_string($line)) {
			return $line;
		}
		if (!mb_check_encoding($line, 'UTF-8')) {
			$converted = @mb_convert_encoding($line, 'UTF-8', 'Windows-1252, ISO-8859-1, CP850');
			if ($converted !== false) {
				return $converted;
			}
		}
		return $line;
	}

	private static function parse_station_line($line) {
		$line = self::normalize_dat_line($line);
		$line = preg_replace('/^\xEF\xBB\xBF/', '', $line);
		$line = rtrim($line, "\r\n");
		if ($line === '' || $line[0] === '@') {
			return null;
		}

		$parts = array_map('trim', explode(',', $line));
		if (count($parts) < 8) {
			return null;
		}

		$code = self::normalize_station_code($parts[1]);
		if ($code === '') {
			return null;
		}

		$name = trim((string) $parts[count($parts) - 1]);
		if ($name === '') {
			return null;
		}

		return array(
			'station_code' => $code,
			'station_name' => $name,
			'country' => isset($parts[4]) ? trim($parts[4]) : '',
			// IFF stations.dat levert x/y afgerond op 10 meter (één cijfer
			// wordt ingeslikt), dus vermenigvuldigen met 10 om terug te
			// komen op echte RD-meters. Zonder deze correctie belanden alle
			// stations ~10x te dicht bij het RD-nulpunt (155000,463000),
			// wat ze in de praktijk ergens in Noord-Frankrijk plaatst in
			// plaats van in Nederland — daardoor vielen ze altijd buiten elk
			// realistisch kaartgebied.
			'x' => isset($parts[7]) ? ((int) $parts[7]) * 10 : 0,
			'y' => isset($parts[8]) ? ((int) $parts[8]) * 10 : 0,
		);
	}

	private static function load_station_names_from_file($file) {
		if (!file_exists($file)) {
			return;
		}

		$regional = array_flip(array_map(array(__CLASS__, 'normalize_station_code'), self::REGIONAL_STATION_CODES));
		$handle = self::open_dat_file($file);
		while (($line = fgets($handle)) !== false) {
			$parsed = self::parse_station_line($line);
			if (!$parsed) {
				continue;
			}
			$code = $parsed['station_code'];
			self::$station_names[$code] = $parsed['station_name'];
			if (isset($regional[$code]) || ($parsed['country'] === 'NL' && self::coordinates_in_region($parsed['x'], $parsed['y']))) {
				self::$regional_codes[$code] = true;
			}
		}
		fclose($handle);
	}

	private static function get_station_display_name($station_code) {
		$station_code = self::normalize_station_code($station_code);
		if ($station_code === '') {
			return '';
		}
		if (isset(self::$station_names[$station_code]) && self::$station_names[$station_code] !== '') {
			return self::$station_names[$station_code];
		}

		global $wpdb;
		$name = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT station_name FROM ' . self::table('stations') . ' WHERE station_code = %s',
				$station_code
			)
		);
		if ($name) {
			self::$station_names[$station_code] = $name;
			return $name;
		}

		return strtoupper($station_code);
	}

	private static function coordinates_in_region($x_raw, $y_raw) {
		$x = (int) $x_raw;
		$y = (int) $y_raw;
		$in_gr = ($x >= 228000 && $x <= 290000 && $y >= 548000 && $y <= 596000);
		$in_dr = ($x >= 205000 && $x <= 278000 && $y >= 512000 && $y <= 565000);
		$in_fr = ($x >= 150000 && $x <= 235000 && $y >= 530000 && $y <= 605000);
		return $in_gr || $in_dr || $in_fr;
	}

	private static $companies = array();
	private static $trnsmodes = array();
	private static $station_names = array();
	private static $regional_codes = array();

	private static function import_companies($file) {
		self::$companies = array();
		$handle = self::open_dat_file($file);
		while (($line = fgets($handle)) !== false) {
			$line = rtrim($line, "\r\n");
			if ($line === '' || $line[0] === '@') {
				continue;
			}
			$parts = array_map('trim', explode(',', $line));
			if (count($parts) < 3) {
				continue;
			}
			self::$companies[$parts[0]] = $parts[2] !== '' ? $parts[2] : $parts[1];
		}
		fclose($handle);
	}

	private static function import_trnsmodes($file) {
		self::$trnsmodes = array();
		$handle = self::open_dat_file($file);
		while (($line = fgets($handle)) !== false) {
			$line = rtrim($line, "\r\n");
			if ($line === '' || $line[0] === '@') {
				continue;
			}
			$parts = array_map('trim', explode(',', $line, 2));
			if (count($parts) < 2) {
				continue;
			}
			self::$trnsmodes[trim($parts[0])] = trim($parts[1]);
		}
		fclose($handle);
	}

	private static function import_attributes($file) {
		if (!file_exists($file)) {
			return;
		}
		$attributes = array();
		$handle = self::open_dat_file($file);
		while (($line = fgets($handle)) !== false) {
			$line = rtrim($line, "\r\n");
			if ($line === '' || $line[0] === '@') {
				continue;
			}
			$parts = array_map('trim', explode(',', $line));
			if (count($parts) < 3) {
				continue;
			}
			$attributes[$parts[0]] = $parts[2] !== '' ? $parts[2] : $parts[1];
		}
		fclose($handle);
		update_option('ovtd_train_attributes', $attributes, false);
	}

	private static function import_station_attributes($desc_file, $assignment_file) {
		global $wpdb;
		if (!file_exists($desc_file) || !file_exists($assignment_file)) {
			return;
		}

		// 1. Parse descriptions
		$descriptions = array();
		$handle = self::open_dat_file($desc_file);
		while (($line = fgets($handle)) !== false) {
			$line = rtrim($line, "\r\n");
			if ($line === '' || $line[0] === '@') {
				continue;
			}
			$parts = array_map('trim', explode(',', $line));
			if (count($parts) >= 2) {
				$descriptions[$parts[0]] = $parts[1];
			}
		}
		fclose($handle);
		update_option('ovtd_station_attribute_descriptions', $descriptions, false);

		// 2. Parse assignments
		$station_attrs = array();
		$current_station = '';
		$handle = self::open_dat_file($assignment_file);
		while (($line = fgets($handle)) !== false) {
			$line = rtrim($line, "\r\n");
			if ($line === '' || $line[0] === '@') {
				continue;
			}
			if ($line[0] === '#') {
				$current_station = self::normalize_station_code(substr($line, 1));
			} elseif ($line[0] === '-' && $current_station !== '') {
				$attr = trim(substr($line, 1));
				if (!isset($station_attrs[$current_station])) {
					$station_attrs[$current_station] = array();
				}
				$station_attrs[$current_station][] = $attr;
			}
		}
		fclose($handle);

		// 3. Update stations table
		foreach ($station_attrs as $code => $attrs) {
			$attr_string = implode(',', array_unique($attrs));
			$wpdb->update(
				self::table('stations'),
				array('attributes' => $attr_string),
				array('station_code' => $code),
				array('%s'),
				array('%s')
			);
		}
	}

	private static function import_footnotes($file) {
		$rows = array();
		$handle = self::open_dat_file($file);
		$current = '';
		while (($line = fgets($handle)) !== false) {
			$line = rtrim($line, "\r\n");
			if ($line === '' || $line[0] === '@') {
				continue;
			}
			if ($line[0] === '#') {
				if ($current !== '') {
					$rows[] = $current;
				}
				$current = array(
					'footnote_ref' => ltrim(substr($line, 1), '#'),
					'run_bits' => '',
					'not_run_bits' => '',
				);
				continue;
			}
			if ($current === '') {
				continue;
			}
			if ($current['run_bits'] === '') {
				$current['run_bits'] = preg_replace('/[^01]/', '', $line);
			} elseif ($current['not_run_bits'] === '') {
				$current['not_run_bits'] = preg_replace('/[^01]/', '', $line);
				$rows[] = $current;
				$current = '';
			}
			if (count($rows) >= 100) {
				self::bulk_upsert('footnotes', array('footnote_ref', 'run_bits', 'not_run_bits'), $rows);
				$rows = array();
			}
		}
		fclose($handle);
		if ($current !== '') {
			$rows[] = $current;
		}
		if (!empty($rows)) {
			self::bulk_upsert('footnotes', array('footnote_ref', 'run_bits', 'not_run_bits'), $rows);
		}
	}

	private static function load_runtime_maps() {
		global $wpdb;

		self::seed_regional_station_codes();

		$stations_file = trailingslashit(self::dataset_dir()) . 'stations.dat';
		$station_count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('stations'));

		if ($station_count > 0) {
			$stations = $wpdb->get_results('SELECT station_code, station_name, is_regional FROM ' . self::table('stations'), ARRAY_A);
			foreach ($stations as $station) {
				$code = self::normalize_station_code($station['station_code']);
				self::$station_names[$code] = $station['station_name'];
				if ((int) $station['is_regional'] === 1) {
					self::$regional_codes[$code] = true;
				}
			}
		} elseif (file_exists($stations_file)) {
			self::load_station_names_from_file($stations_file);
		}

		if (empty(self::$companies) && file_exists(trailingslashit(self::dataset_dir()) . 'company.dat')) {
			self::import_companies(trailingslashit(self::dataset_dir()) . 'company.dat');
		}
		if (empty(self::$trnsmodes) && file_exists(trailingslashit(self::dataset_dir()) . 'trnsmode.dat')) {
			self::import_trnsmodes(trailingslashit(self::dataset_dir()) . 'trnsmode.dat');
		}
	}

	private static function import_timetable_chunk(array $state) {
		self::ensure_reference_data();
		$file = $state['file'];
		$offset = isset($state['offset']) ? (int) $state['offset'] : 0;
		$skipped = isset($state['skipped']) ? (int) $state['skipped'] : 0;
		$stored = isset($state['stored']) ? (int) $state['stored'] : 0;
		$processed = 0;
		$deadline = time() + self::IMPORT_TIME_BUDGET;

		$handle = fopen($file, 'rb');
		if (!$handle) {
			throw new Exception('Timetable-bestand niet leesbaar.');
		}
		if ($offset > 0) {
			fseek($handle, $offset);
		}

		$trip = !empty($state['pending_trip']) && is_array($state['pending_trip']) ? $state['pending_trip'] : null;
		$pending_line = null;

		if ($offset > 0 && !$trip) {
			while (($line = fgets($handle)) !== false) {
				$line = rtrim($line, "\r\n");
				if ($line !== '' && $line[0] === '#') {
					$pending_line = $line;
					break;
				}
			}
		}

		$size = filesize($file);
		if (!$size) {
			$size = 1;
		}

		while (!feof($handle) && time() < $deadline && $processed < self::IMPORT_TRIP_BATCH) {
			if ($pending_line !== null) {
				$line = $pending_line;
				$pending_line = null;
			} else {
				$line = fgets($handle);
				if ($line === false) {
					break;
				}
				$line = rtrim($line, "\r\n");
			}

			if ($line === '' || $line[0] === '@') {
				continue;
			}

			$type = $line[0];
			if ($type === '#') {
				if ($trip) {
					if (self::store_trip_if_regional($trip)) {
						$stored++;
					} else {
						$skipped++;
					}
					$processed++;
				}
				$trip = self::new_trip($line);
				continue;
			}
			if (!$trip) {
				continue;
			}

			switch ($type) {
				case '%':
					$trip['header'] = self::parse_trip_header($line);
					break;
				case '-':
					$trip['footnote_ref'] = self::parse_footnote_ref($line);
					break;
				case '&':
					$trip['transport_code'] = self::parse_transport_code($line);
					break;
				case '*':
					if (!isset($trip['attributes'])) {
						$trip['attributes'] = array();
					}
					$attr = self::parse_trip_attribute($line);
					if ($attr) {
						$trip['attributes'][] = $attr;
					}
					break;
				case '>':
				case '.':
				case '+':
				case ';':
				case '<':
					$stop = self::parse_stop_line($line, $type);
					if ($stop) {
						$trip['stops'][] = $stop;
					}
					break;
				case '?':
					if (!empty($trip['stops'])) {
						$last_idx = count($trip['stops']) - 1;
						$plat_parts = array_map('trim', explode(',', substr($line, 1)));
						$arr_plat = isset($plat_parts[0]) ? substr(trim($plat_parts[0]), 0, 8) : '';
						$dep_plat = isset($plat_parts[1]) ? substr(trim($plat_parts[1]), 0, 8) : '';
						$trip['stops'][$last_idx]['arrival_platform'] = $arr_plat;
						$trip['stops'][$last_idx]['departure_platform'] = $dep_plat;
						$trip['stops'][$last_idx]['platform'] = $dep_plat !== '' ? $dep_plat : $arr_plat;
					}
					break;
			}
		}

		$finished = feof($handle);

		if ($trip && $finished) {
			if (self::store_trip_if_regional($trip)) {
				$stored++;
			} else {
				$skipped++;
			}
			$processed++;
			$trip = null;
		}

		$new_offset = ftell($handle);
		fclose($handle);

		$percent = min(99, (int) floor(($new_offset / $size) * 100));
		$state['offset'] = $new_offset;
		$state['skipped'] = $skipped;
		$state['stored'] = $stored;
		$state['finished'] = $finished;
		$state['pending_trip'] = (!$finished && $trip) ? $trip : null;

		return array(
			'state' => $state,
			'percent' => $finished ? 100 : $percent,
			'message' => $finished
				? sprintf('Import voltooid: %d ritten opgeslagen, %d overgeslagen.', $stored, $skipped)
				: sprintf('Bezig… %d ritten opgeslagen (%d%%).', $stored, $percent),
		);
	}

	private static function new_trip($line) {
		return array(
			'journey_ref' => ltrim(substr($line, 1), '#'),
			'header' => array(),
			'footnote_ref' => '',
			'transport_code' => '',
			'attributes' => array(),
			'stops' => array(),
		);
	}

	private static function parse_trip_attribute($line) {
		$parts = array_map('trim', explode(',', substr($line, 1)));
		$code = isset($parts[0]) ? trim($parts[0]) : '';
		if ($code === '') {
			return null;
		}
		return array(
			'code' => $code,
			'start_order' => isset($parts[1]) ? (int) $parts[1] : 0,
			'end_order' => isset($parts[2]) ? (int) $parts[2] : 999,
		);
	}

	private static function parse_trip_header($line) {
		$body = substr($line, 1);
		$parts = array_map('trim', explode(',', $body));

		/*
		 * Normaal staat het treinnummer in veld 2 (parts[1]) en is veld 3
		 * (parts[2], het "rijnummer") leeg. Voor sommige ritten - onder
		 * andere de 700-voorloopserie zoals 700726 - is dit omgekeerd: veld 2
		 * is dan een placeholder ("00000") en staat het daadwerkelijke
		 * treinnummer in veld 3. Zonder deze check werd zo'n rit opgeslagen
		 * met train_number "0", waardoor hij onvindbaar leek na import.
		 */
		$primary = isset($parts[1]) ? trim((string) $parts[1]) : '';
		$secondary = isset($parts[2]) ? trim((string) $parts[2]) : '';
		$primary_is_placeholder = ($primary === '' || (ctype_digit($primary) && (int) $primary === 0));
		$secondary_is_number = ($secondary !== '' && ctype_digit($secondary) && (int) $secondary !== 0);

		$train_number_source = ($primary_is_placeholder && $secondary_is_number) ? $secondary : $primary;

		return array(
			'company_code' => isset($parts[0]) ? $parts[0] : '',
			'train_number' => self::normalize_train_number($train_number_source),
			'line_code' => isset($parts[5]) ? trim((string) $parts[5]) : '',
		);
	}

	/**
	 * Normalize a train number to its canonical form without leading zeros.
	 *
	 * The IFF dataset stores train numbers in a fixed-width field, so NS
	 * trains (mostly < 10000) routinely come out as "03617" while the
	 * realtime InfoPlus DVS feed reports the same train unpadded as "3617".
	 * Arriva trains are mostly >= 10000 and therefore rarely padded, which
	 * is why this mismatch showed up as "Arriva works, NS doesn't" even
	 * though it affects any operator with train numbers below 10000.
	 * Normalizing on import (and doing the same on the realtime-daemon side)
	 * makes the exact-string match in get_realtime_delays_for_journeys() /
	 * find_next_departures_at_station() work regardless of padding.
	 */
	private static function normalize_train_number($value) {
		$value = trim((string) $value);
		if ($value !== '' && ctype_digit($value)) {
			$value = (string) (int) $value;
		}
		return $value;
	}

	private static function parse_footnote_ref($line) {
		$parts = array_map('trim', explode(',', substr($line, 1)));
		return isset($parts[0]) ? $parts[0] : '';
	}

	private static function parse_transport_code($line) {
		$parts = array_map('trim', explode(',', substr($line, 1)));
		return isset($parts[0]) ? trim($parts[0]) : '';
	}

	private static function parse_stop_line($line, $type) {
		$body = substr($line, 1);
		$parts = array_map('trim', explode(',', $body));
		$code = isset($parts[0]) ? self::normalize_station_code($parts[0]) : '';
		if ($code === '') {
			return null;
		}

		$stop = array(
			'station_code' => $code,
			'arrival_seconds' => -1,
			'departure_seconds' => -1,
			'arrival_platform' => '',
			'departure_platform' => '',
			'platform' => '',
			'pass_through' => ($type === ';'),
		);

		if ($type === '>' && isset($parts[1])) {
			$stop['departure_seconds'] = self::iff_time_to_seconds($parts[1]);
		} elseif ($type === '<' && isset($parts[1])) {
			$stop['arrival_seconds'] = self::iff_time_to_seconds($parts[1]);
		} elseif ($type === '.' && isset($parts[1])) {
			$t = self::iff_time_to_seconds($parts[1]);
			$stop['arrival_seconds'] = $t;
			$stop['departure_seconds'] = $t;
		} elseif ($type === '+' && isset($parts[1], $parts[2])) {
			$stop['arrival_seconds'] = self::iff_time_to_seconds($parts[1]);
			$stop['departure_seconds'] = self::iff_time_to_seconds($parts[2]);
		}

		return $stop;
	}

	private static function iff_time_to_seconds($value) {
		$value = preg_replace('/\D/', '', (string) $value);
		if (strlen($value) < 3) {
			return 0;
		}
		$hours = (int) substr($value, 0, -2);
		$minutes = (int) substr($value, -2);
		return ($hours * HOUR_IN_SECONDS) + ($minutes * MINUTE_IN_SECONDS);
	}

	private static function store_trip_if_regional(array $trip) {
		$stops = isset($trip['stops']) ? $trip['stops'] : array();
		if (count($stops) < 2) {
			return false;
		}

		$touches_region = false;
		foreach ($stops as $stop) {
			if (!empty($stop['pass_through'])) {
				continue;
			}
			if (self::is_regional_station($stop['station_code'])) {
				$touches_region = true;
				break;
			}
		}
		if (!$touches_region) {
			return false;
		}

		$first = $stops[0];
		$last = $stops[count($stops) - 1];
		$departure = (int) $first['departure_seconds'];
		if ($departure < 0 && (int) $first['arrival_seconds'] >= 0) {
			$departure = (int) $first['arrival_seconds'];
		}
		$arrival = (int) $last['arrival_seconds'];
		if ($arrival < 0 && (int) $last['departure_seconds'] >= 0) {
			$arrival = (int) $last['departure_seconds'];
		}
		if ($departure < 0 || $arrival < 0) {
			return false;
		}

		$company_code = isset($trip['header']['company_code']) ? $trip['header']['company_code'] : '';
		$line_code = isset($trip['header']['line_code']) ? $trip['header']['line_code'] : '';
		$train_number = isset($trip['header']['train_number']) ? (string) $trip['header']['train_number'] : '';
		$operator_name = isset(self::$companies[$company_code]) ? self::$companies[$company_code] : $company_code;
		$transport_code = trim((string) $trip['transport_code']);
		$train_type = isset(self::$trnsmodes[$transport_code]) ? self::$trnsmodes[$transport_code] : $transport_code;
		$departure_code = $first['station_code'];
		$destination_code = $last['station_code'];
		$direction = self::build_direction_metadata(
			$train_type,
			$company_code,
			$operator_name,
			$departure_code,
			$destination_code,
			$train_number,
			$line_code
		);
		$direction_ref = $direction['direction_ref'];

		$attributes = isset($trip['attributes']) ? $trip['attributes'] : array();
		$attr_codes = array();
		foreach ($attributes as $attr) {
			$attr_codes[] = $attr['code'];
		}
		$attr_string = implode(',', array_unique($attr_codes));

		global $wpdb;
		$inserted = $wpdb->insert(
			self::table('journeys'),
			array(
				'journey_ref' => $trip['journey_ref'],
				'direction_ref' => $direction_ref,
				'company_code' => $company_code,
				'train_number' => $train_number,
				'line_code' => $line_code,
				'transport_code' => $transport_code,
				'footnote_ref' => $trip['footnote_ref'],
				'attributes' => $attr_string,
				'departure_seconds' => $departure,
				'arrival_seconds' => $arrival,
			),
			array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d')
		);
		if ($inserted === false) {
			return false;
		}

		$order = 0;
		foreach ($stops as $stop) {
			if (!empty($stop['pass_through'])) {
				continue;
			}
			$arr_plat = isset($stop['arrival_platform']) ? $stop['arrival_platform'] : '';
			$dep_plat = isset($stop['departure_platform']) ? $stop['departure_platform'] : '';
			$plat = isset($stop['platform']) && $stop['platform'] !== '' ? $stop['platform'] : ($dep_plat !== '' ? $dep_plat : $arr_plat);
			$wpdb->insert(
				self::table('journey_stops'),
				array(
					'journey_ref' => $trip['journey_ref'],
					'stop_order' => $order,
					'station_code' => $stop['station_code'],
					'arrival_seconds' => (int) $stop['arrival_seconds'],
					'departure_seconds' => (int) $stop['departure_seconds'],
					'arrival_platform' => $arr_plat,
					'departure_platform' => $dep_plat,
					'platform' => $plat,
				),
				array('%s', '%d', '%s', '%d', '%d', '%s', '%s', '%s')
			);
			$order++;
		}

		return true;
	}

	private static function build_direction_metadata($train_type, $company_code, $operator_name, $departure_code, $destination_code, $train_number = '', $line_code = '') {
		$line_code = strtoupper(trim((string) $line_code));
		$departure_name = self::get_station_display_name($departure_code);
		$destination_name = self::get_station_display_name($destination_code);
		$series_key = self::series_key($company_code, $train_number, $line_code);
		$direction_bucket = self::direction_bucket($train_number);
		$grouping_key = self::direction_grouping_key($company_code, $series_key, $direction_bucket);
		return array(
			'direction_ref' => md5($grouping_key),
			'series_key' => $series_key,
			'direction_bucket' => $direction_bucket,
			'train_type' => (string) $train_type,
			'line_code' => (string) $line_code,
			'departure_name' => $departure_name,
			'destination_name' => $destination_name,
			'operator_code' => (string) $company_code,
			'operator_name' => (string) $operator_name,
			'label' => self::format_direction_label($train_type, $line_code, $departure_name, $destination_name, $operator_name),
		);
	}

	/**
	 * Build the human-readable direction label.
	 *
	 * Only a supplied line code replaces the generic train type in labels and
	 * badges; the train-series fallback is reserved for grouping and URLs.
	 */
	private static function format_direction_label($train_type, $line_code, $departure_name, $destination_name, $operator_name) {
		$line_code = strtoupper(trim((string) $line_code));
		$type_label = $line_code !== '' ? $line_code : (string) $train_type;
		return trim($type_label . ' ' . $departure_name . ' richting ' . $destination_name . ' - ' . $operator_name);
	}

	private static function direction_grouping_key($company_code, $series_key, $direction_bucket) {
		return (string) $company_code . '|' . (string) $series_key . '|' . (string) $direction_bucket;
	}

	private static function effective_line_code($line_code, $train_number) {
		$line_code = strtoupper(trim((string) $line_code));
		if ($line_code !== '') {
			return $line_code;
		}

		$digits = preg_replace('/\D/', '', (string) $train_number);
		if ($digits === '') {
			return '';
		}

		$number = (int) $digits;
		if ($number >= 100) {
			return (string) (((int) floor($number / 100)) * 100);
		}
		if ($number >= 10) {
			return (string) (((int) floor($number / 10)) * 10);
		}
		return $number > 0 ? (string) $number : '';
	}

	private static function series_key($company_code, $train_number, $line_code = '') {
		$company_code = trim((string) $company_code);
		$line_code = strtoupper(trim((string) $line_code));
		if ($line_code !== '') {
			return $company_code . '|L|' . $line_code;
		}

		$digits = preg_replace('/\D/', '', (string) $train_number);
		if ($digits === '') {
			return $company_code . '|T|' . trim((string) $train_number);
		}

		$number = (int) $digits;
		if ($number >= 100) {
			$series = (string) (((int) floor($number / 100)) * 100);
		} elseif ($number >= 10) {
			$series = (string) (((int) floor($number / 10)) * 10);
		} else {
			$series = (string) $number;
		}

		return $company_code . '|S|' . $series;
	}

	private static function direction_bucket($train_number) {
		$digits = preg_replace('/\D/', '', (string) $train_number);
		if ($digits === '') {
			return 'unknown';
		}
		return (((int) substr($digits, -1)) % 2 === 0) ? 'even' : 'odd';
	}

	private static function compact_station_name($name) {
		$name = trim((string) $name);
		if ($name === '') {
			return '';
		}
		if (strpos($name, '/') === false) {
			return $name;
		}

		$parts = preg_split('/\s*\/\s*/', $name);
		if (!$parts || count($parts) < 2) {
			return $name;
		}

		$map = array(
			'Groningen' => 'Gron.',
			'Leeuwarden' => "L'ward.",
			'Den Haag Centraal' => 'Den Haag CS',
			'Den Haag HS' => 'Den Haag HS',
			'Den Haag Laan v NOI' => 'Den Haag LvNOI',
			'Rotterdam Centraal' => "R'dam CS",
			'Amsterdam Centraal' => "A'dam CS",
			'Amsterdam Zuid' => "A'dam Zuid",
			'Schiphol Airport' => 'Schiphol',
			'Utrecht Centraal' => 'Utrecht CS',
			'Almere Centrum' => 'Almere C',
			'Lelystad Centrum' => 'Lelystad C',
			'Bad Bentheim' => 'B. Bentheim',
			'Winschoten' => 'Winsch.',
			'Groningen Europapark' => 'Gron. Europap.',
		);

		foreach ($parts as $index => $part) {
			$part = trim((string) $part);
			$parts[$index] = isset($map[$part]) ? $map[$part] : $part;
		}

		return implode('/', $parts);
	}

	private static function select_significant_terminals(array $counts, $max_items = 2, $threshold_ratio = 0.5) {
		$counts = array_filter($counts, function ($count) {
			return (int) $count > 0;
		});
		if (empty($counts)) {
			return array();
		}

		arsort($counts, SORT_NUMERIC);
		$max_count = max($counts);
		$selected = array();
		foreach ($counts as $name => $count) {
			if (count($selected) >= $max_items) {
				break;
			}
			if ((int) $count < max(1, (int) ceil($max_count * $threshold_ratio))) {
				continue;
			}
			$selected[] = (string) $name;
		}

		if (empty($selected)) {
			$selected[] = (string) key($counts);
		}

		return $selected;
	}

	private static function reassign_journey_direction_refs() {
		global $wpdb;

		$journeys = $wpdb->get_results('SELECT journey_ref, company_code, train_number, line_code, transport_code FROM ' . self::table('journeys'), ARRAY_A);
		if (empty($journeys)) {
			return;
		}

		$stops = $wpdb->get_results(
			'SELECT journey_ref, station_code, stop_order FROM ' . self::table('journey_stops') . ' ORDER BY journey_ref ASC, stop_order ASC',
			ARRAY_A
		);
		if (empty($stops)) {
			return;
		}

		$endpoints = array();
		foreach ($stops as $stop) {
			$journey_ref = (string) $stop['journey_ref'];
			if (!isset($endpoints[$journey_ref])) {
				$endpoints[$journey_ref] = array(
					'first' => (string) $stop['station_code'],
					'last' => (string) $stop['station_code'],
				);
				continue;
			}
			$endpoints[$journey_ref]['last'] = (string) $stop['station_code'];
		}

		foreach ($journeys as $journey) {
			$journey_ref = (string) $journey['journey_ref'];
			if (empty($endpoints[$journey_ref]['first']) || empty($endpoints[$journey_ref]['last'])) {
				continue;
			}

			$company_code = isset($journey['company_code']) ? (string) $journey['company_code'] : '';
			$operator_name = isset(self::$companies[$company_code]) ? self::$companies[$company_code] : $company_code;
			$train_number = isset($journey['train_number']) ? (string) $journey['train_number'] : '';
			$line_code = isset($journey['line_code']) ? (string) $journey['line_code'] : '';
			$transport_code = trim((string) $journey['transport_code']);
			$train_type = isset(self::$trnsmodes[$transport_code]) ? self::$trnsmodes[$transport_code] : $transport_code;
			$direction = self::build_direction_metadata(
				$train_type,
				$company_code,
				$operator_name,
				$endpoints[$journey_ref]['first'],
				$endpoints[$journey_ref]['last'],
				$train_number,
				$line_code
			);

			$wpdb->update(
				self::table('journeys'),
				array('direction_ref' => $direction['direction_ref']),
				array('journey_ref' => $journey_ref),
				array('%s'),
				array('%s')
			);
		}
	}

	private static function finalize_directions() {
		global $wpdb;
		$wpdb->query('DELETE FROM ' . self::table('directions'));
		self::load_runtime_maps();

		$direction_refs = $wpdb->get_col('SELECT DISTINCT direction_ref FROM ' . self::table('journeys'));
		$insert_rows = array();
		foreach ($direction_refs as $direction_ref) {
			$samples = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::table('journeys') . ' WHERE direction_ref = %s ORDER BY departure_seconds ASC',
					$direction_ref
				),
				ARRAY_A
			);
			if (empty($samples)) {
				continue;
			}
			$departure_names = array();
			$journey_sequences = array();
			$journey_stop_counts = array();
			foreach ($samples as $family_journey) {
				$journey_stops = $wpdb->get_results(
					$wpdb->prepare(
						'
						SELECT station_code, stop_order
						FROM ' . self::table('journey_stops') . '
						WHERE journey_ref = %s
						ORDER BY stop_order ASC
						',
						$family_journey['journey_ref']
					),
					ARRAY_A
				);
				if (empty($journey_stops)) {
					continue;
				}
				$first_stop = reset($journey_stops);
				$departure_names[] = self::get_station_display_name((string) $first_stop['station_code']);
				$journey_stop_counts[(string) $family_journey['journey_ref']] = count($journey_stops);
				$journey_sequences[] = array_values(
					array_map(
						function ($stop) {
							return (string) $stop['station_code'];
						},
						$journey_stops
					)
				);
			}
			usort(
				$samples,
				function ($a, $b) use ($journey_stop_counts) {
					$a_count = isset($journey_stop_counts[(string) $a['journey_ref']]) ? (int) $journey_stop_counts[(string) $a['journey_ref']] : 0;
					$b_count = isset($journey_stop_counts[(string) $b['journey_ref']]) ? (int) $journey_stop_counts[(string) $b['journey_ref']] : 0;
					if ($a_count !== $b_count) {
						return $b_count - $a_count;
					}
					return ((int) $a['departure_seconds']) - ((int) $b['departure_seconds']);
				}
			);
			$sample = $samples[0];
			$departure_counts = array();
			$destination_counts = array();
			foreach ($journey_sequences as $sequence) {
				if (empty($sequence)) {
					continue;
				}
				$departure_name = self::get_station_display_name((string) reset($sequence));
				$destination_name = self::get_station_display_name((string) end($sequence));
				if (!isset($departure_counts[$departure_name])) {
					$departure_counts[$departure_name] = 0;
				}
				if (!isset($destination_counts[$destination_name])) {
					$destination_counts[$destination_name] = 0;
				}
				$departure_counts[$departure_name]++;
				$destination_counts[$destination_name]++;
			}
			$company_code = (string) $sample['company_code'];
			$operator_name = isset(self::$companies[$company_code]) ? self::$companies[$company_code] : $company_code;
			$departure_code = (string) $wpdb->get_var(
				$wpdb->prepare(
					'
					SELECT station_code
					FROM ' . self::table('journey_stops') . '
					WHERE journey_ref = %s
					ORDER BY stop_order ASC
					LIMIT 1
					',
					$sample['journey_ref']
				)
			);
			$destination_code = (string) $wpdb->get_var(
				$wpdb->prepare(
					'
					SELECT station_code
					FROM ' . self::table('journey_stops') . '
					WHERE journey_ref = %s
					ORDER BY stop_order DESC
					LIMIT 1
					',
					$sample['journey_ref']
				)
			);
			$transport_code = trim((string) $sample['transport_code']);
			$train_type = isset(self::$trnsmodes[$transport_code]) ? self::$trnsmodes[$transport_code] : $transport_code;
			$train_number = isset($sample['train_number']) ? (string) $sample['train_number'] : '';
			$line_code = isset($sample['line_code']) ? (string) $sample['line_code'] : '';
			$direction = self::build_direction_metadata($train_type, $company_code, $operator_name, $departure_code, $destination_code, $train_number, $line_code);
			$line_code = $direction['line_code'];
			$departure_names = self::select_significant_terminals($departure_counts);
			$destination_names = self::select_significant_terminals($destination_counts);
			if (empty($departure_names)) {
				$departure_names[] = $direction['departure_name'];
			}
			if (empty($destination_names)) {
				$destination_names[] = $direction['destination_name'];
			}
			$departure_label = self::compact_station_name(implode('/', $departure_names));
			$destination_label = self::compact_station_name(implode('/', $destination_names));
			$direction['departure_name'] = implode('/', $departure_names);
			$direction['destination_name'] = implode('/', $destination_names);
			$direction['label'] = self::format_direction_label($train_type, $line_code, $departure_label, $destination_label, $operator_name);
			$sort_key = 0;
			$insert_rows[] = array(
				'direction_ref' => $direction_ref,
				'series_key' => $direction['series_key'],
				'direction_bucket' => $direction['direction_bucket'],
				'train_type' => $direction['train_type'],
				'line_code' => $line_code,
				'departure_name' => $direction['departure_name'],
				'destination_name' => $direction['destination_name'],
				'operator_code' => $direction['operator_code'],
				'operator_name' => $direction['operator_name'],
				'label' => $direction['label'],
				'sort_key' => $sort_key,
			);
		}

		$table = self::table('directions');
		foreach ($insert_rows as $row) {
			$wpdb->replace(
				$table,
				array(
					'direction_ref' => $row['direction_ref'],
					'series_key' => $row['series_key'],
					'direction_bucket' => $row['direction_bucket'],
					'train_type' => $row['train_type'],
					'line_code' => $row['line_code'],
					'departure_name' => $row['departure_name'],
					'destination_name' => $row['destination_name'],
					'operator_code' => $row['operator_code'],
					'operator_name' => $row['operator_name'],
					'label' => $row['label'],
					'sort_key' => (int) $row['sort_key'],
				),
				array('%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d')
			);
		}
	}

	private static function parse_delivery_header($file) {
		if (!file_exists($file)) {
			return null;
		}
		$line = '';
		$handle = self::open_dat_file($file);
		while (($line = fgets($handle)) !== false) {
			if ($line !== '' && $line[0] === '@') {
				break;
			}
		}
		fclose($handle);
		if ($line === '' || $line[0] !== '@') {
			return null;
		}
		$parts = array_map('trim', explode(',', substr($line, 1)));
		if (count($parts) < 3) {
			return null;
		}
		return array(
			'from' => self::iff_date_to_iso($parts[1]),
			'to' => self::iff_date_to_iso($parts[2]),
		);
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

	private static function open_dat_file($file) {
		if (!file_exists($file)) {
			throw new Exception('Bestand niet gevonden: ' . wp_basename($file));
		}
		$handle = fopen($file, 'rb');
		if (!$handle) {
			throw new Exception('Bestand niet leesbaar: ' . wp_basename($file));
		}
		return $handle;
	}

	private static function bulk_upsert($table_suffix, array $columns, array $rows, array $int_columns = array(), $chunk_size = 200) {
		global $wpdb;
		if (empty($rows)) {
			return;
		}
		$table = self::table($table_suffix);
		$column_sql = '`' . implode('`,`', $columns) . '`';
		$update_columns = array();
		foreach ($columns as $column) {
			$update_columns[] = '`' . $column . '` = VALUES(`' . $column . '`)';
		}
		$update_sql = implode(', ', $update_columns);

		foreach (array_chunk($rows, $chunk_size) as $chunk) {
			$value_groups = array();
			foreach ($chunk as $row) {
				$values = array();
				foreach ($columns as $column) {
					$value = isset($row[$column]) ? $row[$column] : '';
					if (in_array($column, $int_columns, true)) {
						$values[] = (string) (int) $value;
					} else {
						$values[] = "'" . esc_sql((string) $value) . "'";
					}
				}
				$value_groups[] = '(' . implode(',', $values) . ')';
			}
			$sql = "INSERT INTO {$table} ({$column_sql}) VALUES " . implode(',', $value_groups) . " ON DUPLICATE KEY UPDATE {$update_sql}";
			$wpdb->query($sql);
		}
	}

	/**
	 * Verwijdert alle geüploade bestanden, importstatus en databaseregels.
	 */
	public static function purge_all_import_data() {
		self::delete_directory(self::dataset_dir());
		delete_option(self::OPTION_IMPORT_STATE);
		delete_option(self::OPTION_IMPORT_INFO);
		delete_option(self::OPTION_DIRECTION_SIGNATURE);
		self::$station_names = array();
		self::$regional_codes = array();
		self::$companies = array();
		self::$trnsmodes = array();
		self::clear_tables();
	}

	public static function is_data_available() {
		global $wpdb;
		$table = self::table('journeys');
		return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
	}

	private static function ensure_direction_signature_current() {
		if (!self::is_data_available()) {
			return;
		}
		$current = (int) get_option(self::OPTION_DIRECTION_SIGNATURE, 0);
		if ($current >= self::DIRECTION_SIGNATURE_VERSION) {
			return;
		}
		self::ensure_reference_data();
		self::reassign_journey_direction_refs();
		self::finalize_directions();
		update_option(self::OPTION_DIRECTION_SIGNATURE, self::DIRECTION_SIGNATURE_VERSION, false);
	}

	/**
	 * Load station-specific InfoPlus compositions for the departures about to be shown.
	 */
	private static function get_train_composition_map_for_departures(array $candidates, $station_code) {
		global $wpdb;

		$table = $wpdb->prefix . 'ovhi_train_compositions';
		$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
		if ($table_exists !== $table) {
			return array();
		}

		$groups = array();
		foreach ($candidates as $candidate) {
			$service_date = isset($candidate['service_date']) ? trim((string) $candidate['service_date']) : '';
			$train_number = isset($candidate['row']['train_number'])
				? self::normalize_train_number($candidate['row']['train_number'])
				: '';
			if ($service_date === '' || $train_number === '') {
				continue;
			}
			if (!isset($groups[$service_date])) {
				$groups[$service_date] = array();
			}
			$groups[$service_date][$train_number] = true;
		}

		$composition_map = array();
		foreach ($groups as $service_date => $train_numbers) {
			$train_numbers = array_keys($train_numbers);
			$placeholders = implode(',', array_fill(0, count($train_numbers), '%s'));
			$params = array_merge(
				array($service_date, strtolower(trim((string) $station_code))),
				$train_numbers
			);
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT train_number, composition_json
					FROM $table
					WHERE service_date = %s AND station_code = %s
						AND train_number IN ($placeholders)",
					$params
				),
				ARRAY_A
			);
			if ($rows === null && !empty($wpdb->last_error)) {
				error_log('OV Trein Dienstregeling: kon InfoPlus-treinsamenstelling niet ophalen: ' . $wpdb->last_error);
				continue;
			}
			foreach ((array) $rows as $row) {
				$train_number = self::normalize_train_number(isset($row['train_number']) ? $row['train_number'] : '');
				$stored_data = isset($row['composition_json']) ? json_decode($row['composition_json'], true) : null;
				if ($train_number === '' || !is_array($stored_data)) {
					continue;
				}

				// Recent daemon versions save InfoPlus metadata beside the units.
				// Continue to accept the original list-only JSON rows.
				$is_snapshot = isset($stored_data['units']) && is_array($stored_data['units']);
				$composition_map[$service_date . '|' . $train_number] = array(
					'units' => $is_snapshot ? $stored_data['units'] : $stored_data,
					'train_type' => $is_snapshot && !empty($stored_data['train_type']) ? trim((string) $stored_data['train_type']) : '',
					'train_type_code' => $is_snapshot && !empty($stored_data['train_type_code']) ? trim((string) $stored_data['train_type_code']) : '',
					'line_code' => $is_snapshot && !empty($stored_data['line_code']) ? trim((string) $stored_data['line_code']) : '',
				);
			}
		}

		return $composition_map;
	}

	/**
	 * Load InfoPlus composition snapshots at each journey's next expected station.
	 */
	private static function get_train_presentation_map_for_schedule(array $journeys, $service_date, array $station_codes_by_journey) {
		global $wpdb;

		$table = $wpdb->prefix . 'ovhi_train_compositions';
		$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
		if ($table_exists !== $table) {
			return array();
		}

		$train_numbers = array();
		foreach ($journeys as $journey) {
			$train_number = isset($journey['train_number']) ? self::normalize_train_number($journey['train_number']) : '';
			if ($train_number !== '') {
				$train_numbers[$train_number] = true;
			}
		}
		$train_numbers = array_keys($train_numbers);
		if (empty($train_numbers) || trim((string) $service_date) === '') {
			return array();
		}

		$journeys_by_train_number = array();
		foreach ($journeys as $journey) {
			$journey_ref = isset($journey['journey_ref']) ? trim((string) $journey['journey_ref']) : '';
			$train_number = isset($journey['train_number']) ? self::normalize_train_number($journey['train_number']) : '';
			if ($journey_ref === '' || $train_number === '' || empty($station_codes_by_journey[$journey_ref])) {
				continue;
			}
			$journeys_by_train_number[$train_number][$journey_ref] = strtolower(trim((string) $station_codes_by_journey[$journey_ref]));
		}
		if (empty($journeys_by_train_number)) {
			return array();
		}
		$train_numbers = array_keys($journeys_by_train_number);

		$placeholders = implode(',', array_fill(0, count($train_numbers), '%s'));
		$params = array_merge(array(trim((string) $service_date)), $train_numbers);
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT train_number, station_code, composition_json, updated_at
				FROM $table
				WHERE service_date = %s AND train_number IN ($placeholders)
				ORDER BY updated_at DESC",
				$params
			),
			ARRAY_A
		);
		if ($rows === null && !empty($wpdb->last_error)) {
			error_log('OV Trein Dienstregeling: kon InfoPlus-treinpresentaties niet ophalen: ' . $wpdb->last_error);
			return array();
		}

		$presentations = array();
		foreach ((array) $rows as $row) {
			$train_number = self::normalize_train_number(isset($row['train_number']) ? $row['train_number'] : '');
			$station_code = isset($row['station_code']) ? strtolower(trim((string) $row['station_code'])) : '';
			$stored_data = isset($row['composition_json']) ? json_decode($row['composition_json'], true) : null;
			if ($train_number === '' || !isset($journeys_by_train_number[$train_number]) || !is_array($stored_data)) {
				continue;
			}

			$is_snapshot = isset($stored_data['units']) && is_array($stored_data['units']);
			foreach ($journeys_by_train_number[$train_number] as $journey_ref => $expected_station_code) {
				if ($station_code !== $expected_station_code || isset($presentations[$journey_ref])) {
					continue;
				}
				$presentations[$journey_ref] = array(
					'units' => $is_snapshot ? $stored_data['units'] : $stored_data,
					'train_type' => $is_snapshot && !empty($stored_data['train_type']) ? trim((string) $stored_data['train_type']) : '',
					'train_type_code' => $is_snapshot && !empty($stored_data['train_type_code']) ? trim((string) $stored_data['train_type_code']) : '',
					'station_code' => $station_code,
				);
			}
		}

		return $presentations;
	}

	private static function get_next_train_composition_point(array $journey, array $stops, array $times, array $realtime_delays, $service_date) {
		$journey_ref = isset($journey['journey_ref']) ? (string) $journey['journey_ref'] : '';
		$now_ts = (new DateTimeImmutable('now', wp_timezone()))->getTimestamp();
		$last_valid_point = null;

		foreach ($stops as $stop) {
			$station_code = isset($stop['station_code']) ? trim((string) $stop['station_code']) : '';
			$key = $journey_ref . '|' . $station_code;
			$cell = isset($times[$key]) ? $times[$key] : array();
			$arrival_time = isset($cell['arrival']) ? trim((string) $cell['arrival']) : '';
			$departure_time = isset($cell['departure']) ? trim((string) $cell['departure']) : '';
			if ($station_code === '' || ($arrival_time === '' && $departure_time === '')) {
				continue;
			}

			$arrival_ts = $arrival_time !== '' ? self::time_str_to_seconds_timestamp($arrival_time, $service_date) : null;
			$departure_ts = $departure_time !== '' ? self::time_str_to_seconds_timestamp($departure_time, $service_date) : null;
			$delay_key = $journey_ref . '|' . strtolower($station_code);
			$delay_info = isset($realtime_delays[$delay_key])
				? $realtime_delays[$delay_key]
				: self::get_delay_info_for_journey($realtime_delays, $journey_ref, $station_code);
			$delay_info = self::filter_stale_delay_info($delay_info, $cell, $service_date);
			$delay_seconds = $delay_info ? (int) $delay_info['delay_seconds'] : 0;

			$reference_ts = $departure_ts !== null ? $departure_ts : $arrival_ts;
			$offset_seconds = $delay_seconds;
			if ($delay_info && !empty($delay_info['expected_time']) && $reference_ts !== null) {
				try {
					$expected_ts = (new DateTimeImmutable((string) $delay_info['expected_time'], wp_timezone()))->getTimestamp();
					$offset_seconds = $expected_ts - $reference_ts;
				} catch (Exception $exception) {
					// Use the feed's delay when its expected-time value is malformed.
				}
			}
			if ($arrival_ts !== null) {
				$arrival_ts += $offset_seconds;
			}
			if ($departure_ts !== null) {
				$departure_ts += $offset_seconds;
			}

			$has_event_cancellations = $delay_info && (
				!empty($delay_info['arrival_cancelled']) ||
				!empty($delay_info['departure_cancelled'])
			);
			$whole_stop_cancelled = $delay_info && !empty($delay_info['is_cancelled']) && !$has_event_cancellations;
			$arrival_cancelled = $whole_stop_cancelled || ($delay_info && !empty($delay_info['arrival_cancelled']));
			$departure_cancelled = $whole_stop_cancelled || ($delay_info && !empty($delay_info['departure_cancelled']));

			$arrival_is_next = $arrival_ts !== null && $arrival_ts >= $now_ts && !$arrival_cancelled;
			$departure_is_next = $departure_ts !== null && $departure_ts >= $now_ts && !$departure_cancelled;
			if (!$arrival_is_next && !$departure_is_next) {
				if ($departure_ts !== null && !$departure_cancelled) {
					$last_valid_point = array('station_code' => $station_code, 'timestamp' => (int) $departure_ts);
				} elseif ($arrival_ts !== null && !$arrival_cancelled) {
					$last_valid_point = array('station_code' => $station_code, 'timestamp' => (int) $arrival_ts);
				}
				continue;
			}

			$timestamp = $departure_is_next ? $departure_ts : $arrival_ts;
			return array(
				'station_code' => $station_code,
				'timestamp' => (int) $timestamp,
			);
		}

		return $last_valid_point !== null ? $last_valid_point : array('station_code' => '', 'timestamp' => 0);
	}

	/**
	 * Eerstvolgende treinvertrekken op een station (voor koppeling met OV Halte Importer).
	 *
	 * @return array<int, array{public_code:string,colour:string,text_colour:string,destination:string,departures:array,schedule_url:string,composition:array}>
	 */
	public static function find_next_departures_at_station($station_code, $limit = 2, $schedule_base_url = '') {
		global $wpdb;

		if (!self::is_data_available()) {
			return array();
		}

		$station_code = strtolower(trim((string) $station_code));
		$limit = max(1, (int) $limit);
		if ($station_code === '') {
			return array();
		}

		list($dataset_from, $dataset_to) = self::get_delivery_range();
		if ($dataset_from === '' || $dataset_to === '') {
			return array();
		}

		$window = self::current_operational_window();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'
				SELECT j.journey_ref, j.train_number, j.direction_ref, j.footnote_ref, js.departure_seconds, js.arrival_seconds, js.stop_order, js.departure_platform, js.platform, js.arrival_platform,
					d.train_type, d.line_code, d.destination_name, d.label
				FROM ' . self::table('journey_stops') . ' js
				INNER JOIN ' . self::table('journeys') . ' j ON j.journey_ref = js.journey_ref
				LEFT JOIN ' . self::table('directions') . ' d ON d.direction_ref = j.direction_ref
				WHERE js.station_code = %s
					AND EXISTS (
						SELECT 1
						FROM ' . self::table('journey_stops') . ' next_js
						WHERE next_js.journey_ref = js.journey_ref
							AND next_js.stop_order > js.stop_order
					)
				',
				$station_code
			),
			ARRAY_A
		);
		$rows = (array) $rows;

		$footnotes_cache = array();
		$footnote_refs = array();
		foreach ($rows as $row) {
			$footnote_ref = isset($row['footnote_ref']) ? trim((string) $row['footnote_ref']) : '';
			if ($footnote_ref !== '') {
				$footnote_refs[$footnote_ref] = true;
			}
		}
		if (!empty($footnote_refs)) {
			$footnote_refs = array_keys($footnote_refs);
			$placeholders = implode(',', array_fill(0, count($footnote_refs), '%s'));
			$footnote_rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::table('footnotes') . ' WHERE footnote_ref IN (' . $placeholders . ')',
					$footnote_refs
				),
				ARRAY_A
			);
			foreach ((array) $footnote_rows as $footnote_row) {
				$footnote_ref = isset($footnote_row['footnote_ref']) ? trim((string) $footnote_row['footnote_ref']) : '';
				if ($footnote_ref !== '') {
					$footnotes_cache[$footnote_ref] = $footnote_row;
				}
			}
		}

		$candidates = array();
		foreach ($rows as $row) {
			$footnote_ref = isset($row['footnote_ref']) ? trim((string) $row['footnote_ref']) : '';

			$departure_seconds = (int) $row['departure_seconds'];
			if ($departure_seconds < 0) {
				$departure_seconds = (int) $row['arrival_seconds'];
			}
			if ($departure_seconds < 0) {
				continue;
			}

			$from_date = max($window['start_date'], $dataset_from);
			$to_date = min($window['end_date'], $dataset_to);
			if ($from_date > $to_date) {
				continue;
			}

			$date = new DateTimeImmutable($from_date . ' 00:00:00', $window['timezone']);
			$end = new DateTimeImmutable($to_date . ' 00:00:00', $window['timezone']);
			while ($date <= $end) {
				$service_date = $date->format('Y-m-d');
				$footnote = $footnote_ref !== '' && isset($footnotes_cache[$footnote_ref]) ? $footnotes_cache[$footnote_ref] : null;
				if ($footnote_ref === '' || ($footnote && self::footnote_matches_date($footnote, $service_date, $dataset_from))) {
					$candidate = $date->modify('+' . $departure_seconds . ' seconds');
					if ($departure_seconds < 5 * HOUR_IN_SECONDS) {
						$candidate = $candidate->modify('+1 day');
					}
					if ($candidate > $window['now'] && $candidate >= $window['start'] && $candidate < $window['end']) {
						$candidates[$candidate->getTimestamp() . '|' . $row['journey_ref']] = array(
							'time' => $candidate,
							'row' => $row,
							'service_date' => $service_date,
						);
					}
				}
				$date = $date->modify('+1 day');
			}
		}

		// Fetch realtime delays for candidate train journeys at this station
		$lookup_journey_refs = array();
		$scheduled_refs_by_lookup = array();
		$replacement_refs_by_lookup = array();
		$scheduled_number_counts = array();
		$scheduled_numbers = array();
		foreach ($candidates as $candidate) {
			$row = isset($candidate['row']) ? $candidate['row'] : array();
			$train_number = self::normalize_train_number(isset($row['train_number']) ? $row['train_number'] : '');
			if ($train_number !== '') {
				$scheduled_numbers[$train_number] = true;
				$scheduled_number_counts[$train_number] = isset($scheduled_number_counts[$train_number]) ? $scheduled_number_counts[$train_number] + 1 : 1;
			}
		}
		foreach ($candidates as $candidate) {
			$row = isset($candidate['row']) ? $candidate['row'] : array();
			$scheduled_ref = isset($row['journey_ref']) ? trim((string) $row['journey_ref']) : '';
			if ($scheduled_ref === '') {
				continue;
			}
			$refs = array($scheduled_ref);
			if (!empty($row['train_number'])) {
				$refs[] = trim((string) $row['train_number']);
			}
			foreach (array_values(array_unique(array_filter($refs, 'strlen'))) as $ref) {
				$lookup_journey_refs[] = $ref;
				if (!isset($scheduled_refs_by_lookup[$ref])) {
					$scheduled_refs_by_lookup[$ref] = array();
				}
				$scheduled_refs_by_lookup[$ref][] = $scheduled_ref;
			}
			$train_number = self::normalize_train_number(isset($row['train_number']) ? $row['train_number'] : '');
			if ($train_number === '' || $scheduled_number_counts[$train_number] !== 1) {
				continue;
			}
			foreach (self::get_replacement_train_number_variants($train_number) as $replacement_number) {
				if (isset($scheduled_numbers[$replacement_number])) {
					continue;
				}
				$lookup_journey_refs[] = $replacement_number;
				$scheduled_refs_by_lookup[$replacement_number][] = $scheduled_ref;
				$replacement_refs_by_lookup[$replacement_number][$scheduled_ref] = true;
			}
		}
		$lookup_journey_refs = array_values(array_unique($lookup_journey_refs));
		$delays = array();
		$realtime_table = $wpdb->prefix . 'ovhi_realtime_delays';

		// Check if table exists before querying
		if (!empty($lookup_journey_refs) && (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table))) {
			$realtime_columns = $wpdb->get_col("DESCRIBE $realtime_table", 0);
			$has_event_columns = in_array('arrival_cancelled', (array) $realtime_columns, true) && in_array('departure_cancelled', (array) $realtime_columns, true);
			$event_select = $has_event_columns ? 'arrival_cancelled, departure_cancelled' : 'NULL AS arrival_cancelled, NULL AS departure_cancelled';
			$j_placeholders = implode(',', array_fill(0, count($lookup_journey_refs), '%s'));
			$station_ref_codes = array_values(array_unique(array(
				$station_code,
				strtoupper($station_code),
				'NL:Q:' . strtoupper($station_code),
			)));
			$s_placeholders = implode(',', array_fill(0, count($station_ref_codes), '%s'));
			$two_hours_ago = gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS));
			$params_query = array_merge($lookup_journey_refs, $station_ref_codes, array($two_hours_ago));
			$delay_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, is_extra_train, change_type, planned_platform, actual_platform, platform_changed, $event_select FROM $realtime_table WHERE journey_ref IN ($j_placeholders) AND stop_code IN ($s_placeholders) AND updated_at >= %s",
					$params_query
				),
				ARRAY_A
			);
			if (!empty($delay_rows)) {
				foreach ($delay_rows as $d_row) {
					$d_row = self::sanitize_realtime_station_cancellation($d_row);
					$source_ref = trim((string) $d_row['journey_ref']);
					$is_replacement = isset($replacement_refs_by_lookup[$source_ref]);
					if ($is_replacement) {
						continue;
					}
					$matched_refs = isset($scheduled_refs_by_lookup[$source_ref]) ? array_values(array_unique($scheduled_refs_by_lookup[$source_ref])) : array($source_ref);
					if (count($matched_refs) > 1) {
						$matched_refs = in_array($source_ref, $matched_refs, true) ? array($source_ref) : array();
					}
					$st_clean = strtolower(trim((string) $d_row['stop_code']));
					foreach ($matched_refs as $matched_ref) {
						$scheduled_candidate = null;
						foreach ($candidates as $candidate) {
							if ((string) $candidate['row']['journey_ref'] === (string) $matched_ref) {
								$scheduled_candidate = $candidate;
								break;
							}
						}
						if ($is_replacement && $scheduled_candidate !== null && !empty($d_row['service_date']) && (string) $d_row['service_date'] !== (string) $scheduled_candidate['service_date']) {
							continue;
						}
						$delay_row = $d_row;
						if ($delay_row['arrival_cancelled'] === null && $delay_row['departure_cancelled'] === null) {
							if ((int) $delay_row['change_type'] === 32) {
								$delay_row['arrival_cancelled'] = 0;
								$delay_row['departure_cancelled'] = 1;
							} elseif ((int) $delay_row['change_type'] === 39) {
								$delay_row['arrival_cancelled'] = 1;
								$delay_row['departure_cancelled'] = 0;
							}
						}
						$delay_row['is_replacement'] = $is_replacement;
						$key = $matched_ref . '|' . $st_clean;
						if (!isset($delays[$key]) || $is_replacement) {
							$delays[$key] = $delay_row;
						}
						$stop_code_variants = array($st_clean);
						if (preg_match('/^nl:q:(\d+)$/i', $st_clean, $m)) {
							$stop_code_variants[] = $m[1];
						} elseif (preg_match('/^\d+$/', $st_clean)) {
							$stop_code_variants[] = 'nl:q:' . $st_clean;
						}
						foreach (array_unique($stop_code_variants) as $stop_code_variant) {
							$variant_key = $matched_ref . '|' . $stop_code_variant;
							if (!isset($delays[$variant_key]) || $is_replacement) {
								$delays[$variant_key] = $delay_row;
							}
						}
					}
				}
			}
		}

		// Build processed_candidates from scheduled candidates with realtime delay info
		$processed_candidates = array();
		foreach ($candidates as $cand_key => $candidate) {
			$j_ref = (string) $candidate['row']['journey_ref'];
			$delay_info = self::get_delay_info_for_journey($delays, $j_ref, $station_code);
			$delay_seconds = $delay_info ? (int) $delay_info['delay_seconds'] : 0;
			$is_cancelled  = $delay_info ? (!empty($delay_info['is_cancelled']) || !empty($delay_info['departure_cancelled'])) : false;

			$scheduled_time = $candidate['time'];
			$actual_time = $scheduled_time;
			if ($delay_info && !empty($delay_info['is_replacement']) && !empty($delay_info['expected_time'])) {
				try {
					$actual_time = new DateTimeImmutable((string) $delay_info['expected_time'], wp_timezone());
					$scheduled_time = $actual_time->modify(($delay_seconds < 0 ? '+' : '-') . abs($delay_seconds) . ' seconds');
				} catch (Exception $e) {
					$actual_time = $scheduled_time->modify('+' . max(0, $delay_seconds) . ' seconds');
				}
			} elseif ($delay_seconds > 0) {
				$actual_time = $scheduled_time->modify('+' . $delay_seconds . ' seconds');
			}

			// If cancelled, remove 5 minutes (300 seconds) after original scheduled time
			if ($is_cancelled && time() >= ($scheduled_time->getTimestamp() + 300)) {
				continue;
			}

			$processed_candidates[] = array(
				'sort_ts'        => $actual_time->getTimestamp(),
				'scheduled_time' => $scheduled_time,
				'actual_time'    => $actual_time,
				'delay_seconds'  => $delay_seconds,
				'is_cancelled'   => $is_cancelled,
				'row'            => $candidate['row'],
				'service_date'   => $candidate['service_date'],
				'delay_info'     => $delay_info,
			);
		}

		// Fetch realtime extra / replacement trains (e.g. 300-series prefix) from wp_ovhi_realtime_delays
		if ((bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table))) {
			$extra_columns = $wpdb->get_col("DESCRIBE $realtime_table", 0);
			$extra_departure_cancel_select = in_array('departure_cancelled', (array) $extra_columns, true) ? 'departure_cancelled' : 'NULL AS departure_cancelled';
			$two_hours_ago = gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS));
			$st_code_lower = strtolower($station_code);
			$extra_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, is_extra_train, change_type, planned_platform, actual_platform, platform_changed, updated_at, $extra_departure_cancel_select FROM $realtime_table WHERE (stop_code = %s OR stop_code = %s) AND updated_at >= %s AND expected_time IS NOT NULL AND expected_time <> ''",
					$st_code_lower,
					'NL:Q:' . strtoupper($st_code_lower),
					$two_hours_ago
				),
				ARRAY_A
			);

			if (!empty($extra_rows)) {
				foreach ($extra_rows as $erow) {
					$jref = trim((string) $erow['journey_ref']);
					$is_extra = self::is_realtime_extra_train_row($erow);
					$base_num = self::extract_base_train_number($jref);
					if ($base_num === null) {
						foreach (self::get_realtime_journey_ref_variants($jref) as $ref_variant) {
							$base_num = self::extract_base_train_number($ref_variant);
							if ($base_num !== null) {
								break;
							}
						}
					}
					if (!empty($is_extra) && $base_num !== null && $base_num !== $jref) {
						$service_date = isset($erow['service_date']) ? trim((string) $erow['service_date']) : '';
						if ($service_date !== '' && $service_date !== $window['start_date'] && $service_date !== $window['end_date']) {
							continue;
						}
						$base_info = $wpdb->get_row(
							$wpdb->prepare(
								'SELECT j.direction_ref, d.train_type, d.line_code, d.destination_name FROM ' . self::table('journeys') . ' j LEFT JOIN ' . self::table('directions') . ' d ON d.direction_ref = j.direction_ref WHERE j.train_number = %s OR TRIM(LEADING \'0\' FROM j.train_number) = %s LIMIT 1',
								ltrim((string) $base_num, '0'),
								ltrim((string) $base_num, '0')
							),
							ARRAY_A
						);
						if (!$base_info) {
							continue;
						}

						$train_type = !empty($base_info['train_type']) ? $base_info['train_type'] : 'Intercity';
						$line_code = !empty($base_info['line_code']) ? strtoupper(trim($base_info['line_code'])) : '';
						$dest_name = !empty($base_info['destination_name']) ? $base_info['destination_name'] : '';

						$exp_time_str = !empty($erow['expected_time']) ? $erow['expected_time'] : '';
						if ($exp_time_str !== '') {
							try {
								$dt = new DateTimeImmutable($exp_time_str, wp_timezone());
								$ts = $dt->getTimestamp();
							} catch (Exception $e) {
								$ts = 0;
							}
						} else {
							$ts = time();
						}
						if ($ts < $window['start']->getTimestamp() || $ts >= $window['end']->getTimestamp()) {
							continue;
						}
						$is_canc = !empty($erow['is_cancelled']) || !empty($erow['departure_cancelled']);
						$cutoff_sec = $is_canc ? 300 : 60;

						if ($ts && time() < ($ts + $cutoff_sec)) {
							$delay_sec = (int) $erow['delay_seconds'];
							$dt = (new DateTimeImmutable('@' . $ts))->setTimezone(wp_timezone());
							$scheduled_dt = $dt->modify(($delay_sec < 0 ? '+' : '-') . abs($delay_sec) . ' seconds');
							$dest_display = $dest_name !== '' ? trim(($line_code !== '' ? $line_code . ' ' : '') . 'richting ' . $dest_name) : 'Trein';
							$dest_display .= ' <span class="ov-extra-train-badge" style="background-color: #003082; color: #ffffff; padding: 2px 6px; border-radius: 3px; font-size: 11px; font-weight: bold; margin-left: 6px; display: inline-block;">Extra trein ' . esc_html($jref) . '</span>';

							$processed_candidates[] = array(
								'sort_ts' => $ts,
								'scheduled_time' => $scheduled_dt,
								'actual_time' => $dt,
								'delay_seconds' => $delay_sec,
								'is_cancelled' => $is_canc,
								'row' => array(
									'journey_ref' => $jref,
									'train_number' => $jref,
									'train_type' => $train_type,
									'line_code' => $line_code,
									'destination_name' => $dest_name,
									'direction_ref' => !empty($base_info['direction_ref']) ? $base_info['direction_ref'] : '',
									'is_extra_train' => true,
									'dest_display' => $dest_display,
									'planned_platform' => !empty($erow['planned_platform']) ? $erow['planned_platform'] : '',
									'actual_platform' => !empty($erow['actual_platform']) ? $erow['actual_platform'] : '',
									'platform_changed' => !empty($erow['platform_changed']),
								),
								'service_date' => $service_date !== '' ? $service_date : $window['start_date'],
								'delay_info' => $erow,
							);
						}
					}
				}
			}
		}

		// Een ad-hoc stop heeft geen rij in de geplande journey_stops-tabel.
		// Voeg zulke actuele meldingen toe op basis van de treinreferentie en de
		// feitelijke stoptijd, maar alleen als de match met een geplande rit eenduidig is.
		if ((bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table))) {
			$station_ref_codes = array_values(array_unique(array(
				$station_code,
				strtoupper($station_code),
				'NL:Q:' . strtoupper($station_code),
			)));
			$station_placeholders = implode(',', array_fill(0, count($station_ref_codes), '%s'));
			$live_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, is_extra_train, change_type, updated_at FROM $realtime_table WHERE stop_code IN ($station_placeholders) AND updated_at >= %s AND expected_time IS NOT NULL",
					...array_merge($station_ref_codes, array(gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS))))
				),
				ARRAY_A
			);
			$added_seen = array();
			foreach ((array) $live_rows as $live_row) {
				if (!empty($live_row['is_cancelled']) || self::is_realtime_extra_train_row($live_row)) {
					continue;
				}
				$live_service_date = trim((string) $live_row['service_date']);
				if ($live_service_date !== '' && $live_service_date !== $window['start_date'] && $live_service_date !== $window['end_date']) {
					continue;
				}
				try {
					$expected_time = new DateTimeImmutable((string) $live_row['expected_time'], wp_timezone());
				} catch (Exception $e) {
					continue;
				}
				if ($expected_time < $window['start'] || $expected_time >= $window['end']) {
					continue;
				}

				$live_ref = trim((string) $live_row['journey_ref']);
				$train_number = '';
				foreach (self::get_realtime_journey_ref_variants($live_ref) as $ref_variant) {
					if (preg_match('/^\d+$/', $ref_variant)) {
						$train_number = ltrim($ref_variant, '0');
						break;
					}
				}
				if ($train_number === '') {
					continue;
				}

				$base_train_number = self::extract_base_train_number($train_number);
				if ($base_train_number !== null) {
					$train_number = $base_train_number;
				}

				$base_journeys = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT j.journey_ref, j.train_number, j.footnote_ref, d.direction_ref, d.train_type, d.line_code, d.destination_name FROM ' . self::table('journeys') . ' j INNER JOIN ' . self::table('directions') . ' d ON d.direction_ref = j.direction_ref WHERE j.train_number = %s',
						$train_number
					),
					ARRAY_A
				);
				$matching_journeys = array();
				foreach ((array) $base_journeys as $base_journey) {
					$footnote_ref = trim((string) $base_journey['footnote_ref']);
					if ($footnote_ref !== '') {
						if (!isset($footnotes_cache[$footnote_ref])) {
							$footnotes_cache[$footnote_ref] = $wpdb->get_row(
								$wpdb->prepare('SELECT * FROM ' . self::table('footnotes') . ' WHERE footnote_ref = %s', $footnote_ref),
								ARRAY_A
							);
						}
						$footnote = isset($footnotes_cache[$footnote_ref]) ? $footnotes_cache[$footnote_ref] : null;
						if ($footnote && !self::footnote_matches_date($footnote, $live_service_date !== '' ? $live_service_date : $window['start_date'], $dataset_from)) {
							continue;
						}
					}
					$scheduled_stop = $wpdb->get_var(
						$wpdb->prepare(
							'SELECT 1 FROM ' . self::table('journey_stops') . ' WHERE journey_ref = %s AND LOWER(station_code) = %s LIMIT 1',
							$base_journey['journey_ref'],
							strtolower($station_code)
						)
					);
					if (!$scheduled_stop) {
						$matching_journeys[] = $base_journey;
					}
				}
				$direction_refs = array_values(array_unique(array_map('strval', wp_list_pluck($matching_journeys, 'direction_ref'))));
				if (count($direction_refs) !== 1 || empty($matching_journeys)) {
					continue;
				}
				$base_journey = reset($matching_journeys);
				$added_key = $base_journey['journey_ref'] . '|' . $expected_time->getTimestamp();
				if (isset($added_seen[$added_key])) {
					continue;
				}
				$added_seen[$added_key] = true;

				$delay_seconds = (int) $live_row['delay_seconds'];
				$scheduled_time = $expected_time->modify(($delay_seconds < 0 ? '' : '-') . abs($delay_seconds) . ' seconds');
				$cancelled = !empty($live_row['is_cancelled']);
				if (self::calculate_visibility_cutoff($scheduled_time->getTimestamp(), $delay_seconds) < time()) {
					continue;
				}
				$items_candidate = array(
					'sort_ts' => $expected_time->getTimestamp(),
					'scheduled_time' => $scheduled_time,
					'actual_time' => $expected_time,
					'delay_seconds' => $delay_seconds,
					'is_cancelled' => $cancelled,
					'row' => array(
						'journey_ref' => $base_journey['journey_ref'],
						'train_number' => $base_journey['train_number'],
						'direction_ref' => $base_journey['direction_ref'],
						'train_type' => $base_journey['train_type'],
						'line_code' => $base_journey['line_code'],
						'destination_name' => $base_journey['destination_name'],
						'is_realtime_added_stop' => true,
					),
					'service_date' => $live_service_date !== '' ? $live_service_date : $window['start_date'],
					'delay_info' => $live_row,
				);
				$processed_candidates[] = $items_candidate;
			}
		}

		// Calculate actual times and sort
		usort($processed_candidates, function ($a, $b) {
			return $a['sort_ts'] - $b['sort_ts'];
		});

		$hidden_completely = self::get_hidden_directions();
		$visible_candidates = array();
		foreach ($processed_candidates as $candidate) {
			$direction_ref = isset($candidate['row']['direction_ref']) ? trim((string) $candidate['row']['direction_ref']) : '';
			if ($direction_ref !== '' && in_array($direction_ref, $hidden_completely, true)) {
				continue;
			}
			$visible_candidates[] = $candidate;
			if (count($visible_candidates) >= $limit) {
				break;
			}
		}
		$composition_map = self::get_train_composition_map_for_departures($visible_candidates, $station_code);
		$items = array();
		foreach ($visible_candidates as $cand) {
			$row = $cand['row'];
			$delay_info = isset($cand['delay_info']) ? $cand['delay_info'] : null;

			$is_extra = !empty($row['is_extra_train']);
			$train_type = !empty($row['train_type']) ? (string) $row['train_type'] : 'Trein';
			$line_code = !empty($row['line_code']) ? strtoupper(trim((string) $row['line_code'])) : '';
			$destination_name = !empty($row['destination_name']) ? (string) $row['destination_name'] : '';

			// Bepaal gepland en actueel vertrekspoor
			$scheduled_platform = !empty($row['departure_platform']) ? $row['departure_platform'] : (!empty($row['platform']) ? $row['platform'] : (!empty($row['arrival_platform']) ? $row['arrival_platform'] : ''));
			$actual_platform = $delay_info && !empty($delay_info['actual_platform']) ? trim((string) $delay_info['actual_platform']) : (!empty($row['actual_platform']) ? trim((string) $row['actual_platform']) : '');
			$planned_platform = $delay_info && !empty($delay_info['planned_platform']) ? trim((string) $delay_info['planned_platform']) : (!empty($row['planned_platform']) ? trim((string) $row['planned_platform']) : $scheduled_platform);
			$platform_changed = ($delay_info && !empty($delay_info['platform_changed'])) || (!empty($row['platform_changed']));

			$current_platform = $actual_platform !== '' ? $actual_platform : $planned_platform;

			$platform_html = '';
			if ($current_platform !== '') {
				if ($platform_changed) {
					$old_p = $planned_platform !== '' ? $planned_platform : $scheduled_platform;
					if ($old_p !== '' && strtolower($old_p) !== strtolower($current_platform)) {
						$platform_html = '<span class="ov-platform ov-platform-changed" style="color: #d93025; font-weight: bold; margin-left: 6px;" title="Spoorwijziging">spoor <s style="color: #888; font-weight: normal;">' . esc_html($old_p) . '</s> ' . esc_html($current_platform) . '</span>';
					} else {
						$platform_html = '<span class="ov-platform ov-platform-changed" style="color: #d93025; font-weight: bold; margin-left: 6px;" title="Spoorwijziging">spoor ' . esc_html($current_platform) . '</span>';
					}
				} else {
					$platform_html = '<span class="ov-platform" style="color: #555; margin-left: 6px;">spoor ' . esc_html($current_platform) . '</span>';
				}
			}

			$time_str = $cand['scheduled_time']->format('H:i');
			if ($cand['is_cancelled']) {
				$time_str = '<span style="color: #d93025; font-weight: bold;"><s style="color: #d93025;">' . $time_str . '</s><br /><span class="ov-cancelled" style="font-size: 11px;">Rijdt niet</span></span>';
			} else {
				if ($cand['delay_seconds'] > 0) {
					$delay_minutes = round($cand['delay_seconds'] / 60);
					if ($delay_minutes > 0) {
						$time_str .= ' <span class="ov-delay" style="color: #d93025; font-weight: bold;">+' . $delay_minutes . '</span>';
					}
				}
				if ($platform_html !== '') {
					$time_str .= ' ' . $platform_html;
				}
			}

			$dest_text = !empty($row['dest_display']) ? $row['dest_display'] : ($destination_name !== '' ? trim(($line_code !== '' ? $line_code . ' ' : '') . 'richting ' . $destination_name) : 'Trein');
			if (!empty($row['is_realtime_added_stop'])) {
				$dest_text .= ' <span class="ov-extra-train-badge" style="background-color: #003082; color: #ffffff; padding: 2px 6px; border-radius: 3px; font-size: 11px; font-weight: bold; margin-left: 6px; display: inline-block;">Extra stop</span>';
			}
			$bg_color = $is_extra ? '#003082' : self::FALLBACK_COLOR;
			$train_number = isset($row['train_number']) ? self::normalize_train_number($row['train_number']) : '';
			$service_date = isset($cand['service_date']) ? (string) $cand['service_date'] : '';
			$composition_key = $service_date . '|' . $train_number;
			$infoplus_presentation = isset($composition_map[$composition_key]) ? $composition_map[$composition_key] : array();
			if (!empty($infoplus_presentation['line_code'])) {
				$line_code = strtoupper(trim((string) $infoplus_presentation['line_code']));
			} elseif (!empty($infoplus_presentation['train_type'])) {
				$train_type = (string) $infoplus_presentation['train_type'];
			}

			$schedule_url = self::build_schedule_url_for_direction(
				isset($row['direction_ref']) ? (string) $row['direction_ref'] : '',
				$cand['service_date'],
				$schedule_base_url
			);
			$items[] = array(
				'public_code' => self::get_line_badge($train_type, $line_code),
				'colour' => $bg_color,
				'text_colour' => '#ffffff',
				'destination' => $dest_text,
				'departures' => array($time_str),
				'platform' => $current_platform,
				'platform_changed' => $platform_changed,
				'composition' => isset($infoplus_presentation['units']) && is_array($infoplus_presentation['units']) ? $infoplus_presentation['units'] : array(),
				'train_type' => isset($infoplus_presentation['train_type']) ? (string) $infoplus_presentation['train_type'] : '',
				'train_type_code' => isset($infoplus_presentation['train_type_code']) ? (string) $infoplus_presentation['train_type_code'] : '',
				'line_code' => $line_code,
				'popup_departure' => array(
					'line' => self::get_line_badge($train_type, $line_code),
					'destination' => $destination_name,
					'time' => $cand['scheduled_time']->format('H:i'),
					'delay_seconds' => (int) $cand['delay_seconds'],
					'is_cancelled' => !empty($cand['is_cancelled']),
					'is_extra_train' => $is_extra,
					'is_realtime_added_stop' => !empty($row['is_realtime_added_stop']),
					'train_number' => isset($row['train_number']) ? (string) $row['train_number'] : '',
					'lineRef' => isset($row['direction_ref']) ? (string) $row['direction_ref'] : '',
					'direction' => isset($row['direction_ref']) ? (string) $row['direction_ref'] : '',
					'timestamp' => (int) $cand['sort_ts'],
					'schedule_url' => $schedule_url,
				),
				'schedule_url' => $schedule_url,
			);
			if (count($items) >= $limit) {
				break;
			}
		}

		return $items;
	}

	public static function build_schedule_url_for_direction($direction_ref, $service_date, $base_url = '') {
		$direction_ref = trim((string) $direction_ref);
		$service_date = trim((string) $service_date);
		if ($direction_ref === '' || $service_date === '') {
			return '';
		}
		// Geen link als de richting volledig verborgen is of alleen uit de dienstregeling verborgen.
		$hidden_completely = self::get_hidden_directions();
		$hidden_schedule   = self::get_hidden_schedule_directions();
		if (in_array($direction_ref, $hidden_completely, true) || in_array($direction_ref, $hidden_schedule, true)) {
			return '';
		}
		if ($base_url === '') {
			$base_url = home_url('/treindienstregeling/');
		}
		global $wpdb;
		$direction = $wpdb->get_row(
			$wpdb->prepare('SELECT * FROM ' . self::table('directions') . ' WHERE direction_ref = %s', $direction_ref),
			ARRAY_A
		);
		if (!$direction) {
			return '';
		}
		return add_query_arg(
			array(
				'ovtd_line' => self::line_ref($direction),
				'ovtd_direction' => (string) $direction['direction_bucket'],
				'ovtd_variant' => $service_date,
			),
			$base_url
		);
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

	private static function clear_tables() {
		global $wpdb;
		$tables = array('journey_stops', 'journeys', 'directions', 'footnotes', 'stations');
		foreach ($tables as $suffix) {
			$table = self::table($suffix);
			$truncated = $wpdb->query('TRUNCATE TABLE ' . $table);
			if ($truncated === false) {
				$wpdb->query('DELETE FROM ' . $table);
			}
		}
	}

	private static function dataset_dir() {
		$upload = wp_upload_dir();
		return trailingslashit($upload['basedir']) . 'ov-trein-dienstregeling';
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

	private static function redirect_admin($notice, $message = '') {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'ov-trein-dienstregeling',
					'ovtd_notice' => $notice,
					'ovtd_message' => rawurlencode($message),
				),
				admin_url('admin.php')
			)
		);
		exit;
	}

	private static function get_hidden_directions() {
		$hidden = get_option(self::OPTION_HIDDEN_DIRECTIONS, array());
		return is_array($hidden) ? array_values(array_filter($hidden)) : array();
	}

	public static function get_hidden_schedule_directions() {
		$hidden = get_option(self::OPTION_HIDDEN_SCHEDULE_DIRECTIONS, array());
		return is_array($hidden) ? array_values(array_filter($hidden)) : array();
	}

	/**
	 * Geeft alle richtingen die in het dienstregeling-dropdown mogen verschijnen.
	 *
	 * @param bool $include_hidden  true = alles teruggeven (voor admin-UI).
	 */
	private static function get_directions($include_hidden = false) {
		global $wpdb;
		$rows = $wpdb->get_results('SELECT * FROM ' . self::table('directions') . ' ORDER BY label ASC', ARRAY_A);
		if ($include_hidden) {
			return $rows ? $rows : array();
		}
		// Voor de frontend-dropdown: filter zowel volledig verborgen als alleen-uit-dienstregeling-verborgen richtingen.
		$hidden_completely = self::get_hidden_directions();
		$hidden_schedule   = self::get_hidden_schedule_directions();
		if (empty($hidden_completely) && empty($hidden_schedule)) {
			return $rows ? $rows : array();
		}
		return array_values(
			array_filter(
				$rows,
				function ($row) use ($hidden_completely, $hidden_schedule) {
					$ref = $row['direction_ref'];
					return !in_array($ref, $hidden_completely, true)
					    && !in_array($ref, $hidden_schedule, true);
				}
			)
		);
	}

	private static function direction_line_code(array $direction) {
		$line_code = self::effective_line_code(
			isset($direction['line_code']) ? $direction['line_code'] : '',
			''
		);
		if ($line_code === '' && !empty($direction['series_key'])) {
			$parts = explode('|', (string) $direction['series_key']);
			$line_code = trim((string) end($parts));
		}
		return $line_code;
	}

	private static function line_ref(array $direction) {
		$series_parts = explode('|', (string) $direction['series_key']);
		$series_type = isset($series_parts[1]) ? (string) $series_parts[1] : '';
		$series_code = trim((string) end($series_parts));
		$explicit_line_code = strtoupper(trim((string) $direction['line_code']));
		if ($series_type === 'L' || ($series_type === '' && $explicit_line_code !== '')) {
			$line_slug = strtoupper(sanitize_title(remove_accents($explicit_line_code !== '' ? $explicit_line_code : $series_code)));
		} else {
			$line_slug = '';
		}
		if ($line_slug !== '') {
			return 'NL-' . $line_slug;
		}

		$operator = !empty($direction['operator_name']) ? $direction['operator_name'] : $direction['operator_code'];
		$operator_slug = strtoupper(sanitize_title(remove_accents((string) $operator)));
		$line_slug = strtoupper(sanitize_title(remove_accents($series_code)));
		if ($line_slug === '') {
			$line_slug = 'TREIN-' . strtoupper(substr(md5((string) $direction['operator_code'] . '|' . (string) $direction['series_key']), 0, 8));
		}
		return 'NL-' . ($operator_slug !== '' ? $operator_slug : strtoupper(sanitize_title((string) $direction['operator_code']))) . '-' . $line_slug;
	}

	private static function legacy_line_ref(array $direction) {
		$operator = !empty($direction['operator_name']) ? $direction['operator_name'] : $direction['operator_code'];
		$operator_slug = strtoupper(sanitize_title(remove_accents((string) $operator)));
		$line_slug = strtoupper(sanitize_title(remove_accents(self::direction_line_code($direction))));
		if ($line_slug === '') {
			$line_slug = 'TREIN-' . strtoupper(substr(md5((string) $direction['operator_code'] . '|' . (string) $direction['series_key']), 0, 8));
		}
		return 'NL-' . ($operator_slug !== '' ? $operator_slug : strtoupper(sanitize_title((string) $direction['operator_code']))) . '-' . $line_slug;
	}

	private static function get_lines($include_hidden = false) {
		$lines = array();
		foreach (self::get_directions($include_hidden) as $direction) {
			$key = (string) $direction['operator_code'] . '|' . (string) $direction['series_key'];
			if (!isset($lines[$key])) {
				$line_code = strtoupper(trim((string) $direction['line_code']));
				$operator_name = trim((string) $direction['operator_name']);
				$display_code = $line_code !== '' ? $line_code : (string) $direction['train_type'];
				$lines[$key] = array(
					'line_ref' => self::line_ref($direction),
					'line_code' => $line_code,
					'display_code' => $display_code,
					'operator_name' => $operator_name,
					'label' => '',
					'directions' => array(),
				);
			}
			$lines[$key]['directions'][] = $direction;
		}

		$lines = array_values($lines);
		foreach ($lines as &$line) {
			$routes = array();
			foreach ($line['directions'] as $direction) {
				$departure = trim((string) $direction['departure_name']);
				$destination = trim((string) $direction['destination_name']);
				if ($departure !== '' && $destination !== '') {
					$routes[] = 'van ' . $departure . ' naar ' . $destination;
				}
			}
			$routes = array_values(array_unique($routes));
			$route_label = !empty($routes) ? ' ' . $routes[0] : '';
			$operator_label = $line['operator_name'] !== '' ? ' - ' . $line['operator_name'] : '';
			$line['label'] = trim($line['display_code'] . $route_label . $operator_label);
			unset($line['display_code']);
		}
		unset($line);
		usort($lines, function ($a, $b) {
			$a_group = self::line_sort_group($a);
			$b_group = self::line_sort_group($b);
			if ($a_group !== $b_group) {
				return $a_group - $b_group;
			}
			$label_order = strnatcasecmp($a['label'], $b['label']);
			return $label_order !== 0 ? $label_order : strcmp($a['line_ref'], $b['line_ref']);
		});
		return $lines;
	}

	private static function line_sort_group(array $line) {
		$sort_code = strtoupper(trim((string) $line['line_code']));
		if ($sort_code === '' && !empty($line['directions'][0]['train_type'])) {
			$sort_code = strtoupper(trim((string) $line['directions'][0]['train_type']));
		}

		if (strpos($sort_code, 'ICD') === 0 || strpos($sort_code, 'INTERCITY DIRECT') === 0) {
			return 0;
		}
		if (strpos($sort_code, 'IC') === 0 || strpos($sort_code, 'INTERCITY') === 0) {
			return 1;
		}
		if (strpos($sort_code, 'S') === 0 || strpos($sort_code, 'SPRINTER') === 0) {
			return 2;
		}
		if (strpos($sort_code, 'RE') === 0) {
			return 3;
		}
		if (strpos($sort_code, 'RS') === 0) {
			return 4;
		}
		return 5;
	}

	private static function find_line(array $lines, $line_ref) {
		foreach ($lines as $line) {
			if ($line['line_ref'] === $line_ref) {
				return $line;
			}
			foreach ($line['directions'] as $direction) {
				if (self::legacy_line_ref($direction) === $line_ref) {
					return $line;
				}
			}
		}
		return null;
	}

	private static function find_line_direction(array $line, $direction_bucket) {
		foreach ($line['directions'] as $direction) {
			if ((string) $direction['direction_bucket'] === (string) $direction_bucket) {
				return $direction;
			}
		}
		return null;
	}

	public static function get_operators() {
		global $wpdb;
		if (!self::is_data_available()) {
			return array();
		}
		$directions_table = self::table('directions');
		return $wpdb->get_results("SELECT DISTINCT operator_code, operator_name FROM {$directions_table} WHERE operator_code <> '' ORDER BY operator_name", ARRAY_A);
	}

	public static function render_shortcode_safely($atts) {
		try {
			return self::render_shortcode($atts);
		} catch (Throwable $exception) {
			error_log('OVTD shortcode error: ' . $exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine());
			if (current_user_can('manage_options')) {
				return '<p class="ovtd-error">Actuele treintijden zijn tijdelijk niet beschikbaar.</p><pre class="ovtd-error-detail">' . esc_html($exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine()) . '</pre>';
			}
			return '<p class="ovtd-error">Actuele treintijden zijn tijdelijk niet beschikbaar.</p>';
		}
	}

	public static function render_shortcode($atts) {
		global $wpdb;
		$atts = shortcode_atts(array(), $atts, 'ov_trein_dienstregeling');
		self::ensure_direction_signature_current();

		if (self::is_data_available() && self::count_table('directions') < 1) {
			self::ensure_reference_data();
			self::finalize_directions();
		}

		$directions = self::get_directions(false);
		if (empty($directions)) {
			if (self::is_data_available()) {
				return '<p>Er zijn ritten geïmporteerd, maar er zijn nog geen richtingen beschikbaar. Ga naar Ovalino → OV Trein Dienstregeling en klik op &quot;Stamdata en richtingen opnieuw opbouwen&quot;.</p>';
			}
			return '<p>Er is nog geen treindienstregeling geïmporteerd.</p>';
		}

		$selected_direction = isset($_GET['ovtd_direction']) ? sanitize_text_field(wp_unslash($_GET['ovtd_direction'])) : '';
		$selected_line = isset($_GET['ovtd_line']) ? sanitize_text_field(wp_unslash($_GET['ovtd_line'])) : '';
		$selected_variant = isset($_GET['ovtd_variant']) ? sanitize_text_field(wp_unslash($_GET['ovtd_variant'])) : '';
		$lines = self::get_lines(false);
		$legacy_direction_ref = '';
		if ($selected_line === '' && $selected_direction !== '' && !in_array($selected_direction, array('even', 'odd'), true)) {
			$legacy_direction_ref = $selected_direction;
			$legacy_direction = $wpdb->get_row(
				$wpdb->prepare('SELECT * FROM ' . self::table('directions') . ' WHERE direction_ref = %s', $legacy_direction_ref),
				ARRAY_A
			);
			if ($legacy_direction) {
				$selected_line = self::line_ref($legacy_direction);
				$selected_direction = (string) $legacy_direction['direction_bucket'];
			}
		}
		$line = $selected_line !== '' ? self::find_line($lines, $selected_line) : null;
		if (!$line) {
			$selected_line = '';
			$selected_direction = '';
		}
		$direction = null;
		if ($line) {
			$direction = in_array($selected_direction, array('even', 'odd'), true)
				? self::find_line_direction($line, $selected_direction)
				: null;
			if (!$direction && !empty($line['directions'])) {
				$direction = $line['directions'][0];
				$selected_direction = (string) $direction['direction_bucket'];
			}
		}
		$selected_direction_ref = $direction ? (string) $direction['direction_ref'] : '';
		$variants = $selected_direction_ref ? self::get_variants($selected_direction_ref) : array();
		$opposite_bucket = $selected_direction === 'even' ? 'odd' : ($selected_direction === 'odd' ? 'even' : '');
		$opposite_direction_data = $line && $opposite_bucket !== '' ? self::find_line_direction($line, $opposite_bucket) : null;
		$opposite_direction = $opposite_direction_data ? (string) $opposite_direction_data['direction_ref'] : '';
		$has_opposite_direction = $opposite_direction !== '' && !empty(self::get_variants($opposite_direction));
		$current_service_date = self::get_current_service_date();
		$tomorrow_service_date = date('Y-m-d', strtotime($current_service_date . ' +1 day'));

		self::enqueue_frontend_style();

		ob_start();
		?>
		<div class="ovtd-wrapper">
			<form class="ovtd-form" method="get">
				<?php foreach ($_GET as $key => $value) : ?>
					<?php if (!in_array($key, array('ovtd_line', 'ovtd_direction', 'ovtd_variant'), true) && !is_array($value)) : ?>
						<input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr(wp_unslash($value)); ?>" />
					<?php endif; ?>
				<?php endforeach; ?>
				<input type="hidden" name="ovtd_direction" value="<?php echo esc_attr($selected_direction); ?>" />
				<label>
					<span>Treindienst</span>
					<select name="ovtd_line" onchange="this.form.ovtd_variant.value=''; this.form.ovtd_direction.value=''; this.form.submit();">
						<option value="">Kies een treinverbinding</option>
						<?php foreach ($lines as $line_option) : ?>
							<option value="<?php echo esc_attr($line_option['line_ref']); ?>" <?php selected($selected_line, $line_option['line_ref']); ?>>
								<?php echo esc_html($line_option['label']); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>
					<span>Datum</span>
					<select name="ovtd_variant" <?php disabled(empty($variants)); ?>>
						<option value="">Kies een datum</option>
						<?php foreach ($variants as $variant) : ?>
							<option value="<?php echo esc_attr($variant['date']); ?>" <?php selected($selected_variant, $variant['date']); ?>>
								<?php echo esc_html($variant['label']); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php if ($selected_direction) : ?>
					<div class="ovtd-quick-switch" aria-label="Snel datum kiezen">
						<?php echo self::render_quick_date_link('Vandaag', $current_service_date, $variants, $selected_variant, $selected_line, $selected_direction); ?>
						<?php echo self::render_quick_date_link('Morgen', $tomorrow_service_date, $variants, $selected_variant, $selected_line, $selected_direction); ?>
					</div>
				<?php endif; ?>
				<?php if ($selected_direction_ref && $selected_variant && $has_opposite_direction) : ?>
					<button type="submit" class="ovtd-opposite" data-analytics-direction="<?php echo esc_attr($opposite_direction); ?>" onclick="this.form.ovtd_direction.value='<?php echo esc_js($opposite_bucket); ?>'; this.form.ovtd_variant.value='<?php echo esc_js($selected_variant); ?>';">Omgekeerde richting</button>
				<?php endif; ?>
				<button type="submit">Zoeken</button>
			</form>
			<?php
			if ($selected_direction_ref && $selected_variant) {
				$label = self::selected_variant_label($variants, $selected_variant);
				echo self::render_schedule($selected_direction_ref, $selected_variant, $label);
			}
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function render_quick_date_link($label, $date, array $variants, $selected_variant, $line_ref, $direction_bucket) {
		$available = false;
		foreach ($variants as $variant) {
			if ($variant['date'] === $date) {
				$available = true;
				break;
			}
		}
		$classes = array('ovtd-quick-date');
		if (!$available) {
			$classes[] = 'is-disabled';
			return '<span class="' . esc_attr(implode(' ', $classes)) . '">' . esc_html($label) . '</span>';
		}
		if ($selected_variant === $date) {
			$classes[] = 'is-active';
		}
		$url = add_query_arg(array('ovtd_line' => $line_ref, 'ovtd_direction' => $direction_bucket, 'ovtd_variant' => $date));
		return '<a class="' . esc_attr(implode(' ', $classes)) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
	}

	private static function get_current_service_date() {
		$timestamp = current_time('timestamp');
		$seconds = (int) date('G', $timestamp) * HOUR_IN_SECONDS + (int) date('i', $timestamp) * MINUTE_IN_SECONDS + (int) date('s', $timestamp);
		if ($seconds < self::SERVICE_DAY_START_SECONDS) {
			return date('Y-m-d', $timestamp - DAY_IN_SECONDS);
		}
		return date('Y-m-d', $timestamp);
	}

	private static function get_delivery_range() {
		$delivery = self::parse_delivery_header(self::dataset_dir() . '/delivery.dat');
		if (!$delivery || $delivery['from'] === '' || $delivery['to'] === '') {
			return array('', '');
		}
		return array($delivery['from'], $delivery['to']);
	}

	private static function get_variants($direction_ref) {
		list($from_date, $to_date) = self::get_delivery_range();
		if ($from_date === '' || $to_date === '') {
			return array();
		}

		global $wpdb;
		$footnote_refs = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT footnote_ref FROM ' . self::table('journeys') . ' WHERE direction_ref = %s AND footnote_ref <> %s',
				$direction_ref,
				''
			)
		);
		if (empty($footnote_refs)) {
			return array();
		}

		$placeholders = implode(',', array_fill(0, count($footnote_refs), '%s'));
		$footnotes = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table('footnotes') . ' WHERE footnote_ref IN (' . $placeholders . ')',
				$footnote_refs
			),
			ARRAY_A
		);
		if (empty($footnotes)) {
			return array();
		}

		$current_service_date = self::get_current_service_date();
		$start = new DateTimeImmutable($from_date . ' 00:00:00');
		$end = new DateTimeImmutable($to_date . ' 00:00:00');
		if ($start->diff($end)->days > 180) {
			$end = $start->modify('+180 days');
		}

		$variants = array();
		for ($date = $start; $date <= $end; $date = $date->modify('+1 day')) {
			$service_date = $date->format('Y-m-d');
			if ($service_date < $current_service_date) {
				continue;
			}
			$has_service = false;
			foreach ($footnotes as $footnote) {
				if (self::footnote_matches_date($footnote, $service_date, $from_date)) {
					$has_service = true;
					break;
				}
			}
			if ($has_service) {
				$variants[] = array(
					'date' => $service_date,
					'label' => date_i18n('j F Y', strtotime($service_date)),
				);
			}
		}
		return $variants;
	}

	private static function footnote_matches_date(array $footnote, $service_date, $dataset_from) {
		$bits = isset($footnote['run_bits']) ? (string) $footnote['run_bits'] : '';
		if ($bits === '') {
			return true;
		}
		$start = new DateTimeImmutable($dataset_from . ' 00:00:00');
		$date = new DateTimeImmutable($service_date . ' 00:00:00');
		$index = (int) $start->diff($date)->format('%a');
		return $index >= 0 && $index < strlen($bits) && $bits[$index] === '1';
	}

	private static function selected_variant_label(array $variants, $selected_variant) {
		foreach ($variants as $variant) {
			if ($variant['date'] === $selected_variant) {
				return $variant['label'];
			}
		}
		return $selected_variant ? date_i18n('j F Y', strtotime($selected_variant)) : '';
	}

	public static function render_schedule($direction_ref, $service_date, $variant_label = '') {
		global $wpdb;
		$direction = $wpdb->get_row(
			$wpdb->prepare('SELECT * FROM ' . self::table('directions') . ' WHERE direction_ref = %s', $direction_ref),
			ARRAY_A
		);
		if (!$direction) {
			return '<p>Deze richting is niet gevonden.</p>';
		}

		list($dataset_from,) = self::get_delivery_range();
		$journeys = $wpdb->get_results(
			$wpdb->prepare(
				'
				SELECT j.*
				FROM ' . self::table('journeys') . ' j
				INNER JOIN ' . self::table('footnotes') . ' f ON f.footnote_ref = j.footnote_ref
				WHERE j.direction_ref = %s
				',
				$direction_ref
			),
			ARRAY_A
		);
		$footnotes_cache = array();
		$journeys = array_values(
			array_filter(
				$journeys,
				function ($journey) use ($service_date, $dataset_from, &$footnotes_cache) {
					if ($journey['footnote_ref'] === '') {
						return true;
					}
					if (!isset($footnotes_cache[$journey['footnote_ref']])) {
						global $wpdb;
						$footnotes_cache[$journey['footnote_ref']] = $wpdb->get_row(
							$wpdb->prepare('SELECT * FROM ' . self::table('footnotes') . ' WHERE footnote_ref = %s', $journey['footnote_ref']),
							ARRAY_A
						);
					}
					$row = $footnotes_cache[$journey['footnote_ref']];
					return $row ? self::footnote_matches_date($row, $service_date, $dataset_from) : true;
				}
			)
		);

		if (empty($journeys)) {
			return '<p>Voor deze keuze is geen dienstregeling gevonden.</p>';
		}

		usort(
			$journeys,
			function ($a, $b) {
				return self::service_day_order_seconds((int) $a['departure_seconds']) - self::service_day_order_seconds((int) $b['departure_seconds']);
			}
		);

		$stops = self::get_merged_stops($journeys);
		if (empty($stops)) {
			return '<p>Voor deze route zijn geen stations gevonden.</p>';
		}

		$times = self::get_journey_times($journeys, $stops);
		$journeys = self::filter_journeys_with_visible_stops($journeys, $stops, $times);
		if (empty($journeys)) {
			return '<p>Voor deze keuze zijn alleen niet-toonbare ritten gevonden.</p>';
		}
		$variant_label = $variant_label !== '' ? $variant_label : date_i18n('j F Y', strtotime($service_date));
		$valid_date_range = 'Geldig op: ' . date_i18n('d-m-Y', strtotime($service_date));
		$direction_display_label = (string) $direction['label'];
		$direction_prefix = trim((string) (isset($direction['line_code']) ? $direction['line_code'] : ''));
		if ($direction_prefix === '') {
			$direction_prefix = trim((string) (isset($direction['train_type']) ? $direction['train_type'] : ''));
		}
		if ($direction_prefix !== '' && strpos($direction_display_label, $direction_prefix . ' ') === 0) {
			$direction_display_label = substr($direction_display_label, strlen($direction_prefix) + 1);
		}
		$background = self::FALLBACK_COLOR;
		$text_color = '#FFFFFF';
		$current_timestamp = current_time('timestamp');
		$current_group = self::day_group_key(date('Y-m-d', $current_timestamp));
		$selected_group = self::day_group_key($service_date);
		$current_seconds = (int) date('G', $current_timestamp) * HOUR_IN_SECONDS + (int) date('i', $current_timestamp) * MINUTE_IN_SECONDS;
		$scroll_time = $current_group === $selected_group ? (string) self::service_day_order_seconds($current_seconds) : '';

		$op_code = isset($direction['operator_code']) ? $direction['operator_code'] : '';
		$logo_url = '';
		if ($op_code !== '') {
			$logos = get_option('ovtd_operator_logos', array());
			if (isset($logos[$op_code])) {
				$logo_url = $logos[$op_code];
			}
		}

		$realtime_delays = array();
		$added_route_displays = array();
		if ($service_date === self::get_current_service_date()) {
			$realtime_delays = self::get_realtime_delays_for_journeys($journeys, $stops, $service_date);
			list($extra_journeys, $extra_times, $extra_delays, $extra_stops) = self::get_realtime_extra_train_columns($journeys, $stops, $times, $service_date);
			list($added_stop_times, $added_stop_delays, $added_stops, $added_route_displays) = self::get_realtime_added_stops($journeys, $stops, $times, $service_date);
			$extra_stops = array_merge($extra_stops, $added_stops);
			$times = array_merge($times, $extra_times, $added_stop_times);
			$realtime_delays = array_merge($realtime_delays, $extra_delays, $added_stop_delays);
			self::apply_realtime_short_turn_cancellations($journeys, $stops, $realtime_delays);

			if (!empty($extra_journeys)) {
				/*
				 * InfoPlus may publish a replacement run with a new number (for
				 * example 300552) and stops that do not exist in the planned IFF
				 * pattern.  Add those stops before rendering; otherwise the column
				 * exists but its added stops are silently discarded.
				 */
				$journeys = array_merge($journeys, $extra_journeys);
				usort($journeys, function ($a, $b) { return self::service_day_order_seconds((int) $a['departure_seconds']) - self::service_day_order_seconds((int) $b['departure_seconds']); });
			}
			if (!empty($extra_stops)) {
				$stops = self::merge_realtime_extra_stops($stops, $extra_stops);
			}
		}
		$route = self::route_label($stops);
		$route_heading = trim((string) $direction['train_type'] . ' ' . $route);
		$live_route_by_journey = array();
		foreach ($realtime_delays as $realtime_key => $realtime_row) {
			$separator = strpos((string) $realtime_key, '|');
			if ($separator === false || empty($realtime_row['route_display'])) {
				continue;
			}
			$live_route_by_journey[substr((string) $realtime_key, 0, $separator)] = (string) $realtime_row['route_display'];
		}
		foreach ($added_route_displays as $journey_ref => $route_display) {
			if ($route_display !== '') {
				$live_route_by_journey[$journey_ref] = $route_display;
			}
		}
		$composition_points = array();
		$station_codes_by_journey = array();
		foreach ($journeys as $journey) {
			$journey_ref = isset($journey['journey_ref']) ? (string) $journey['journey_ref'] : '';
			if ($journey_ref === '') {
				continue;
			}
			$composition_points[$journey_ref] = self::get_next_train_composition_point($journey, $stops, $times, $realtime_delays, $service_date);
			$station_codes_by_journey[$journey_ref] = $composition_points[$journey_ref]['station_code'];
		}
		$stored_presentations = self::get_train_presentation_map_for_schedule($journeys, $service_date, $station_codes_by_journey);
		$journey_presentations = array();
		foreach ($journeys as $journey) {
			$journey_ref = isset($journey['journey_ref']) ? (string) $journey['journey_ref'] : '';
			$train_number = isset($journey['train_number']) ? self::normalize_train_number($journey['train_number']) : '';
			if ($journey_ref === '') {
				continue;
			}
			$presentation = isset($stored_presentations[$journey_ref]) ? $stored_presentations[$journey_ref] : array();
			$composition_point = isset($composition_points[$journey_ref]) ? $composition_points[$journey_ref] : array();
			$journey_presentations[$journey_ref] = array(
				'train_number' => $train_number,
				'train_type' => !empty($presentation['train_type']) ? (string) $presentation['train_type'] : (isset($direction['train_type']) ? (string) $direction['train_type'] : ''),
				'train_type_code' => !empty($presentation['train_type_code']) ? (string) $presentation['train_type_code'] : '',
				'units' => isset($presentation['units']) && is_array($presentation['units']) ? $presentation['units'] : array(),
				'station_code' => isset($composition_point['station_code']) ? (string) $composition_point['station_code'] : '',
				'timestamp' => isset($composition_point['timestamp']) ? (int) $composition_point['timestamp'] : 0,
			);
		}
		$station_departure_page_links = self::get_station_departure_page_links();

		ob_start();
		?>
		<div class="ovtd-schedule" data-ovtd-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-analytics-product="ov_trein_dienstregeling" data-analytics-line-or-connection="<?php echo esc_attr($direction['label']); ?>" data-analytics-service-ref="<?php echo esc_attr($direction_ref); ?>" data-analytics-direction="<?php echo esc_attr($direction_ref); ?>" data-analytics-service-date="<?php echo esc_attr($service_date); ?>" data-analytics-route="<?php echo esc_attr($route); ?>">
			<div class="ovtd-line-heading">
				<span class="ovtd-badge" style="background-color: <?php echo esc_attr($background); ?>; color: <?php echo esc_attr($text_color); ?>;"><?php echo esc_html(self::get_line_badge($direction['train_type'], $direction['line_code'])); ?></span>
				<div>
					<div class="ovtd-route"><?php echo esc_html($route_heading); ?></div>
					<div class="ovtd-variant"><?php echo esc_html($direction_display_label); ?> · <?php echo esc_html($variant_label); ?></div>
					<?php if ($valid_date_range) : ?><div class="ovtd-valid-dates"><?php echo esc_html($valid_date_range); ?></div><?php endif; ?>
				</div>
				<div class="ovtd-meta-container">
					<?php if ($logo_url) : ?>
						<img src="<?php echo esc_url($logo_url); ?>" alt="Vervoerder logo" class="ovtd-operator-logo" />
					<?php endif; ?>
					<button type="button" class="ovtd-print" onclick="window.print();">Print</button>
				</div>
			</div>
			<div class="ovtd-table-shell" data-ovtd-current-time="<?php echo esc_attr($scroll_time); ?>">
				<button type="button" class="ovtd-scroll ovld-scroll-left" data-ovtd-scroll="-1">‹</button>
				<div class="ovtd-table-wrap" tabindex="0">
					<?php
					$journey_count = count($journeys);
					$density_class = 'ovtd-density-normal';
					if ($journey_count > 25) {
						$density_class = 'ovtd-density-ultra-dense';
					} elseif ($journey_count > 15) {
						$density_class = 'ovtd-density-dense';
					}
					?>
					<div class="ovtd-grid <?php echo esc_attr($density_class); ?>" style="--ovtd-columns: <?php echo esc_attr((string) $journey_count); ?>;">
						<div class="ovtd-stop ovtd-head">Station</div>
						<?php foreach ($journeys as $journey_index => $journey) : ?>
							<?php
							/*
							 * Elke kolom moet een zichtbaar label hebben, niet alleen de
							 * "Extra trein"-kolommen. Zonder dit bleef de kolom van een
							 * losstaand, wél gewoon geannuleerde REGULIERE rit (bv. de rit
							 * die door een extra trein wordt vervangen) volledig leeg in de
							 * header, waardoor die kolom visueel aan de ernaast liggende
							 * "Extra trein"-kolom leek te hangen - alsof de extra trein zelf
							 * de rit was die "Rijdt niet" toonde, terwijl het in werkelijkheid
							 * twee aparte, allebei correcte kolommen zijn.
							 */
							$col_number = isset($journey['train_number']) ? (string) $journey['train_number'] : '';
							$col_label = trim($col_number);
							$route_display = isset($live_route_by_journey[$journey['journey_ref']]) ? (string) $live_route_by_journey[$journey['journey_ref']] : '';
							$trip_aria_label = 'Bekijk rit ' . $col_label;
							?>
							<div class="ovtd-time ovtd-head">
								<?php if (!empty($journey['is_extra_train'])) : ?>
									<button type="button" class="ovtd-trip-trigger" data-ovtd-trip-trigger="<?php echo esc_attr((string) $journey_index); ?>" aria-haspopup="dialog" aria-label="<?php echo esc_attr($trip_aria_label); ?>"><span class="ov-extra-train-badge" style="background-color:#003082;color:#fff;padding:2px 4px;border-radius:3px;font-size:10px;white-space:nowrap;">Extra trein <?php echo esc_html($col_number); ?></span></button>
								<?php elseif ($col_label !== '') : ?>
									<button type="button" class="ovtd-trip-trigger" data-ovtd-trip-trigger="<?php echo esc_attr((string) $journey_index); ?>" aria-haspopup="dialog" aria-label="<?php echo esc_attr($trip_aria_label); ?>"><span class="ovtd-regular-train-label" style="font-size:11px;font-weight:700;color:#861121;white-space:nowrap;"><?php echo esc_html($col_label); ?></span></button>
								<?php endif; ?>
								<?php if ($route_display !== '') : ?><span class="ovtd-live-route" style="display:block;font-size:9px;line-height:1.2;font-weight:400;white-space:normal;"><?php echo esc_html($route_display); ?></span><?php endif; ?>
							</div>
						<?php endforeach; ?>
						<?php
						$last_index = count($stops) - 1;
						foreach ($stops as $stop_index => $stop) :
							$row_class = ($stop_index % 2 === 0) ? 'ovtd-row-even' : 'ovtd-row-odd';
							?>
							<div class="ovtd-stop <?php echo esc_attr($row_class); ?>"><?php echo self::render_station_name_link($stop, $station_departure_page_links); ?></div>
							<?php foreach ($journeys as $journey_index => $journey) : ?>
								<?php
								$key = $journey['journey_ref'] . '|' . $stop['station_code'];
								$cell = isset($times[$key]) ? $times[$key] : array('departure' => '', 'arrival' => '');
								$display = self::stop_display_time($cell, $stop_index, $last_index);
								$single_event = self::single_stop_event_type($cell, $stop_index, $last_index);
								$d_key = $journey['journey_ref'] . '|' . strtolower($stop['station_code']);
								$d_info = isset($realtime_delays[$d_key]) ? $realtime_delays[$d_key] : self::get_delay_info_for_journey($realtime_delays, $journey['journey_ref'], $stop['station_code']);
								$d_info = self::filter_stale_delay_info($d_info, $display, $service_date);

								$departure_attr = ($stop_index === 0 && $display !== '') ? ' data-ovtd-departure="' . esc_attr((string) self::service_day_order_seconds((int) $journey['departure_seconds'])) . '"' : '';
								$has_departure = !empty($cell['departure']) && $display !== '';
								?>
				<div class="ovtd-time <?php echo esc_attr($row_class); ?>"<?php echo $departure_attr; ?>><?php if ($has_departure) : ?><button type="button" class="ovtd-trip-trigger ovtd-trip-time-trigger" data-ovtd-trip-trigger="<?php echo esc_attr((string) $journey_index); ?>" aria-haspopup="dialog" aria-label="Bekijk rit <?php echo esc_attr((string) $journey['train_number'] . ' bij ' . $stop['station_name']); ?>"><?php endif; ?><?php echo wp_kses_post(self::format_stop_display_with_extra_stop($display, $d_info, $single_event)); ?><?php if ($has_departure) : ?></button><?php endif; ?></div>
							<?php endforeach; ?>
						<?php endforeach; ?>
					</div>
				</div>
				<button type="button" class="ovtd-scroll ovtd-scroll-right" data-ovtd-scroll="1">›</button>
			</div>
			<?php echo self::render_mobile_cards($journeys, $stops, $times, $direction, $background, $text_color, $realtime_delays, $service_date, $live_route_by_journey, $journey_presentations); ?>
			<dialog class="ovtd-trip-dialog" aria-label="Treinritdetails">
				<div class="ovtd-trip-dialog-panel">
					<form method="dialog"><button type="submit" class="ovtd-trip-dialog-close" aria-label="Sluiten">×</button></form>
					<div class="ovtd-trip-dialog-content"></div>
				</div>
			</dialog>
		</div>
		<?php echo self::render_print_schedule($journeys, $stops, $times, $direction, $background, $text_color, $route_heading, $valid_date_range, $variant_label, $live_route_by_journey, $realtime_delays); ?>
		<?php
		return ob_get_clean();
	}

	private static function get_station_departure_page_links() {
		global $wpdb;
		static $cache = null;
		if ($cache !== null) {
			return $cache;
		}

		$cache = array();
		$posts = $wpdb->get_results("SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE '%[ov_halte%'", ARRAY_A);
		foreach ($posts as $post) {
			$url = get_permalink((int) $post['ID']);
			if (!$url) {
				continue;
			}
			if (preg_match_all('/\b(station|stations)\s*=\s*"([^"]+)"/i', $post['post_content'], $matches, PREG_SET_ORDER)) {
				foreach ($matches as $match) {
					$codes = preg_split('/[\s,;|]+/', $match[2]);
					foreach ($codes as $code) {
						$code = strtolower(trim($code));
						if ($code !== '') {
							$cache[$code] = $url;
						}
					}
				}
			}
		}
		return $cache;
	}

	private static function render_station_name_link(array $stop, array $link_map) {
		$name = isset($stop['station_name']) ? (string) $stop['station_name'] : '';
		$station_code = isset($stop['station_code']) ? strtolower(trim((string) $stop['station_code'])) : '';
		if ($station_code !== '' && isset($link_map[$station_code])) {
			return '<a class="ovtd-station-link" href="' . esc_url($link_map[$station_code]) . '" title="' . esc_attr('Bekijk actuele vertrektijden voor ' . $name) . '">' . esc_html($name) . '</a>';
		}
		return esc_html($name);
	}

	private static function render_print_schedule(array $journeys, array $stops, array $times, array $direction, $background, $text_color, $route, $valid_date_range, $variant_label, array $live_route_by_journey = array(), array $realtime_delays = array()) {
		if (empty($journeys) || empty($stops)) {
			return '';
		}

		$op_code = isset($direction['operator_code']) ? $direction['operator_code'] : '';
		$logo_url = '';
		if ($op_code !== '') {
			$logos = get_option('ovtd_operator_logos', array());
			if (isset($logos[$op_code])) {
				$logo_url = $logos[$op_code];
			}
		}

		$chunks = array_chunk($journeys, 10);
		$total_chunks = count($chunks);
		$last_index = count($stops) - 1;

		ob_start();
		?>
		<div class="ovtd-print-schedule">
			<?php foreach ($chunks as $chunk_index => $chunk_journeys) : ?>
				<div class="ovtd-print-chunk">
					<div class="ovtd-line-heading">
						<span class="ovtd-badge" style="background-color: <?php echo esc_attr($background); ?>; color: <?php echo esc_attr($text_color); ?>;"><?php echo esc_html(self::get_line_badge($direction['train_type'], $direction['line_code'])); ?></span>
						<div>
							<div class="ovtd-route"><?php echo esc_html($route); ?></div>
							<div class="ovtd-variant"><?php echo esc_html($direction_display_label); ?> · <?php echo esc_html($variant_label); ?> (Deel <?php echo ($chunk_index + 1) . '/' . $total_chunks; ?>)</div>
							<?php if ($valid_date_range) : ?><div class="ovtd-valid-dates"><?php echo esc_html($valid_date_range); ?></div><?php endif; ?>
						</div>
						<?php if ($logo_url) : ?>
							<img src="<?php echo esc_url($logo_url); ?>" alt="Vervoerder logo" class="ovtd-operator-logo" style="margin-left: auto; max-height: 40px; max-width: 40px; object-fit: contain;" />
						<?php endif; ?>
					</div>
					<div class="ovtd-print-grid" style="--ovtd-columns: <?php echo esc_attr((string) count($chunk_journeys)); ?>;">
						<div class="ovtd-stop ovtd-head">Station</div>
						<?php foreach ($chunk_journeys as $journey) : ?>
							<?php
							$print_col_number = isset($journey['train_number']) ? (string) $journey['train_number'] : '';
							$print_col_label = trim((!empty($journey['is_extra_train']) ? 'Extra ' : '') . $print_col_number);
							$print_route_display = isset($live_route_by_journey[$journey['journey_ref']]) ? (string) $live_route_by_journey[$journey['journey_ref']] : '';
							?>
							<div class="ovtd-time ovtd-head"><?php echo esc_html($print_col_label); ?><?php if ($print_route_display !== '') : ?><br /><span style="font-size:9px;font-weight:400;white-space:normal;"><?php echo esc_html($print_route_display); ?></span><?php endif; ?></div>
						<?php endforeach; ?>
						<?php foreach ($stops as $stop_index => $stop) :
							$row_class = ($stop_index % 2 === 0) ? 'ovtd-row-even' : 'ovtd-row-odd';
							?>
							<div class="ovtd-stop <?php echo esc_attr($row_class); ?>"><?php echo esc_html($stop['station_name']); ?></div>
							<?php foreach ($chunk_journeys as $journey) : ?>
								<?php
								$key = $journey['journey_ref'] . '|' . $stop['station_code'];
								$cell = isset($times[$key]) ? $times[$key] : array('departure' => '', 'arrival' => '');
								$display = self::stop_display_time($cell, $stop_index, $last_index);
								$single_event = self::single_stop_event_type($cell, $stop_index, $last_index);
								$d_key = $journey['journey_ref'] . '|' . strtolower($stop['station_code']);
								$d_info = isset($realtime_delays[$d_key]) ? $realtime_delays[$d_key] : self::get_delay_info_for_journey($realtime_delays, $journey['journey_ref'], $stop['station_code']);
								?>
								<div class="ovtd-time <?php echo esc_attr($row_class); ?>"><?php echo wp_kses_post(self::format_stop_display_with_extra_stop($display, $d_info, $single_event)); ?></div>
							<?php endforeach; ?>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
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

	private static function train_badge($train_type) {
		$map = array(
			'Intercity' => 'IC',
			'Intercity direct' => 'ICD',
			'Sprinter' => 'Spr',
			'Sneltrein' => 'Snl',
			'Stopbus ipv trein' => 'Bus',
			'Snelbus ipv trein' => 'Sbus',
			'OV-bus ipv trein' => 'OV',
			'Metro ipv trein' => 'Mtr',
			'Tram ipv trein' => 'Trm',
			'Taxibus ipv trein' => 'Tax',
			'Belbus ipv trein' => 'Bel',
		);
		return isset($map[$train_type]) ? $map[$train_type] : mb_substr($train_type, 0, 3);
		
	}

	/**
	 * Public wrapper so other Ovalino plugins (e.g. Ovalino Map) can build a
	 * "line badge" for a train direction: the supplied line code or train
	 * series when available, otherwise the abbreviated train type.
	 */
	public static function get_line_badge($train_type, $line_code = '') {
		$line_code = strtoupper(trim((string) $line_code));
		if ($line_code !== '') {
			return $line_code;
		}
		return self::train_badge((string) $train_type);
	}

	private static function get_merged_stops(array $journeys) {
		global $wpdb;
		if (empty($journeys)) {
			return array();
		}

		$refs = wp_list_pluck($journeys, 'journey_ref');
		$placeholders = implode(',', array_fill(0, count($refs), '%s'));
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'
				SELECT js.journey_ref, js.station_code, COALESCE(NULLIF(s.station_name, \'\'), UPPER(js.station_code)) AS station_name, js.stop_order
				FROM ' . self::table('journey_stops') . ' js
				LEFT JOIN ' . self::table('stations') . ' s ON s.station_code = js.station_code
				WHERE js.journey_ref IN (' . $placeholders . ')
				ORDER BY js.journey_ref ASC, js.stop_order ASC
				',
				$refs
			),
			ARRAY_A
		);
		if (empty($rows)) {
			return array();
		}

		$station_names = array();
		$avg_position = array();
		$journey_sequences = array();
		foreach ($rows as $row) {
			$station_code = (string) $row['station_code'];
			$station_names[$station_code] = (string) $row['station_name'];
			if (!isset($avg_position[$station_code])) {
				$avg_position[$station_code] = array('total' => 0, 'count' => 0);
			}
			$avg_position[$station_code]['total'] += (int) $row['stop_order'];
			$avg_position[$station_code]['count']++;
			$journey_ref = (string) $row['journey_ref'];
			if (!isset($journey_sequences[$journey_ref])) {
				$journey_sequences[$journey_ref] = array();
			}
			$journey_sequences[$journey_ref][] = $station_code;
		}

		$edges = array();
		$indegree = array_fill_keys(array_keys($station_names), 0);
		foreach ($journey_sequences as $sequence) {
			for ($i = 0; $i < count($sequence) - 1; $i++) {
				$from = $sequence[$i];
				$to = $sequence[$i + 1];
				if ($from === $to) {
					continue;
				}
				if (!isset($edges[$from])) {
					$edges[$from] = array();
				}
				if (isset($edges[$from][$to])) {
					continue;
				}
				$edges[$from][$to] = true;
				$indegree[$to]++;
			}
		}

		$position_score = array();
		foreach ($avg_position as $station_code => $data) {
			$position_score[$station_code] = $data['count'] > 0 ? ($data['total'] / $data['count']) : 0;
		}

		$queue = array_keys(array_filter($indegree, function ($value) {
			return (int) $value === 0;
		}));
		usort($queue, function ($a, $b) use ($position_score, $station_names) {
			$position_compare = ($position_score[$a] <=> $position_score[$b]);
			if ($position_compare !== 0) {
				return $position_compare;
			}
			return strcasecmp($station_names[$a], $station_names[$b]);
		});

		$ordered_codes = array();
		while (!empty($queue)) {
			$current = array_shift($queue);
			$ordered_codes[] = $current;
			if (empty($edges[$current])) {
				continue;
			}
			foreach (array_keys($edges[$current]) as $next) {
				$indegree[$next]--;
				if ($indegree[$next] === 0) {
					$queue[] = $next;
				}
			}
			usort($queue, function ($a, $b) use ($position_score, $station_names) {
				$position_compare = ($position_score[$a] <=> $position_score[$b]);
				if ($position_compare !== 0) {
					return $position_compare;
				}
				return strcasecmp($station_names[$a], $station_names[$b]);
			});
		}

		if (count($ordered_codes) < count($station_names)) {
			$remaining = array_diff(array_keys($station_names), $ordered_codes);
			usort($remaining, function ($a, $b) use ($position_score, $station_names) {
				$position_compare = ($position_score[$a] <=> $position_score[$b]);
				if ($position_compare !== 0) {
					return $position_compare;
				}
				return strcasecmp($station_names[$a], $station_names[$b]);
			});
			$ordered_codes = array_merge($ordered_codes, $remaining);
		}

		$stops = array();
		foreach ($ordered_codes as $index => $station_code) {
			$stops[] = array(
				'station_code' => $station_code,
				'station_name' => $station_names[$station_code],
				'stop_order' => $index,
			);
		}

		return $stops;
	}

	private static function get_journey_times(array $journeys, array $stops) {
		global $wpdb;
		$refs = wp_list_pluck($journeys, 'journey_ref');
		if (empty($refs)) {
			return array();
		}
		$placeholders = implode(',', array_fill(0, count($refs), '%s'));
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table('journey_stops') . ' WHERE journey_ref IN (' . $placeholders . ')',
				$refs
			),
			ARRAY_A
		);
		$times = array();
		foreach ($rows as $row) {
			$key = $row['journey_ref'] . '|' . $row['station_code'];
			$dep = (int) $row['departure_seconds'];
			$arr = (int) $row['arrival_seconds'];
			$times[$key] = array(
				'departure' => $dep >= 0 ? self::format_seconds($dep) : '',
				'arrival' => $arr >= 0 ? self::format_seconds($arr) : '',
			);
		}
		return $times;
	}

	private static function filter_journeys_with_visible_stops(array $journeys, array $stops, array $times, $minimum_visible_stops = 2) {
		$minimum_visible_stops = max(1, (int) $minimum_visible_stops);
		return array_values(
			array_filter(
				$journeys,
				function ($journey) use ($stops, $times, $minimum_visible_stops) {
					$minimum_for_journey = !empty($journey['is_extra_train']) ? 1 : $minimum_visible_stops;
					$visible = 0;
					$last_index = count($stops) - 1;
					foreach ($stops as $stop_index => $stop) {
						$key = $journey['journey_ref'] . '|' . $stop['station_code'];
						$cell = isset($times[$key]) ? $times[$key] : array('departure' => '', 'arrival' => '');
						$display = self::stop_display_time($cell, $stop_index, $last_index);
						if (is_array($display)) {
							if (!empty($display['arrival']) || !empty($display['departure'])) {
								$visible++;
							}
						} elseif ($display !== '') {
							$visible++;
						}
						if ($visible >= $minimum_for_journey) {
							return true;
						}
					}
					return false;
				}
			)
		);
	}

	private static function stop_display_time(array $cell, $stop_index, $last_index) {
		$arrival = isset($cell['arrival']) ? (string) $cell['arrival'] : '';
		$departure = isset($cell['departure']) ? (string) $cell['departure'] : '';
		if ($stop_index <= 0) {
			return $departure !== '' ? $departure : $arrival;
		}
		if ($stop_index >= $last_index) {
			return $arrival !== '' ? $arrival : $departure;
		}
		if ($arrival !== '' && $departure !== '' && $arrival !== $departure) {
			return array(
				'arrival' => $arrival,
				'departure' => $departure,
			);
		}
		if ($departure !== '') {
			return $departure;
		}
		return $arrival;
	}

	private static function single_stop_event_type(array $cell, $stop_index, $last_index) {
		if ($stop_index <= 0) {
			return 'departure';
		}
		if ($stop_index >= $last_index) {
			return 'arrival';
		}
		if (!empty($cell['arrival']) && empty($cell['departure'])) {
			return 'arrival';
		}
		return 'departure';
	}

	private static function format_stop_display($display, $delay_info = null, $single_event = '') {
		$is_cancelled = !empty($delay_info['is_cancelled']);

		$arrival = is_array($display) && isset($display['arrival']) ? (string) $display['arrival'] : '';
		$departure = is_array($display) && isset($display['departure']) ? (string) $display['departure'] : '';
		$has_event_cancellations = is_array($delay_info) && (
			!empty($delay_info['arrival_cancelled']) ||
			!empty($delay_info['departure_cancelled'])
		);

		/* RitInfo distinguishes WT=32 (cancelled departure) from WT=39
		 * (cancelled arrival). Do not infer either from neighbouring stations. */
		if ($has_event_cancellations) {
			$arrival_cancelled = !empty($delay_info['arrival_cancelled']);
			$departure_cancelled = !empty($delay_info['departure_cancelled']);
			$event_time = function ($time, $cancelled) use ($delay_info) {
				if ($cancelled) return '<span style="color:#d93025;font-weight:bold;"><s style="color:#d93025;">' . esc_html($time) . '</s></span>';
				$event_delay_info = $delay_info;
				$event_delay_info['is_cancelled'] = false;
				return self::format_time_with_realtime_delay(esc_html($time), $event_delay_info);
			};
			if ($arrival !== '' && $departure !== '' && $arrival !== $departure) {
				$arrival_html = $event_time($arrival, $arrival_cancelled);
				$departure_html = $event_time($departure, $departure_cancelled);
				if ($arrival_cancelled) {
					$arrival_html .= ' <span class="ov-cancelled" style="font-size:11px;color:#d93025;font-weight:bold;">Rijdt niet</span>';
				}
				if ($departure_cancelled) {
					$departure_html .= ' <span class="ov-cancelled" style="font-size:11px;color:#d93025;font-weight:bold;">Rijdt niet</span>';
				}
				$parts = array(
					'<span class="ovtd-time-label">A:</span> <span class="ovtd-time-value">' . $arrival_html . '</span>',
					'<span class="ovtd-time-label">V:</span> <span class="ovtd-time-value">' . $departure_html . '</span>',
				);
				return implode('<br />', $parts);
			}
			$time_val = is_array($display) ? (!empty($display['departure']) ? $display['departure'] : $display['arrival']) : (string) $display;
			if ($single_event === 'arrival') {
				$cancelled = $arrival_cancelled;
			} elseif ($single_event === 'departure') {
				$cancelled = $departure_cancelled;
			} else {
				$cancelled = $arrival_cancelled || $departure_cancelled;
			}
			$show_cancelled_label = $single_event === 'arrival' ? $arrival_cancelled : $departure_cancelled;
			return $event_time($time_val, $cancelled) . ($show_cancelled_label ? '<br /><span class="ov-cancelled" style="font-size:11px;color:#d93025;font-weight:bold;">Rijdt niet</span>' : '');
		}

		// If display is a dual A/V array
		if ($arrival !== '' && $departure !== '' && $arrival !== $departure) {
			if ($is_cancelled) {
				// Entire stop is cancelled
				$parts = array();
				$parts[] = '<span class="ovtd-time-label">A:</span> <span style="color: #d93025; font-weight: bold;"><s style="color: #d93025;">' . esc_html($arrival) . '</s></span>';
				$parts[] = '<span class="ovtd-time-label">V:</span> ' . self::format_time_with_realtime_delay(esc_html($departure), $delay_info);
				return implode('<br />', $parts);
			}

			// Normal running dual A/V
			$parts = array();
			$parts[] = '<span class="ovtd-time-label">A:</span> <span class="ovtd-time-value">' . self::format_time_with_realtime_delay(esc_html($arrival), $delay_info) . '</span>';
			$parts[] = '<span class="ovtd-time-label">V:</span> <span class="ovtd-time-value">' . self::format_time_with_realtime_delay(esc_html($departure), $delay_info) . '</span>';
			return implode('<br />', $parts);
		}

		// Single display time
		if ($is_cancelled) {
			$time_val = is_array($display) ? (!empty($display['departure']) ? $display['departure'] : $display['arrival']) : (string) $display;
			return self::format_time_with_realtime_delay(esc_html($time_val), array('is_cancelled' => true, 'delay_seconds' => 0));
		}

		if (!is_array($display)) {
			return self::format_time_with_realtime_delay(esc_html((string) $display), $delay_info);
		}

		$parts = array();
		if ($arrival !== '') {
			$parts[] = '<span class="ovtd-time-label">A:</span> <span class="ovtd-time-value">' . self::format_time_with_realtime_delay(esc_html($arrival), $delay_info) . '</span>';
		}
		if ($departure !== '') {
			$parts[] = '<span class="ovtd-time-label">V:</span> <span class="ovtd-time-value">' . self::format_time_with_realtime_delay(esc_html($departure), $delay_info) . '</span>';
		}
		return implode('<br />', $parts);
	}

	private static function format_stop_display_with_extra_stop($display, $delay_info = null, $single_event = '') {
		$html = self::format_stop_display($display, $delay_info, $single_event);
		if (empty($delay_info['is_extra_stop']) || $display === '') {
			return $html;
		}

		return $html . '<br /><span class="ov-extra-train-badge" style="background-color:#003082;color:#fff;padding:2px 4px;border-radius:3px;font-size:10px;white-space:nowrap;display:inline-block;">Extra stop</span>';
	}

	private static function route_label(array $stops) {
		if (empty($stops)) {
			return 'Route';
		}
		$first = reset($stops);
		$last = end($stops);
		return 'van ' . $first['station_name'] . ' naar ' . $last['station_name'];
	}

	private static function filter_stale_delay_info($d_info, $display, $service_date) {
		if (!$d_info || empty($d_info['delay_seconds'])) {
			return $d_info;
		}
		$stale_after = !empty($d_info['is_extra_stop']) ? HOUR_IN_SECONDS : (2 * HOUR_IN_SECONDS);
		// If the stop is cancelled, keep the cancellation information
		if (!empty($d_info['is_cancelled'])) {
			return $d_info;
		}
		// Check scheduled/expected time of this stop
		$time_str = is_array($display) ? (!empty($display['departure']) ? $display['departure'] : (!empty($display['arrival']) ? $display['arrival'] : '')) : (string) $display;
		if ($time_str === '' || $service_date === '') {
			return $d_info;
		}
		$sched_ts = self::time_str_to_seconds_timestamp($time_str, $service_date);
		if ($sched_ts === null) {
			return $d_info;
		}
		$expected_ts = $sched_ts + (int) $d_info['delay_seconds'];
		$now_ts = (new DateTimeImmutable('now', wp_timezone()))->getTimestamp();

		// Check explicit expected_time from database if present
		if (!empty($d_info['expected_time'])) {
			try {
				$exp_dt = new DateTimeImmutable($d_info['expected_time'], wp_timezone());
				if (($now_ts - $exp_dt->getTimestamp()) > $stale_after) {
					return null;
				}
			} catch (Exception $e) {}
		}

		// Keep stop-level delay history for the same two-hour window as the feed data.
		if (($now_ts - $expected_ts) > $stale_after) {
			return null;
		}

		return $d_info;
	}

	private static function apply_realtime_short_turn_cancellations(array $journeys, array $stops, array &$realtime_delays) {
		foreach ($journeys as $journey) {
			if (!empty($journey['is_extra_train'])) {
				continue;
			}
			$journey_ref = isset($journey['journey_ref']) ? (string) $journey['journey_ref'] : '';
			if ($journey_ref === '') {
				continue;
			}

			$short_turn_stop_index = null;
			foreach ($stops as $stop_index => $stop) {
				$station_code = isset($stop['station_code']) ? trim((string) $stop['station_code']) : '';
				if ($station_code === '') {
					continue;
				}
				$key = $journey_ref . '|' . strtolower($station_code);
				$delay_info = isset($realtime_delays[$key])
					? $realtime_delays[$key]
					: self::get_delay_info_for_journey($realtime_delays, $journey_ref, $station_code);
				$change_type = $delay_info && isset($delay_info['change_type']) ? (int) $delay_info['change_type'] : 0;
				$arrival_cancelled = $delay_info && !empty($delay_info['arrival_cancelled']);
				$departure_cancelled = $delay_info && !empty($delay_info['departure_cancelled']);
				$train_ends_here = $departure_cancelled && !$arrival_cancelled;
				if ($delay_info && ($change_type === 34 || $train_ends_here)) {
					$short_turn_stop_index = $stop_index;
				}
			}

			if ($short_turn_stop_index === null) {
				continue;
			}
			for ($stop_index = $short_turn_stop_index + 1; $stop_index < count($stops); $stop_index++) {
				$station_code = isset($stops[$stop_index]['station_code']) ? trim((string) $stops[$stop_index]['station_code']) : '';
				if ($station_code === '') {
					continue;
				}
				$key = $journey_ref . '|' . strtolower($station_code);
				$realtime_delays[$key] = array(
					'delay_seconds' => 0,
					'is_cancelled' => true,
					'arrival_cancelled' => true,
					'departure_cancelled' => true,
					'change_type' => 34,
				);
			}
		}
	}

	private static function render_train_presentation(array $presentation) {
		$train_type = isset($presentation['train_type']) ? trim((string) $presentation['train_type']) : '';
		$train_number = isset($presentation['train_number']) ? trim((string) $presentation['train_number']) : '';
		$station_code = isset($presentation['station_code']) ? trim((string) $presentation['station_code']) : '';
		$timestamp = isset($presentation['timestamp']) ? (int) $presentation['timestamp'] : 0;
		$units = isset($presentation['units']) && is_array($presentation['units']) ? $presentation['units'] : array();
		$has_details = $train_type !== '' || !empty($units);

		ob_start();
		?>
		<div class="ovtd-trip-presentation" data-ovtd-composition data-train-number="<?php echo esc_attr($train_number); ?>" data-station-code="<?php echo esc_attr($station_code); ?>" data-timestamp="<?php echo esc_attr((string) $timestamp); ?>" data-requested="0" <?php echo $has_details ? '' : 'hidden'; ?>>
			<div class="ovtd-trip-consist">
				<div class="ovtd-trip-train-type" <?php echo $train_type !== '' ? '' : 'hidden'; ?>>Treintype: <strong><?php echo esc_html($train_type); ?></strong></div>
				<div class="ovtd-consist-visual" <?php echo !empty($units) ? '' : 'hidden'; ?>>
					<?php $rendered_units = 0; ?>
					<?php foreach ($units as $unit) : ?>
						<?php
						if (!is_array($unit)) {
							continue;
						}
						$unit_type = isset($unit['type']) ? trim((string) $unit['type']) : '';
						$designation = isset($unit['designation']) ? trim((string) $unit['designation']) : '';
						$number = isset($unit['number']) ? trim((string) $unit['number']) : '';
						$label = trim(implode(' ', array_filter(array($unit_type, $designation, $number))));
						if ($label === '') {
							continue;
						}
						?>
						<?php if ($rendered_units > 0) : ?><span class="ovtd-consist-coupler" aria-hidden="true"></span><?php endif; ?>
						<span class="ovtd-consist-unit">
							<img class="ovtd-consist-image" data-ovtd-unit-image alt="<?php echo esc_attr($label); ?>" hidden loading="eager" decoding="async" />
							<span class="ovtd-consist-label"><?php echo esc_html($label); ?></span>
						</span>
						<?php $rendered_units++; ?>
					<?php endforeach; ?>
				</div>
			</div>
			<div class="ovtd-trip-information" data-ovtd-train-information hidden></div>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function render_mobile_cards(array $journeys, array $stops, array $times, array $direction, $background, $text_color, array $realtime_delays = array(), $service_date = '', array $live_route_by_journey = array(), array $journey_presentations = array()) {
		if (empty($journeys) || empty($stops)) {
			return '';
		}
		$last_index = count($stops) - 1;
		ob_start();
		?>
		<div class="ovtd-mobile-cards">
			<?php foreach ($journeys as $journey_index => $journey) : ?>
				<?php
				$departure_time = self::format_seconds((int) $journey['departure_seconds']);
				$first = $stops[0];
				$last = $stops[$last_index];
				$first_key = $journey['journey_ref'] . '|' . $first['station_code'];
				$last_key = $journey['journey_ref'] . '|' . $last['station_code'];
				$first_time = isset($times[$first_key]['departure']) ? $times[$first_key]['departure'] : $departure_time;
				$last_time = isset($times[$last_key]['arrival']) ? $times[$last_key]['arrival'] : self::format_seconds((int) $journey['arrival_seconds']);
				$live_route = isset($live_route_by_journey[$journey['journey_ref']]) ? (string) $live_route_by_journey[$journey['journey_ref']] : '';
				$presentation = isset($journey_presentations[$journey['journey_ref']]) ? $journey_presentations[$journey['journey_ref']] : array();
				?>
				<div class="ovtd-mobile-card" data-ovtd-trip-card="<?php echo esc_attr((string) $journey_index); ?>" tabindex="0">
					<div class="ovtd-mobile-card-head">
						<span class="ovtd-mobile-badge" style="background-color: <?php echo esc_attr($background); ?>; color: <?php echo esc_attr($text_color); ?>;"><?php echo esc_html(self::get_line_badge($direction['train_type'], $direction['line_code'])); ?></span>
						<span class="ovtd-mobile-card-trip">Vertrek <?php echo esc_html($first_time); ?> naar <?php echo esc_html($last['station_name']); ?></span>
					</div>
					<?php echo self::render_train_presentation($presentation); ?>
					<?php if ($live_route !== '') : ?><div class="ovtd-live-route" style="margin:4px 0;font-size:11px;line-height:1.3;"><?php echo esc_html($live_route); ?></div><?php endif; ?>
					<div class="ovtd-mobile-card-stops">
						<?php foreach ($stops as $stop_index => $stop) : ?>
							<?php
							$key = $journey['journey_ref'] . '|' . $stop['station_code'];
							$cell = isset($times[$key]) ? $times[$key] : array('departure' => '', 'arrival' => '');
							$display = self::stop_display_time($cell, $stop_index, $last_index);
							$single_event = self::single_stop_event_type($cell, $stop_index, $last_index);
							if ($display === '') {
								continue;
							}
							$d_key = $journey['journey_ref'] . '|' . strtolower($stop['station_code']);
							$d_info = isset($realtime_delays[$d_key]) ? $realtime_delays[$d_key] : self::get_delay_info_for_journey($realtime_delays, $journey['journey_ref'], $stop['station_code']);
							$d_info = self::filter_stale_delay_info($d_info, $display, $service_date);

							?>
							<div class="ovtd-mobile-stop-row">
								<span><?php echo esc_html($stop['station_name']); ?></span>
								<strong><?php echo wp_kses_post(self::format_stop_display_with_extra_stop($display, $d_info, $single_event)); ?></strong>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Zet een "H:i"-tijdstring om naar een absoluut Unix-timestamp op de juiste
	 * kalenderdag, met dezelfde 05:00-grens als service_day_order_seconds(): tijden
	 * vóór 05:00 horen bij de kalenderdag ná $service_date (nachtritten).
	 */
	private static function time_str_to_seconds_timestamp($time_str, $service_date) {
		if (!preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', (string) $time_str, $m)) {
			return null;
		}
		if ($service_date === '') {
			return null;
		}
		$seconds_of_day = ((int) $m[1]) * HOUR_IN_SECONDS + ((int) $m[2]) * MINUTE_IN_SECONDS + (!empty($m[3]) ? (int) $m[3] : 0);
		$day_offset = $seconds_of_day < self::SERVICE_DAY_START_SECONDS ? DAY_IN_SECONDS : 0;
		try {
			$base_date = new DateTimeImmutable($service_date . ' 00:00:00', wp_timezone());
		} catch (Exception $e) {
			return null;
		}
		return $base_date->modify('+' . ($day_offset + $seconds_of_day) . ' seconds')->getTimestamp();
	}

	private static function get_realtime_added_stops(array $journeys, array $stops, array $times, $service_date) {
		global $wpdb;

		$realtime_table = $wpdb->prefix . 'ovhi_realtime_delays';
		if (!(bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table))) {
			return array(array(), array(), array(), array());
		}

		$journey_refs_by_lookup = array();
		$lookup_refs = array();
		$journey_by_ref = array();
		$replacement_refs_by_lookup = array();
		$journey_number_counts = array();
		$scheduled_numbers = array();
		foreach ($journeys as $journey) {
			$number = self::normalize_train_number(isset($journey['train_number']) ? $journey['train_number'] : '');
			if ($number !== '') {
				$scheduled_numbers[$number] = true;
				$journey_number_counts[$number] = isset($journey_number_counts[$number]) ? $journey_number_counts[$number] + 1 : 1;
			}
		}
		foreach ($journeys as $journey) {
			if (!empty($journey['is_extra_train'])) {
				continue;
			}
			$journey_ref = trim((string) $journey['journey_ref']);
			if ($journey_ref === '') {
				continue;
			}
			$journey_by_ref[$journey_ref] = $journey;
			$candidates = array($journey_ref);
			if (!empty($journey['train_number'])) {
				$candidates[] = trim((string) $journey['train_number']);
			}
			foreach (array_values(array_unique(array_filter($candidates, 'strlen'))) as $candidate) {
				foreach (self::get_realtime_journey_ref_variants($candidate) as $variant) {
					$lookup_refs[] = $variant;
					if (!isset($journey_refs_by_lookup[$variant])) {
						$journey_refs_by_lookup[$variant] = array();
					}
					$journey_refs_by_lookup[$variant][$journey_ref] = true;
				}
			}
			$train_number = self::normalize_train_number(isset($journey['train_number']) ? $journey['train_number'] : '');
			if ($train_number === '' || $journey_number_counts[$train_number] !== 1) {
				continue;
			}
			foreach (self::get_replacement_train_number_variants($train_number) as $replacement_number) {
				if (isset($scheduled_numbers[$replacement_number])) {
					continue;
				}
				$lookup_refs[] = $replacement_number;
				$journey_refs_by_lookup[$replacement_number][$journey_ref] = true;
				$replacement_refs_by_lookup[$replacement_number][$journey_ref] = true;
			}
		}
		$lookup_refs = array_values(array_unique($lookup_refs));
		if (empty($lookup_refs)) {
			return array(array(), array(), array(), array());
		}

		$realtime_columns = $wpdb->get_col("DESCRIBE $realtime_table", 0);
		$has_event_columns = in_array('arrival_cancelled', (array) $realtime_columns, true) && in_array('departure_cancelled', (array) $realtime_columns, true);
		$has_route_column = in_array('route_display', (array) $realtime_columns, true);
		$event_select = $has_event_columns ? 'arrival_cancelled, departure_cancelled' : 'NULL AS arrival_cancelled, NULL AS departure_cancelled';
		$route_select = $has_route_column ? 'route_display' : "'' AS route_display";
		$placeholders = implode(',', array_fill(0, count($lookup_refs), '%s'));
		$updated_after = gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS));
		$query = "SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, change_type, is_extra_train, $event_select, $route_select FROM $realtime_table WHERE journey_ref IN ($placeholders) AND updated_at >= %s AND expected_time IS NOT NULL";
		$params = array_merge($lookup_refs, array($updated_after));
		$rows = $wpdb->get_results($wpdb->prepare($query, ...$params), ARRAY_A);

		$replacement_route_overlap = array();
		foreach ((array) $rows as $row) {
			$source_ref = trim((string) $row['journey_ref']);
			if (!isset($replacement_refs_by_lookup[$source_ref]) || !empty($row['is_cancelled']) || self::is_realtime_extra_train_row($row)) {
				continue;
			}
			if (!empty($row['service_date']) && (string) $row['service_date'] !== (string) $service_date) {
				continue;
			}
			$stop_code = strtolower(trim((string) $row['stop_code']));
			foreach (array_keys($replacement_refs_by_lookup[$source_ref]) as $scheduled_ref) {
				$key = $scheduled_ref . '|' . $stop_code;
				$cell = isset($times[$key]) ? $times[$key] : array();
				if (!empty($cell['arrival']) || !empty($cell['departure'])) {
					$replacement_route_overlap[$source_ref] = true;
					break;
				}
			}
		}

		$added_times = array();
		$delays = array();
		$extra_stops = array();
		$route_displays = array();
		$now = new DateTimeImmutable('now', wp_timezone());
		foreach ((array) $rows as $row) {
		if (!empty($row['is_cancelled'])) {
				continue;
			}
			if (self::is_realtime_extra_train_row($row)) {
				continue;
			}
			if (!empty($row['service_date']) && (string) $row['service_date'] !== (string) $service_date) {
				continue;
			}

			$source_ref = trim((string) $row['journey_ref']);
			if (isset($replacement_refs_by_lookup[$source_ref]) && empty($replacement_route_overlap[$source_ref])) {
				continue;
			}
			$matched_refs = isset($journey_refs_by_lookup[$source_ref]) ? array_keys($journey_refs_by_lookup[$source_ref]) : array();
			// A bare train number can map to more than one selected timetable run.
			// Do not attach its added stops unless the database reference is exact.
			if (count($matched_refs) !== 1 && isset($journey_by_ref[$source_ref])) {
				$matched_refs = array($source_ref);
			}
			if (count($matched_refs) !== 1) {
				continue;
			}

			$journey_ref = $matched_refs[0];
			if (!empty($row['route_display'])) {
				$route_displays[$journey_ref] = (string) $row['route_display'];
			}
			$stop_code = strtolower(trim((string) $row['stop_code']));
			$journey_stop_key = $journey_ref . '|' . $stop_code;
			$scheduled_cell = isset($times[$journey_stop_key]) ? $times[$journey_stop_key] : array();
			$has_scheduled_time = !empty($scheduled_cell['arrival']) || !empty($scheduled_cell['departure']);
			if ($stop_code === '' || $has_scheduled_time) {
				continue;
			}
			try {
				$expected = new DateTimeImmutable((string) $row['expected_time'], wp_timezone());
			} catch (Exception $e) {
				continue;
			}
			if ($expected < $now->modify('-1 hour')) {
				continue;
			}

			$station_name = $wpdb->get_var($wpdb->prepare(
				'SELECT station_name FROM ' . self::table('stations') . ' WHERE LOWER(station_code) = %s LIMIT 1',
				$stop_code
			));
			if ($station_name === null || $station_name === '') {
				continue;
			}

			$after_order = -1;
			foreach ($stops as $stop_index => $stop) {
				$key = $journey_ref . '|' . $stop['station_code'];
				$cell = isset($times[$key]) ? $times[$key] : array();
				$scheduled_time = !empty($cell['departure']) ? $cell['departure'] : (isset($cell['arrival']) ? $cell['arrival'] : '');
				$scheduled_ts = $scheduled_time !== '' ? self::time_str_to_seconds_timestamp($scheduled_time, $service_date) : null;
				if ($scheduled_ts !== null && $scheduled_ts <= $expected->getTimestamp()) {
					$after_order = $stop_index;
				}
			}

			$key = $journey_ref . '|' . $stop_code;
			$delay_seconds = (int) $row['delay_seconds'];
			$scheduled_time = $expected->setTimestamp($expected->getTimestamp() - $delay_seconds);
			$time = $scheduled_time->format('H:i');
			$added_times[$key] = array('arrival' => $time, 'departure' => $time, 'is_extra_stop' => true);
			$delays[$key] = array(
				'delay_seconds' => $delay_seconds,
				'is_cancelled' => !empty($row['is_cancelled']),
				'is_extra_stop' => true,
				'arrival_cancelled' => isset($row['arrival_cancelled']) ? $row['arrival_cancelled'] : null,
				'departure_cancelled' => isset($row['departure_cancelled']) ? $row['departure_cancelled'] : null,
				'route_display' => isset($row['route_display']) ? (string) $row['route_display'] : '',
			);
			$extra_stops[$stop_code] = array(
				'station_code' => $stop_code,
				'station_name' => $station_name,
				'expected_time' => (string) $row['expected_time'],
				'after_order' => $after_order,
			);
		}

		return array($added_times, $delays, array_values($extra_stops), $route_displays);
	}

	private static function is_realtime_extra_train_row(array $row) {
		$journey_ref = isset($row['journey_ref']) ? trim((string) $row['journey_ref']) : '';
		return !empty($row['is_extra_train']) ||
			(isset($row['change_type']) && in_array((int) $row['change_type'], array(24, 31), true)) ||
			self::extract_base_train_number($journey_ref) !== null;
	}

	private static function sanitize_realtime_station_cancellation(array $row) {
		$change_type = isset($row['change_type']) ? (int) $row['change_type'] : 0;
		if ($change_type === 32) {
			$row['is_cancelled'] = 1;
			$row['arrival_cancelled'] = 0;
			$row['departure_cancelled'] = 1;
			return $row;
		}
		if ($change_type === 39) {
			$row['is_cancelled'] = 0;
			$row['arrival_cancelled'] = 1;
			$row['departure_cancelled'] = 0;
			return $row;
		}

		// The realtime daemon stores prioritized cancellation types as WT=62.
		$is_cancellation_change = in_array($change_type, array(25, 44, 62), true);
		// Some feeds store an explicit cancellation flag without a change type.
		$has_untyped_cancellation = $change_type === 0 && !empty($row['is_cancelled']);
		if ($is_cancellation_change || $has_untyped_cancellation) {
			return $row;
		}

		$row['is_cancelled'] = 0;
		if (isset($row['arrival_cancelled'])) {
			$row['arrival_cancelled'] = 0;
		}
		if (isset($row['departure_cancelled'])) {
			$row['departure_cancelled'] = 0;
		}
		return $row;
	}

	private static function get_realtime_extra_train_columns(array $journeys, array $stops, array $times, $service_date) {
		global $wpdb;
		$extra_journeys = array(); $extra_times = array(); $extra_delays = array(); $extra_stops = array();
		$base_journeys = array();
		foreach ($journeys as $journey) {
			$n = ltrim(trim((string) $journey['train_number']), '0');
			if ($n !== '') {
				$base_journeys[$n] = $journey;
			}
		}
		if (empty($base_journeys)) return array($extra_journeys, $extra_times, $extra_delays, $extra_stops);
		$table = $wpdb->prefix . 'ovhi_realtime_delays';
		if (!(bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) return array($extra_journeys, $extra_times, $extra_delays, $extra_stops);

		/*
		 * Explicit extra-train flags and recognized replacement numbers are
		 * separate runs. Their base number is used only to select the timetable.
		 */
		$realtime_columns = $wpdb->get_col("DESCRIBE $table", 0);
		$has_route_column = in_array('route_display', (array) $realtime_columns, true);
		$route_select = $has_route_column ? 'route_display' : "'' AS route_display";
		$rows = $wpdb->get_results($wpdb->prepare("SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, is_extra_train, change_type, $route_select FROM $table WHERE updated_at >= %s AND expected_time IS NOT NULL AND (is_extra_train = 1 OR change_type IN (24, 31) OR journey_ref REGEXP '^(1[0-9]{5}|2[0-9]{5}|3[0-9]{5}|69[0-9]{4}|7[0-4][0-9]{4})$')", gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS))), ARRAY_A);
		if (empty($rows)) return array($extra_journeys, $extra_times, $extra_delays, $extra_stops);

		$timezone = wp_timezone();
		$now = new DateTimeImmutable('now', $timezone);
		$today_at_five = new DateTimeImmutable($now->format('Y-m-d') . ' 05:00:00', $timezone);
		$window_start = $now < $today_at_five ? $today_at_five->modify('-1 day') : $today_at_five;
		$window_end = $window_start->modify('+1 day');
		$grouped = array();

		foreach ((array) $rows as $row) {
			// A train number is reused every day.  Never attach today's live run
			// to another selected timetable date.
			if (!empty($row['service_date']) && (string) $row['service_date'] !== (string) $service_date) continue;
			$number = trim((string) $row['journey_ref']);
			$base_number = self::extract_base_train_number($number);
			$target_base = $base_number !== null ? $base_number : ltrim($number, '0');
			if (!isset($base_journeys[$target_base])) continue;
			try {
				$expected = new DateTimeImmutable((string) $row['expected_time'], wp_timezone());
			} catch (Exception $e) {
				continue;
			}
			if ($expected >= $window_start && $expected < $window_end) {
				$grouped[$number][] = $row;
			}
		}

		foreach ($grouped as $number => $train_rows) {
			$base_number = self::extract_base_train_number($number);
			$target_base = $base_number !== null ? $base_number : ltrim($number, '0');
			$base = $base_journeys[$target_base];
			$base_ref = (string) $base['journey_ref'];
			$virtual_ref = 'ovtd-extra:' . $number;

			// Routevolgorde van de basisrit ophalen
			$stop_orders = array();
			$base_stop_times = array();
			foreach ($wpdb->get_results($wpdb->prepare('SELECT station_code, stop_order, arrival_seconds, departure_seconds FROM ' . self::table('journey_stops') . ' WHERE journey_ref = %s', $base_ref), ARRAY_A) as $sr) {
				$stop_orders[strtolower((string) $sr['station_code'])] = (int) $sr['stop_order'];
				$base_stop_times[strtolower((string) $sr['station_code'])] = max((int) $sr['arrival_seconds'], (int) $sr['departure_seconds']);
			}

			// Bepaal de eerste daadwerkelijk aangedane halte van deze extra trein voor vertrektijd & sortering
			$anchor_row = null;
			$anchor_order = PHP_INT_MAX;
			foreach ($train_rows as $row) {
				$scode = strtolower(trim((string) $row['stop_code']));
				if (isset($stop_orders[$scode]) && $stop_orders[$scode] < $anchor_order) {
					$anchor_order = $stop_orders[$scode];
					$anchor_row = $row;
				}
			}

			if ($anchor_row !== null) {
				$departure_ts = (new DateTimeImmutable((string) $anchor_row['expected_time'], wp_timezone()))->getTimestamp();
			} else {
				$departure_ts = null;
				foreach ($train_rows as $row) {
					$ts = (new DateTimeImmutable((string) $row['expected_time'], wp_timezone()))->getTimestamp();
					$departure_ts = $departure_ts === null ? $ts : min($departure_ts, $ts);
				}
			}

			$local = (new DateTimeImmutable('@' . $departure_ts))->setTimezone(wp_timezone());
			$virtual = $base;
			$virtual['journey_ref'] = $virtual_ref;
			$virtual['train_number'] = $number;
			$virtual['is_extra_train'] = true;
			$virtual['departure_seconds'] = (int) $local->format('G') * HOUR_IN_SECONDS + (int) $local->format('i') * MINUTE_IN_SECONDS;
			$extra_journeys[] = $virtual;

			// Uitsluitend de daadwerkelijk gemelde haltes van deze extra trein vullen
			foreach ($train_rows as $row) {
				$row_scode = strtolower(trim((string) $row['stop_code']));
				$station_name = $wpdb->get_var($wpdb->prepare('SELECT station_name FROM ' . self::table('stations') . ' WHERE LOWER(station_code) = %s LIMIT 1', $row_scode));
				if ($station_name === null || $station_name === '') continue;
				$found_in_grid = false;
				$expected = new DateTimeImmutable((string) $row['expected_time'], wp_timezone());
				$scheduled = $expected->modify(((int) $row['delay_seconds'] < 0 ? '+' : '-') . abs((int) $row['delay_seconds']) . ' seconds');
				foreach ($stops as $stop) {
					if (strtolower((string) $stop['station_code']) === $row_scode) {
						$time = $scheduled->format('H:i');
						$extra_times[$virtual_ref . '|' . $stop['station_code']] = array('arrival' => $time, 'departure' => $time);
						$extra_delays[$virtual_ref . '|' . $row_scode] = array(
							'delay_seconds' => (int) $row['delay_seconds'],
							'is_cancelled'  => !empty($row['is_cancelled']),
							'route_display' => isset($row['route_display']) ? (string) $row['route_display'] : '',
						);
						$found_in_grid = true;
						break;
					}
				}
				if (!$found_in_grid) {
					/* The live feed supplies the factual stop list.  Resolve a name
					 * from the imported station table and retain the event time as an
					 * ordering hint for the route grid. */
					$time = $scheduled->format('H:i');
					$extra_times[$virtual_ref . '|' . $row_scode] = array('arrival' => $time, 'departure' => $time);
					$extra_delays[$virtual_ref . '|' . $row_scode] = array(
						'delay_seconds' => (int) $row['delay_seconds'],
						'is_cancelled'  => !empty($row['is_cancelled']),
						'route_display' => isset($row['route_display']) ? (string) $row['route_display'] : '',
					);
					$live_seconds = (int) (new DateTimeImmutable((string) $row['expected_time'], wp_timezone()))->format('G') * HOUR_IN_SECONDS + (int) (new DateTimeImmutable((string) $row['expected_time'], wp_timezone()))->format('i') * MINUTE_IN_SECONDS;
					$after_order = -1;
					foreach ($base_stop_times as $base_code => $base_seconds) {
						if ($base_seconds >= 0 && $base_seconds <= $live_seconds && isset($stop_orders[$base_code])) $after_order = max($after_order, $stop_orders[$base_code]);
					}
					$extra_stops[$row_scode] = array(
						'station_code' => $row_scode,
						'station_name' => $station_name,
						'expected_time' => (string) $row['expected_time'],
						'after_order' => $after_order,
					);
				}
			}
		}
		return array($extra_journeys, $extra_times, $extra_delays, array_values($extra_stops));
	}

	/** Add genuinely new InfoPlus stops to the selected timetable route.
	 *
	 * The database intentionally stores a stop-level live record, not a copied
	 * timetable.  Expected time is therefore the only reliable ordering signal
	 * for a stop absent from IFF.  It gives a stable, useful order for detours
	 * and added calls without changing the static timetable itself.
	 */
	private static function merge_realtime_extra_stops(array $stops, array $extra_stops) {
		if (empty($extra_stops)) return $stops;
		$combined = array();
		foreach ($stops as $index => $stop) {
			$stop['_ovtd_live_order'] = $index * 10000;
			$combined[strtolower((string) $stop['station_code'])] = $stop;
		}
		foreach ($extra_stops as $extra) {
			$code = strtolower(trim((string) $extra['station_code']));
			if ($code === '' || isset($combined[$code])) continue;
			try {
				$dt = new DateTimeImmutable((string) $extra['expected_time'], wp_timezone());
				// Put a live-only stop directly after the last planned stop that
				// precedes it in the matched base run.  Its own time keeps several
				// added calls in their InfoPlus order.
				$after_order = isset($extra['after_order']) ? (int) $extra['after_order'] : -1;
				$order = ($after_order * 10000) + 1 + ((int) $dt->format('G') * 60) + (int) $dt->format('i');
			} catch (Exception $e) {
				$order = count($stops) * 10000;
			}
			$combined[$code] = array(
				'station_code' => $code,
				'station_name' => (string) $extra['station_name'],
				'stop_order' => count($combined),
				'_ovtd_live_order' => $order,
			);
		}
		usort($combined, function ($a, $b) { return ((int) $a['_ovtd_live_order']) <=> ((int) $b['_ovtd_live_order']); });
		foreach ($combined as $index => &$stop) {
			$stop['stop_order'] = $index;
			unset($stop['_ovtd_live_order']);
		}
		unset($stop);
		return array_values($combined);
	}
	private static function get_realtime_delays_for_journeys(array $journeys, array $stops, $service_date = '') {
		global $wpdb;
		$realtime_table = $wpdb->prefix . 'ovhi_realtime_delays';
		$st_codes = array_unique(array_filter(array_map('strtolower', wp_list_pluck($stops, 'station_code'))));
		$lookup_journey_refs = array();
		$scheduled_refs_by_lookup = array();
		$scheduled_journey_refs = array();
		$replacement_refs_by_lookup = array();
		$journey_number_counts = array();
		$scheduled_numbers = array();
		foreach ($journeys as $journey) {
			$number = self::normalize_train_number(isset($journey['train_number']) ? $journey['train_number'] : '');
			if ($number !== '') {
				$scheduled_numbers[$number] = true;
				$journey_number_counts[$number] = isset($journey_number_counts[$number]) ? $journey_number_counts[$number] + 1 : 1;
			}
		}
		foreach ($journeys as $journey) {
			$scheduled_ref = isset($journey['journey_ref']) ? trim((string) $journey['journey_ref']) : '';
			if ($scheduled_ref === '') {
				continue;
			}
			$scheduled_journey_refs[$scheduled_ref] = true;
			$candidates = array($scheduled_ref);
			if (!empty($journey['train_number'])) {
				$candidates[] = trim((string) $journey['train_number']);
			}
			foreach (array_values(array_unique(array_filter($candidates, 'strlen'))) as $candidate) {
				foreach (self::get_realtime_journey_ref_variants($candidate) as $variant) {
					$lookup_journey_refs[] = $variant;
					if (!isset($scheduled_refs_by_lookup[$variant])) {
						$scheduled_refs_by_lookup[$variant] = array();
					}
					$scheduled_refs_by_lookup[$variant][] = $scheduled_ref;
				}
			}
			$train_number = self::normalize_train_number(isset($journey['train_number']) ? $journey['train_number'] : '');
			if ($train_number === '' || $journey_number_counts[$train_number] !== 1) {
				continue;
			}
			foreach (self::get_replacement_train_number_variants($train_number) as $replacement_number) {
				if (isset($scheduled_numbers[$replacement_number])) {
					continue;
				}
				$lookup_journey_refs[] = $replacement_number;
				$scheduled_refs_by_lookup[$replacement_number][] = $scheduled_ref;
				$replacement_refs_by_lookup[$replacement_number][$scheduled_ref] = true;
			}
		}
		$lookup_journey_refs = array_values(array_unique($lookup_journey_refs));
		if (empty($lookup_journey_refs) || empty($st_codes)) {
			return array();
		}
		$route_journey_refs = array_keys($scheduled_journey_refs);
		$route_placeholders = implode(',', array_fill(0, count($route_journey_refs), '%s'));
		$route_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT journey_ref, LOWER(station_code) AS station_code FROM ' . self::table('journey_stops') . ' WHERE journey_ref IN (' . $route_placeholders . ')',
				$route_journey_refs
			),
			ARRAY_A
		);
		$scheduled_route_stops = array();
		foreach ((array) $route_rows as $route_row) {
			$scheduled_route_stops[$route_row['journey_ref']][(string) $route_row['station_code']] = true;
		}
		$delays = array();
		// Try local DB table first
		if ((bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $realtime_table))) {
			/* OV Trein Dienstregeling may be updated before OV Halte Importer
			 * has had a chance to run its schema migration.  Keep the whole
			 * timetable usable against that older table schema. */
			$realtime_columns = $wpdb->get_col("DESCRIBE $realtime_table", 0);
			$has_event_columns = in_array('arrival_cancelled', (array) $realtime_columns, true) && in_array('departure_cancelled', (array) $realtime_columns, true);
			$j_placeholders = implode(',', array_fill(0, count($lookup_journey_refs), '%s'));
			$s_placeholders = implode(',', array_fill(0, count($st_codes), '%s'));
			$two_hours_ago = gmdate('Y-m-d H:i:s', time() - (2 * HOUR_IN_SECONDS));
			$params = array_merge($lookup_journey_refs, $st_codes, array($two_hours_ago));
			$event_select = $has_event_columns ? 'arrival_cancelled, departure_cancelled' : 'NULL AS arrival_cancelled, NULL AS departure_cancelled';
			$route_select = in_array('route_display', (array) $realtime_columns, true) ? 'route_display' : "'' AS route_display";
			$query = "SELECT journey_ref, stop_code, delay_seconds, is_cancelled, expected_time, service_date, change_type, platform_changed, $event_select, $route_select FROM $realtime_table WHERE journey_ref IN ($j_placeholders) AND stop_code IN ($s_placeholders) AND updated_at >= %s";
			$rows = $wpdb->get_results($wpdb->prepare($query, ...$params), ARRAY_A);
			if (!empty($rows)) {
				/*
				 * Zelfde matchingsprincipe als OV Halte Importer en Ovalino Map:
				 * een journey_ref/stop_code-match is geldig, met specificiteit
				 * als veiligheidsnet tegen hergebruikte treinnummers.
				 */
				usort($rows, function ($a, $b) {
					$a_specificity = substr_count((string) $a['journey_ref'], ':');
					$b_specificity = substr_count((string) $b['journey_ref'], ':');
					return $b_specificity <=> $a_specificity;
				});

				foreach ($rows as $r) {
					$r = self::sanitize_realtime_station_cancellation($r);
					$is_replacement = isset($replacement_refs_by_lookup[$r['journey_ref']]) && !isset($scheduled_journey_refs[$r['journey_ref']]);
					if ($is_replacement) {
						continue;
					}
					/* A stale or misconfigured upstream cancellation flag must not
					 * turn a spoorwijziging into 'Rijdt niet' in the timetable. */
					if (in_array((int) $r['change_type'], array(20, 21, 23), true) || !empty($r['platform_changed'])) {
						$r['is_cancelled'] = 0;
					}
					// Records from before the event-level migration still contain
					// only is_cancelled. WT32/WT39 nonetheless tell us exactly
					// which half of the station call was cancelled.
					if ($r['arrival_cancelled'] === null && $r['departure_cancelled'] === null) {
						if ((int) $r['change_type'] === 32) {
							$r['arrival_cancelled'] = 0;
							$r['departure_cancelled'] = 1;
						} elseif ((int) $r['change_type'] === 39) {
							$r['arrival_cancelled'] = 1;
							$r['departure_cancelled'] = 0;
						}
					}
					if ($service_date !== '' && !empty($r['service_date']) && (string) $r['service_date'] !== (string) $service_date) {
						continue;
					}
					$stop_code_lower = strtolower($r['stop_code']);
					$matched_refs = isset($scheduled_refs_by_lookup[$r['journey_ref']]) ? array_values(array_unique($scheduled_refs_by_lookup[$r['journey_ref']])) : array();
					if (count($matched_refs) > 1) {
						// A bare train number can be reused by multiple timetable
						// records. Keep an exact journey_ref match, but never fan a
						// cancellation or delay out to every matching timetable run.
						$matched_refs = isset($scheduled_journey_refs[$r['journey_ref']]) ? array($r['journey_ref']) : array();
					}
					if ($is_replacement) {
						$matched_refs = array_values(array_filter($matched_refs, function ($matched_ref) use ($scheduled_route_stops, $stop_code_lower) {
							return isset($scheduled_route_stops[$matched_ref][$stop_code_lower]);
						}));
					}

					foreach ($matched_refs as $matched_ref) {
						$key = $matched_ref . '|' . $stop_code_lower;
						if (!isset($delays[$key]) || $is_replacement) {
							$delays[$key] = $r;
						}
					}
				}
			}
		}

		return $delays;
	}

	private static function get_delay_info_for_journey(array $delays, $journey_ref, $station_code) {
		$journey_ref = trim((string) $journey_ref);
		$station_code = strtolower(trim((string) $station_code));
		if ($journey_ref === '') {
			return null;
		}

		$candidates = array();
		foreach (self::get_realtime_journey_ref_variants($journey_ref) as $variant) {
			if ($station_code !== '') {
				$candidates[] = $variant . '|' . $station_code;
			}
		}

		foreach (array_values(array_unique(array_filter($candidates, 'strlen'))) as $candidate) {
			if (isset($delays[$candidate]) && is_array($delays[$candidate])) {
				return $delays[$candidate];
			}
		}

		return null;
	}

	public static function extract_base_train_number($train_num) {
		$train_num = trim((string) $train_num);
		if (ctype_digit($train_num)) {
			$rest = null;
			if (strlen($train_num) === 6) {
				$val = (int) $train_num;
				if (($val >= 100000 && $val <= 399999) || ($val >= 700000 && $val <= 749999)) {
					$rest = substr($train_num, 1);
				} elseif ($val >= 690000 && $val <= 699999) {
					$rest = substr($train_num, 2);
				}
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

	public static function get_replacement_train_number_variants($train_number) {
		$train_number = self::normalize_train_number($train_number);
		if ($train_number === '' || !ctype_digit($train_number) || (int) $train_number < 1) {
			return array();
		}

		// InfoPlus replacement ranges: 1xxxxx-3xxxxx, 69xxxx, and 700000-749999.
		$number = (int) $train_number;
		$variants = array();
		if ($number <= 99999) {
			foreach (array('1', '2', '3') as $prefix) {
				$variants[] = $prefix . str_pad($train_number, 5, '0', STR_PAD_LEFT);
			}
		}
		if ($number <= 49999) {
			$variants[] = '7' . str_pad($train_number, 5, '0', STR_PAD_LEFT);
		}
		if ($number <= 9999) {
			$variants[] = '69' . str_pad($train_number, 4, '0', STR_PAD_LEFT);
		}

		return array_values(array_unique(array_filter($variants, function ($variant) {
			return self::extract_base_train_number($variant) !== null;
		})));
	}

	private static function get_realtime_journey_ref_variants($journey_ref) {
		$journey_ref = trim((string) $journey_ref);
		if ($journey_ref === '') {
			return array();
		}

		$variants = array($journey_ref);
		if (strpos($journey_ref, ':') !== false) {
			$parts = explode(':', $journey_ref);
			$last_part = trim((string) end($parts));
			if ($last_part !== '' && $last_part !== $journey_ref) {
				$variants[] = $last_part;
			}
		}

		return array_values(array_unique($variants));
	}

	private static function format_time_with_realtime_delay($time_str, $delay_info) {
		if (empty($time_str) || !$delay_info) {
			return $time_str;
		}
		if (!empty($delay_info['is_cancelled'])) {
			return '<span style="color: #d93025; font-weight: bold;"><s style="color: #d93025;">' . $time_str . '</s><br /><span class="ov-cancelled" style="font-size: 11px;">Rijdt niet</span></span>';
		}
		$delay_seconds = (int) $delay_info['delay_seconds'];
		if ($delay_seconds > 0) {
			$delay_min = round($delay_seconds / 60);
			if ($delay_min > 0) {
				return $time_str . ' <span class="ov-delay" style="color: #d93025; font-size: 11px; font-weight: bold;">+' . $delay_min . '</span>';
			}
		}
		return $time_str;
	}



	private static function day_group_key($date) {
		$day = (int) gmdate('N', strtotime($date));
		return $day >= 1 && $day <= 5 ? 'weekday' : ($day === 6 ? 'saturday' : 'sunday');
	}

	private static function service_day_order_seconds($seconds) {
		$seconds = (int) $seconds;
		if ($seconds >= 0 && $seconds < self::SERVICE_DAY_START_SECONDS) {
			return $seconds + DAY_IN_SECONDS;
		}
		return $seconds;
	}

	private static function format_seconds($seconds) {
		$seconds = (int) $seconds;
		$seconds = $seconds % DAY_IN_SECONDS;
		if ($seconds < 0) {
			$seconds += DAY_IN_SECONDS;
		}
		return sprintf('%02d:%02d', floor($seconds / HOUR_IN_SECONDS), floor(($seconds % HOUR_IN_SECONDS) / MINUTE_IN_SECONDS));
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
			'.ovtd-wrapper{max-width:100%;overflow:hidden;color:#861121;}
			.ovtd-form{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;margin:0 0 24px;}
			.ovtd-form label{display:flex;flex-direction:column;gap:5px;font-family:circularstd-bold,sans-serif;font-size:14px;color:#861121;}
			.ovtd-form select{min-width:260px;max-width:100%;padding:9px 10px;border:1px solid rgba(134,17,33,.25);border-radius:8px;background:#fff;color:#861121;}
			.ovtd-form button{padding:10px 18px;border:0;border-radius:999px;background:#861121;color:#fff;font-family:circularstd-bold,sans-serif;cursor:pointer;}
			.ovtd-quick-switch{display:flex;gap:7px;align-items:center;}
			.ovtd-quick-date{display:inline-flex;align-items:center;justify-content:center;min-height:34px;padding:7px 13px;border-radius:999px;background:rgba(134,17,33,.08);color:#861121;font-family:circularstd-bold,sans-serif;font-size:13px;text-decoration:none;border:1px solid rgba(134,17,33,.16);}
			.ovtd-quick-date.is-active{background:#861121;color:#fff;}
			.ovtd-quick-date.is-disabled{opacity:.38;}
			.ovtd-line-heading{display:flex;gap:12px;align-items:center;margin:0 0 18px;}
			.ovtd-meta-container{margin-left:auto;display:flex;flex-direction:column;align-items:flex-end;gap:6px;}
			.ovtd-operator-logo{max-width:40px;max-height:40px;width:auto;height:auto;object-fit:contain;}
			.ovtd-print{padding:0 14px;height:38px;border:0;border-radius:999px;background:#fff;color:#861121;font-family:circularstd-bold,sans-serif;cursor:pointer;border:1px solid rgba(134,17,33,.15);}
			.ovtd-schedule .ovtd-trip-trigger{appearance:none!important;-webkit-appearance:none!important;display:inline!important;background:transparent!important;border:0!important;border-radius:0!important;box-shadow:none!important;margin:0!important;min-height:0!important;min-width:0!important;padding:0!important;color:inherit!important;font:inherit!important;line-height:inherit!important;text-align:inherit!important;white-space:inherit!important;text-decoration:none!important;vertical-align:baseline!important;cursor:pointer!important;}
			.ovtd-schedule .ovtd-trip-trigger:focus-visible{outline:2px solid #174a7e!important;outline-offset:2px;border-radius:3px!important;}
			.ovtd-trip-time-trigger{vertical-align:baseline;}
			.ovtd-badge{min-width:38px;height:38px;padding:0 8px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;font-family:circularstd-bold,sans-serif;font-size:14px;}
			.ovtd-route{font-family:circularstd-bold,sans-serif;font-size:18px;color:#861121;}
			.ovtd-variant,.ovtd-valid-dates{font-family:circularstd-bold,sans-serif;font-size:11px;line-height:1.35;color:#861121;margin-top:2px;}
			.ovtd-table-shell{display:flex;align-items:center;gap:10px;max-width:100%;}
			.ovtd-table-wrap{flex:1 1 auto;min-width:0;overflow-x:auto;padding-bottom:8px;}
			.ovtd-grid{display:grid;grid-template-columns:minmax(180px,1.2fr) repeat(var(--ovtd-columns),minmax(108px,.45fr));min-width:max-content;}
			.ovtd-grid.ovtd-density-dense{grid-template-columns:minmax(170px,1.1fr) repeat(var(--ovtd-columns),minmax(100px,.4fr));}
			.ovtd-grid.ovtd-density-ultra-dense{grid-template-columns:minmax(160px,1fr) repeat(var(--ovtd-columns),minmax(96px,.35fr));}
			.ovtd-stop,.ovtd-time{padding:7px 5px;border-bottom:1px solid rgba(134,17,33,.13);font-size:14px;white-space:nowrap;}
			.ovtd-stop{position:sticky;left:0;background:#fff;z-index:1;font-weight:700;box-shadow:2px 0 4px rgba(0,0,0,.08);}
			.ovtd-station-link{color:inherit;text-decoration:underline;text-decoration-color:rgba(134,17,33,.35);text-underline-offset:2px;}
			.ovtd-station-link:hover{text-decoration-color:currentColor;}
			.ovtd-time{text-align:center;}
			.ov-delay{display:inline-block;margin-left:2px;color:#d93025;font-weight:700;font-size:11px;}
			.ovtd-time-label{font-weight:700;}
			.ovtd-time-value{font-variant-numeric:tabular-nums;}
			.ovtd-time.ovtd-current-trip,.ovtd-head.ovtd-current-trip{background:rgba(134,17,33,.075);}
			.ovtd-head{font-weight:700;color:#5d0e18;}
			.ovtd-scroll{width:30px;height:44px;border:0;border-radius:999px;background:#861121;color:#fff;font-size:28px;cursor:pointer;}
			.ovtd-mobile-cards{display:none;}
			.ovtd-mobile-card{border:1px solid rgba(134,17,33,.14);border-radius:14px;padding:11px 12px;margin:0 0 12px;}
			.ovtd-mobile-card-head{display:flex;gap:9px;align-items:center;font-family:circularstd-bold,sans-serif;color:#861121;}
			.ovtd-mobile-badge{min-width:30px;height:30px;border-radius:999px;display:inline-flex;align-items:center;justify-content:center;font-size:13px;}
			.ovtd-trip-presentation{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,1fr);align-items:center;gap:12px;margin:9px 0 10px;padding:8px 9px;border-radius:9px;background:#f7f8fa;color:#24292e;font:12px/1.35 Arial,sans-serif;}
			.ovtd-trip-presentation[hidden],.ovtd-trip-train-type[hidden],.ovtd-consist-visual[hidden],.ovtd-trip-information[hidden]{display:none !important;}
			.ovtd-trip-consist{min-width:0;}
			.ovtd-trip-train-type{margin-bottom:5px;font-size:13px;}
			.ovtd-consist-visual{display:flex;align-items:flex-end;gap:0;max-width:100%;overflow-x:auto;padding:3px 2px 4px;}
			.ovtd-consist-unit{display:inline-flex;flex:0 0 auto;flex-direction:column;align-items:center;gap:2px;min-width:74px;color:#24292e;font-size:10px;font-weight:700;line-height:1.2;text-align:center;}
			.ovtd-consist-image{display:block;width:auto;max-width:280px;height:48px;object-fit:contain;}
			.ovtd-consist-label{max-width:140px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
			.ovtd-consist-coupler{display:block;flex:0 0 10px;height:2px;margin:0 1px 13px;background:#59616b;}
			.ovtd-trip-information{min-width:0;margin-top:0;}
			.ovtd-trip-information-row{display:flex;justify-content:space-between;gap:12px;padding:3px 0;border-top:1px solid rgba(36,41,46,.06);}
			.ovtd-trip-information-label{font-weight:700;}
			.ovtd-trip-information-value{text-align:right;}
			.ovtd-trip-dialog{width:min(760px,calc(100vw - 32px));max-width:760px;max-height:90vh;overflow:auto;padding:20px;border:0;border-radius:16px;color:#24292e;box-shadow:0 16px 48px rgba(0,0,0,.25);}
			.ovtd-trip-dialog::backdrop{background:rgba(0,0,0,.58);}
			.ovtd-trip-dialog-panel{position:relative;padding-top:20px;}
			.ovtd-trip-dialog-close{position:absolute;top:-15px;right:-12px;width:36px;height:36px;border:0;border-radius:50%;background:#f1f2f4;color:#333;font-size:25px;line-height:1;cursor:pointer;}
			.ovtd-trip-dialog .ovtd-mobile-card{display:block;margin:0;}
			.ovtd-mobile-stop-row{display:flex;justify-content:space-between;border-top:1px solid rgba(134,17,33,.1);padding:7px 0;}
			@media (orientation:portrait){.ovtd-table-shell{display:none}.ovtd-mobile-cards{display:block}.ovtd-trip-presentation{grid-template-columns:minmax(0,1fr);align-items:stretch}.ovtd-trip-information{margin-top:5px}}
			@media (max-width: 640px){.ovtd-consist-image{max-width:230px;height:42px}.ovtd-trip-dialog{padding:14px}.ovtd-trip-dialog-panel{padding-top:18px}}
			.ovtd-print-schedule { display: none; }
			@media print {
				@page { size: landscape; margin: 8mm; }
				html { margin: 0 !important; }
				body.ovtd-printing-active > :not(.ovtd-print-schedule) {
					display: none !important;
				}
				body.ovtd-printing-active {
					margin: 0 !important;
					padding: 0 !important;
					background: #fff !important;
				}
				.ovtd-schedule { display: none !important; }
				.ovtd-print-schedule {
					display: block !important;
					font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif !important;
					-webkit-print-color-adjust: exact !important;
					print-color-adjust: exact !important;
				}
				.ovtd-print-chunk {
					page-break-inside: avoid;
					break-inside: avoid;
					margin-bottom: 16px !important;
				}
				.ovtd-print-grid {
					display: grid !important;
					min-width: max-content !important;
					width: max-content !important;
					grid-template-columns: minmax(150px, 1.4fr) repeat(var(--ovtd-columns), minmax(48px, 1fr)) !important;
					border: 1px solid #cbd5e1 !important;
					border-radius: 4px !important;
					overflow: visible !important;
				}
				.ovtd-print-grid .ovtd-stop {
					position: static !important;
					box-shadow: none !important;
					background: #fff !important;
					border-right: 2px solid #cbd5e1 !important;
					font-weight: bold !important;
					text-align: left !important;
					white-space: normal !important;
					font-size: 10px !important;
					padding: 5px 8px !important;
				}
				.ovtd-print-grid .ovtd-time {
					text-align: center !important;
					white-space: nowrap !important;
					font-size: 10px !important;
					padding: 5px 8px !important;
				}
				.ovtd-print-grid .ovtd-stop, .ovtd-print-grid .ovtd-time {
					border-bottom: 1px solid #e2e8f0 !important;
					color: #000 !important;
					line-height: 1.1 !important;
				}
				.ovtd-print-grid .ovtd-head {
					position: static !important;
					background: #f1f5f9 !important;
					color: #1e293b !important;
					font-weight: bold !important;
					border-bottom: 2px solid #cbd5e1 !important;
				}
				.ovtd-print-grid .ovtd-row-even {
					background: #f8fafc !important;
				}
				.ovtd-print-grid .ovtd-row-odd {
					background: #ffffff !important;
				}
				.ovtd-line-heading {
					display: flex !important;
					margin: 0 0 12px !important;
					align-items: center !important;
					border-bottom: 2px solid #861121 !important;
					padding-bottom: 8px !important;
				}
				.ovtd-badge {
					display: inline-flex !important;
					border-radius: 6px !important;
					width: auto !important;
					min-width: 32px !important;
					height: 32px !important;
					padding: 0 6px !important;
					font-weight: bold !important;
					font-size: 14px !important;
					margin-right: 12px !important;
					-webkit-print-color-adjust: exact !important;
					print-color-adjust: exact !important;
				}
				.ovtd-route {
					font-size: 16px !important;
					font-weight: bold !important;
					color: #861121 !important;
				}
				.ovtd-variant, .ovtd-valid-dates {
					font-size: 10px !important;
					margin-top: 1px !important;
					color: #555 !important;
				}
			}'
		);

		wp_register_script('ovtd-frontend', false, array(), self::VERSION, true);
		wp_enqueue_script('ovtd-frontend');
		wp_add_inline_script(
			'ovtd-frontend',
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
				function scheduleParams(schedule){
					return {
						transit_product:schedule.dataset.analyticsProduct||'',
						line_or_connection:schedule.dataset.analyticsLineOrConnection||'',
						service_ref:schedule.dataset.analyticsServiceRef||'',
						direction:schedule.dataset.analyticsDirection||'',
						service_date:schedule.dataset.analyticsServiceDate||'',
						route:schedule.dataset.analyticsRoute||''
					};
				}
				function trackScheduleViews(){
					document.querySelectorAll('.ovtd-schedule[data-analytics-product]').forEach(function(schedule){
						trackEvent('schedule_search',scheduleParams(schedule));
					});
				}
				if(document.readyState==='loading'){
					document.addEventListener('DOMContentLoaded',trackScheduleViews);
				}else{
					trackScheduleViews();
				}
				document.addEventListener('click',function(event){
					var target=event.target&&event.target.closest?event.target:null;
					if(!target){return;}
					var directionButton=target.closest('.ovtd-opposite');
					if(directionButton){
						var wrapper=directionButton.closest('.ovtd-wrapper');
						var schedule=wrapper?wrapper.querySelector('.ovtd-schedule[data-analytics-product]'):null;
						if(schedule){
							var params=scheduleParams(schedule);
							params.previous_direction=params.direction;
							params.direction=directionButton.dataset.analyticsDirection||'';
							trackEvent('schedule_direction_change',params);
						}
					}
				});
				var compositionQueue=[];
				var compositionRequestsActive=0;
				function renderCompositionImages(details,units){
					var visual=details.querySelector('.ovtd-consist-visual');
					if(!visual){visual=document.createElement('div');visual.className='ovtd-consist-visual';var consist=details.querySelector('.ovtd-trip-consist')||details;consist.appendChild(visual);}
					visual.replaceChildren();
					(units||[]).forEach(function(unit){
						if(!unit||typeof unit!=='object'){return;}
									var label=String(unit.label||[unit.type,unit.designation,unit.number].filter(Boolean).join(' ')).trim();
									if(!label){return;}
									if(visual.childElementCount){var coupler=document.createElement('span');coupler.className='ovtd-consist-coupler';coupler.setAttribute('aria-hidden','true');visual.appendChild(coupler);}
						var piece=document.createElement('span');piece.className='ovtd-consist-unit';
						if(unit.image_url){var image=document.createElement('img');image.className='ovtd-consist-image';image.alt=label;image.loading='eager';image.decoding='async';image.src=String(unit.image_url);piece.appendChild(image);}
						var name=document.createElement('span');name.className='ovtd-consist-label';name.textContent=label;piece.appendChild(name);visual.appendChild(piece);
					});
					visual.hidden=!visual.childElementCount;
				}
				function renderTrainInformation(details,information){
					information=information&&typeof information==='object'?information:{};
					var facilities=Array.isArray(information.facilities)?information.facilities.map(function(value){
						var key=String(value||'').trim().toUpperCase().replace(/[_-]+/g,' ');
						var labels={'STILTE':'Stiltezone aanwezig','STILTEZONE':'Stiltezone aanwezig','STROOM':'Stopcontacten','TOEGANKELIJK':'Rolstoeltoegankelijk','FIETS':'Fiets mag mee (buiten de spits)'};
						return labels[key]||key.toLowerCase().replace(/(^|\s)\S/g,function(character){return character.toUpperCase();});
					}).filter(Boolean):[];
					var crowd=String(information.crowd||'').trim();
					var seats=information.seats!==null&&information.seats!==''&&isFinite(Number(information.seats))&&Number(information.seats)>=0?Number(information.seats)+' zitplaatsen':'';
					var bicycleSpaces=information.bicycle_spaces!==null&&information.bicycle_spaces!==''&&isFinite(Number(information.bicycle_spaces))&&Number(information.bicycle_spaces)>=0?Number(information.bicycle_spaces)+' fietsplaatsen':'';
					var values=[];
					if(crowd){values.push(['Verwachte drukte',crowd]);}
					if(seats){values.push(['Zitplaatsen',seats]);}
					if(bicycleSpaces){values.push(['Fiets',bicycleSpaces]);}
					if(facilities.length){values.push(['Overige voorzieningen',facilities.join(', ')]);}
					var container=details.querySelector('[data-ovtd-train-information]');
					if(!container){container=document.createElement('div');container.className='ovtd-trip-information';container.setAttribute('data-ovtd-train-information','');details.appendChild(container);}
					container.setAttribute('role','group');
					container.setAttribute('aria-label','Treininformatie');
					container.replaceChildren();
					if(!values.length){container.hidden=true;return;}
					values.forEach(function(row){
						var element=document.createElement('div');element.className='ovtd-trip-information-row';
						var label=document.createElement('span');label.className='ovtd-trip-information-label';label.textContent=row[0];
						var value=document.createElement('span');value.className='ovtd-trip-information-value';value.textContent=row[1];
						element.appendChild(label);element.appendChild(value);container.appendChild(element);
					});
					container.hidden=false;
				}
				function runCompositionQueue(){
					while(compositionRequestsActive<2&&compositionQueue.length){
						(function(task){
							compositionRequestsActive++;
							var details=task.details;
							var body=new URLSearchParams({action:'ovtd_get_train_composition',train_number:details.dataset.trainNumber||'',station_code:details.dataset.stationCode||'',timestamp:details.dataset.timestamp||''});
							fetch(task.schedule.dataset.ovtdAjaxUrl,{method:'POST',credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:body.toString()})
								.then(function(response){return response.json().then(function(data){if(!response.ok){throw new Error('HTTP '+response.status);}return data;});})
								.then(function(payload){
									if(!payload||!payload.success||!payload.data){throw new Error('Geen treinpresentatie ontvangen.');}
									var type=String(payload.data.train_type||'').trim();
									var typeNode=details.querySelector('.ovtd-trip-train-type');
									if(type){if(!typeNode){typeNode=document.createElement('div');typeNode.className='ovtd-trip-train-type';var consist=details.querySelector('.ovtd-trip-consist')||details;consist.insertBefore(typeNode,consist.firstChild);}typeNode.replaceChildren(document.createTextNode('Treintype: '));var typeStrong=document.createElement('strong');typeStrong.textContent=type;typeNode.appendChild(typeStrong);typeNode.hidden=false;}
									if(Array.isArray(payload.data.composition)&&payload.data.composition.length){renderCompositionImages(details,payload.data.composition);}
									renderTrainInformation(details,payload.data.information);
									details.hidden=false;
									details.dataset.requested='2';
								})
								.catch(function(error){details.dataset.requested='0';details.dataset.requestFailed='1';if(window.console&&console.warn){console.warn('OV Trein Dienstregeling: NS-treininfo kon niet worden geladen.',error);}})
								.finally(function(){compositionRequestsActive--;runCompositionQueue();});
						})(compositionQueue.shift());
					}
				}
				function loadTripComposition(card,schedule){
					var details=card&&card.querySelector?card.querySelector('[data-ovtd-composition]'):null;
					if(!details||details.dataset.requested==='1'||details.dataset.requested==='2'||details.dataset.requestFailed==='1'){return;}
					if(!details.dataset.trainNumber||!details.dataset.stationCode||!details.dataset.timestamp||!schedule.dataset.ovtdAjaxUrl){return;}
					var timestamp=parseInt(details.dataset.timestamp,10);
					if(!timestamp||Math.abs(timestamp-(Date.now()/1000))>86400){return;}
					details.dataset.requested='1';
					compositionQueue.push({details:details,schedule:schedule});runCompositionQueue();
				}
				document.querySelectorAll('.ovtd-schedule').forEach(function(schedule){
					var cards=schedule.querySelectorAll('.ovtd-mobile-card[data-ovtd-trip-card]');
					var cardsContainer=schedule.querySelector('.ovtd-mobile-cards');
					if('IntersectionObserver' in window&&cardsContainer){
						var observer=new IntersectionObserver(function(entries){entries.forEach(function(entry){if(entry.isIntersecting){observer.unobserve(entry.target);loadTripComposition(entry.target,schedule);}});},{rootMargin:'500px 0px'});
						cards.forEach(function(card){observer.observe(card);});
					}else if(cardsContainer&&window.getComputedStyle(cardsContainer).display!=='none'){
						Array.prototype.slice.call(cards,0,3).forEach(function(card){loadTripComposition(card,schedule);});
					}
					var dialog=schedule.querySelector('.ovtd-trip-dialog');
					if(dialog){dialog.addEventListener('click',function(event){if(event.target===dialog){dialog.close();}});}
				});
				document.addEventListener('click',function(event){
					var trigger=event.target&&event.target.closest?event.target.closest('.ovtd-trip-trigger[data-ovtd-trip-trigger]'):null;
					if(!trigger){return;}
					var schedule=trigger.closest('.ovtd-schedule');
					var dialog=schedule?schedule.querySelector('.ovtd-trip-dialog'):null;
					var tripIndex=trigger.dataset.ovtdTripTrigger||'';
					var card=schedule?Array.prototype.find.call(schedule.querySelectorAll('.ovtd-mobile-card[data-ovtd-trip-card]'),function(item){return item.dataset.ovtdTripCard===tripIndex;}):null;
					if(!dialog||!card){return;}
					var content=dialog.querySelector('.ovtd-trip-dialog-content');
					var detailCard=card.cloneNode(true);
					content.replaceChildren(detailCard);
					if(!dialog.open){dialog.showModal();}
					loadTripComposition(detailCard,schedule);
				});
				window.addEventListener('beforeprint',function(){
					var schedule=document.querySelector('.ovtd-schedule[data-analytics-product]');
					if(schedule){trackEvent('schedule_print',scheduleParams(schedule));}
				});
				(function(){
					var originalParent=null;
					var originalSibling=null;
					var schedule=null;
					window.addEventListener('beforeprint',function(){
						schedule=document.querySelector('.ovtd-print-schedule');
						if(!schedule){return;}
						originalParent=schedule.parentNode;
						originalSibling=schedule.nextSibling;
						document.body.classList.add('ovtd-printing-active');
						document.body.appendChild(schedule);
					});
					window.addEventListener('afterprint',function(){
						if(!schedule||!originalParent){return;}
						if(originalSibling){
							originalParent.insertBefore(schedule,originalSibling);
						}else{
							originalParent.appendChild(schedule);
						}
						document.body.classList.remove('ovtd-printing-active');
					});
				})();

				function update(shell){
					var wrap=shell.querySelector('.ovtd-table-wrap');
					var left=shell.querySelector('.ovtd-scroll-left');
					var right=shell.querySelector('.ovtd-scroll-right');
					if(!wrap||!left||!right){return;}
					var max=wrap.scrollWidth-wrap.clientWidth;
					var has=max>2;
					left.style.display=has?'flex':'none';
					right.style.display=has?'flex':'none';
				}
				function scrollToCurrent(shell){
					var current=parseInt(shell.dataset.ovtdCurrentTime,10);
					if(isNaN(current)){return;}
					var cells=shell.querySelectorAll('.ovtd-grid > .ovtd-time[data-ovtd-departure]');
					var target=cells[cells.length-1];
					for(var i=0;i<cells.length;i++){var dep=parseInt(cells[i].dataset.ovtdDeparture,10);if(!isNaN(dep)&&dep>=current){target=cells[i];break;}}
					var wrap=shell.querySelector('.ovtd-table-wrap');
					if(wrap&&target){wrap.scrollTo({left:Math.max(0,target.offsetLeft-120),behavior:'smooth'});}
					shell.querySelectorAll('.ovtd-current-trip').forEach(function(el){el.classList.remove('ovtd-current-trip');});
					if(target){target.classList.add('ovtd-current-trip');}
				}
				document.querySelectorAll('.ovtd-table-shell').forEach(function(shell){
					shell.querySelectorAll('[data-ovtd-scroll]').forEach(function(btn){
						btn.addEventListener('click',function(){
							var wrap=shell.querySelector('.ovtd-table-wrap');
							var dir=parseInt(btn.getAttribute('data-ovtd-scroll'),10)||1;
							if(wrap){wrap.scrollBy({left:dir*240,behavior:'smooth'});}
						});
					});
					update(shell); scrollToCurrent(shell);
				});
			})();"
		);
	}
}

OV_Trein_Dienstregeling::init();

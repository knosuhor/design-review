<?php
/**
 * Plugin Name:       Design Review – komentarze na stronie
 * Description:       Pozwala komentować stronę w widoku recenzji Design Review: wstawia skrypt warstwy komentarzy i zezwala na wyświetlanie strony w ramce widoku recenzji (nagłówek CSP frame-ancestors). Zwykli odwiedzający nie widzą żadnej zmiany. Po zakończeniu przeglądu po prostu wyłącz wtyczkę.
 * Version:           1.1.0
 * Requires at least: 5.0
 * Requires PHP:      7.0
 * License:           MIT
 * Text Domain:       design-review
 */

if (!defined('ABSPATH')) {
	exit;
}

/*
 * Adres Design Review wpisany przy pobieraniu wtyczki z aplikacji. Można go
 * zmienić w Ustawienia → Design Review (wartość z ustawień ma pierwszeństwo).
 */
define('DESIGN_REVIEW_DEFAULT_ORIGIN', '__DESIGN_REVIEW_ORIGIN__');
define('DESIGN_REVIEW_OPTION', 'design_review_origin');

/**
 * Sprowadza adres do samego originu (schemat + host + port). Zwraca '' dla
 * adresu nieprawidłowego – wtedy wtyczka nic nie robi.
 */
function design_review_normalize_origin($raw) {
	$raw = trim((string) $raw);
	if ($raw === '') {
		return '';
	}
	if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
		$raw = 'https://' . $raw;
	}
	$parts = parse_url($raw);
	if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
		return '';
	}
	$scheme = strtolower($parts['scheme']);
	if ($scheme !== 'https' && $scheme !== 'http') {
		return '';
	}
	$host = strtolower($parts['host']);
	if (!preg_match('/^(?:[a-z0-9-]+\.)*[a-z0-9-]+$|^\[[0-9a-f:.]+\]$/', $host)) {
		return '';
	}
	$port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
	return $scheme . '://' . $host . $port;
}

/** Aktualny adres Design Review; '' = wtyczka nieaktywna. */
function design_review_origin() {
	$saved = get_option(DESIGN_REVIEW_OPTION, false);
	return design_review_normalize_origin($saved === false ? DESIGN_REVIEW_DEFAULT_ORIGIN : $saved);
}

/* ------------------------------------------------------------------------
 * Nagłówki: zgoda na wyświetlanie w ramce widoku recenzji.
 *
 * Gdy odpowiedź ma CSP z dyrektywą frame-ancestors, przeglądarki pomijają
 * X-Frame-Options – także ten dodany przez nginx albo hosting, którego PHP
 * nie może usunąć. 'self' zostaje, więc podgląd w edytorze Elementora i inne
 * ramki z tej samej domeny działają jak dotąd; obce strony nadal nie mogą
 * osadzić witryny.
 * --------------------------------------------------------------------- */

/**
 * Dopisuje origin do dyrektywy frame-ancestors w istniejącej polityce CSP.
 * Zwraca [polityka, czy_miała_frame_ancestors].
 */
function design_review_patch_policy($policy, $origin) {
	$found = false;
	$patched = preg_replace_callback(
		'/(^|;)(\s*)frame-ancestors\b([^;]*)/i',
		function ($m) use ($origin, &$found) {
			$found = true;
			$sources = trim($m[3]);
			if ($sources === '' || stripos($sources, "'none'") !== false) {
				$sources = "'self' " . $origin;
			} elseif (stripos(' ' . $sources . ' ', ' ' . $origin . ' ') === false) {
				$sources .= ' ' . $origin;
			}
			return $m[1] . $m[2] . 'frame-ancestors ' . $sources;
		},
		$policy
	);
	return array($patched, $found);
}

function design_review_send_headers() {
	$origin = design_review_origin();
	if ($origin === '' || headers_sent()) {
		return;
	}

	// Polityki CSP ustawione już przez WordPressa lub inne wtyczki.
	$policies = array();
	foreach (headers_list() as $line) {
		if (stripos($line, 'content-security-policy:') === 0) {
			$policies[] = trim(substr($line, strlen('content-security-policy:')));
		}
	}

	$has_frame_ancestors = false;
	if ($policies) {
		header_remove('Content-Security-Policy');
		foreach ($policies as $policy) {
			list($policy, $found) = design_review_patch_policy($policy, $origin);
			$has_frame_ancestors = $has_frame_ancestors || $found;
			header('Content-Security-Policy: ' . $policy, false);
		}
	}
	if (!$has_frame_ancestors) {
		header("Content-Security-Policy: frame-ancestors 'self' " . $origin, false);
	}

	// X-Frame-Options ustawiony z PHP (np. wtyczka bezpieczeństwa) i tak jest
	// pomijany przy frame-ancestors, ale starsze przeglądarki go respektują.
	header_remove('X-Frame-Options');
}
// Późno, żeby widzieć nagłówki dodane przez inne wtyczki (wp_headers itp.).
add_action('send_headers', 'design_review_send_headers', 9999);

/* ------------------------------------------------------------------------
 * Skrypt ładujący warstwę komentarzy.
 *
 * Nie wstawia <script src> wprost: zwykły odwiedzający niczego nie pobiera
 * z serwera Design Review. W ramce widoku recenzji kod warstwy przychodzi
 * od widoku przez postMessage, więc strona nie łączy się z serwerem Design
 * Review – omija to blokadę Local Network Access w Chrome/Brave, gdy serwer
 * ma adres prywatny (np. w sieci Tailscale).
 * Atrybuty wyłączają opóźnianie i łączenie skryptów w popularnych wtyczkach
 * optymalizujących (WP Rocket, LiteSpeed, Autoptimize, Cloudflare Rocket Loader).
 * --------------------------------------------------------------------- */

function design_review_print_loader() {
	$origin = design_review_origin();
	if ($origin === '' || is_admin()) {
		return;
	}
	$json = json_encode($origin, JSON_UNESCAPED_SLASHES);
	echo "\n<script id=\"design-review-loader\" data-cfasync=\"false\" data-no-optimize=\"1\" data-no-defer=\"1\" data-no-minify=\"1\" nowprocket>\n"
		. "/* Design Review – warstwa komentarzy; działa tylko w ramce widoku recenzji. */\n"
		. "(function (o) {\n"
		. "  var a = location.ancestorOrigins;\n"
		. "  if (window.top === window || (a && a.length && a[0] !== o)) return;\n"
		. "  var done = false;\n"
		. "  function run(code) {\n"
		. "    if (done) return;\n"
		. "    done = true;\n"
		. "    var s = document.createElement('script');\n"
		. "    s.setAttribute('data-origin', o);\n"
		. "    if (code) s.text = code; else { s.src = o + '/annotator.js'; s.async = true; }\n"
		. "    (document.head || document.documentElement).appendChild(s);\n"
		. "  }\n"
		. "  addEventListener('message', function (e) {\n"
		. "    var d = e.data;\n"
		. "    if (e.source === parent && e.origin === o && d && d.ns === 'design-review'\n"
		. "      && d.type === 'annotator-code' && typeof d.code === 'string') run(d.code);\n"
		. "  });\n"
		. "  parent.postMessage({ ns: 'design-review', type: 'need-annotator' }, o);\n"
		. "  setTimeout(function () { run(''); }, 5000);\n"
		. '})(' . $json . ");\n"
		. "</script>\n";
}
add_action('wp_footer', 'design_review_print_loader', 99);

function design_review_rocket_exclusions($list) {
	$list = is_array($list) ? $list : array();
	$list[] = 'design-review-loader';
	$list[] = 'annotator.js';
	return $list;
}
add_filter('rocket_delay_js_exclusions', 'design_review_rocket_exclusions');
add_filter('rocket_exclude_js', 'design_review_rocket_exclusions');
add_filter('rocket_excluded_inline_js_content', 'design_review_rocket_exclusions');

/* ------------------------------------------------------------------------
 * Ustawienia → Design Review
 * --------------------------------------------------------------------- */

function design_review_sanitize($value) {
	$value = trim((string) $value);
	if ($value === '') {
		return '';
	}
	$origin = design_review_normalize_origin($value);
	if ($origin === '') {
		add_settings_error(DESIGN_REVIEW_OPTION, 'invalid', 'Nieprawidłowy adres Design Review – podaj np. https://review.example.com');
		return get_option(DESIGN_REVIEW_OPTION, '');
	}
	return $origin;
}

function design_review_register_settings() {
	register_setting('design_review', DESIGN_REVIEW_OPTION, array(
		'type'              => 'string',
		'sanitize_callback' => 'design_review_sanitize',
		'default'           => '',
	));
}
add_action('admin_init', 'design_review_register_settings');

function design_review_menu() {
	add_options_page('Design Review', 'Design Review', 'manage_options', 'design-review', 'design_review_settings_page');
}
add_action('admin_menu', 'design_review_menu');

function design_review_action_links($links) {
	array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=design-review')) . '">Ustawienia</a>');
	return $links;
}
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'design_review_action_links');

/** Czy działa wtyczka cache stron (wtedy nagłówki mogą nie docierać). */
function design_review_page_cache_plugin() {
	if (defined('WP_ROCKET_VERSION')) return 'WP Rocket';
	if (defined('LSCWP_V')) return 'LiteSpeed Cache';
	if (defined('W3TC')) return 'W3 Total Cache';
	if (defined('WPFC_MAIN_PATH')) return 'WP Fastest Cache';
	if (function_exists('wp_cache_phase2')) return 'WP Super Cache';
	if (defined('WP_CACHE') && WP_CACHE) return 'cache stron (WP_CACHE)';
	return '';
}

/**
 * Pobiera stronę główną tak, jak zobaczy ją przeglądarka (razem z nagłówkami
 * dodanymi przez serwer) i ocenia, czy widok recenzji może ją osadzić.
 */
function design_review_check_headers($origin) {
	$response = wp_remote_get(home_url('/'), array(
		'timeout'     => 15,
		'redirection' => 3,
		'headers'     => array('Cache-Control' => 'no-cache'),
	));
	if (is_wp_error($response)) {
		return array('status' => 'unknown', 'message' => 'Nie udało się pobrać strony głównej z serwera: ' . $response->get_error_message() . '. Sprawdź w widoku recenzji, czy strona się wyświetla.');
	}
	$xfo = wp_remote_retrieve_header($response, 'x-frame-options');
	$csp = wp_remote_retrieve_header($response, 'content-security-policy');
	$xfo = is_array($xfo) ? implode(', ', $xfo) : (string) $xfo;
	$csps = is_array($csp) ? $csp : ($csp === '' ? array() : array($csp));

	$with_fa = array();
	foreach ($csps as $policy) {
		if (preg_match('/(?:^|;)\s*frame-ancestors\b([^;]*)/i', $policy, $m)) {
			$with_fa[] = trim($m[1]);
		}
	}
	$details = 'X-Frame-Options: ' . ($xfo === '' ? '—' : $xfo) . ' · CSP frame-ancestors: ' . ($with_fa ? implode(' | ', $with_fa) : '—');

	if (!$with_fa) {
		if ($xfo === '') {
			return array('status' => 'ok', 'message' => 'Strona nie blokuje ramek. ' . $details);
		}
		$cache = design_review_page_cache_plugin();
		return array('status' => 'error', 'message' => 'Nagłówek wtyczki nie dociera do przeglądarki, a serwer wysyła X-Frame-Options – strona nie wyświetli się w widoku recenzji. '
			. ($cache ? 'Prawdopodobnie stronę podaje ' . $cache . ' z pamięci podręcznej: wyczyść cache albo wyłącz go na czas przeglądu. ' : 'Być może stronę podaje cache serwera. ')
			. $details);
	}
	foreach ($with_fa as $sources) {
		if (stripos(' ' . $sources . ' ', ' ' . $origin . ' ') === false && stripos($sources, '*') === false) {
			return array('status' => 'error', 'message' => 'Serwer (nginx, hosting albo Cloudflare) wysyła własną regułę frame-ancestors bez adresu Design Review. Przy kilku regułach przeglądarka wymaga spełnienia wszystkich, więc wtyczka jej nie poluzuje – trzeba dopisać ' . $origin . ' w konfiguracji serwera. ' . $details);
		}
	}
	return array('status' => 'ok', 'message' => 'Widok recenzji może wyświetlić stronę. ' . $details);
}

function design_review_settings_page() {
	if (!current_user_can('manage_options')) {
		return;
	}
	$origin = design_review_origin();
	$saved = get_option(DESIGN_REVIEW_OPTION, false);
	$value = $saved === false ? design_review_normalize_origin(DESIGN_REVIEW_DEFAULT_ORIGIN) : $saved;
	$check = null;
	if ($origin !== '' && isset($_GET['design_review_check']) && check_admin_referer('design_review_check')) {
		$check = design_review_check_headers($origin);
	}
	$colors = array('ok' => '#00a32a', 'error' => '#d63638', 'unknown' => '#dba617');
	?>
	<div class="wrap">
		<h1>Design Review</h1>
		<p>Wtyczka pozwala recenzentom komentować tę stronę w widoku recenzji Design Review.
			Zwykli odwiedzający nie widzą żadnej zmiany. Po zakończeniu przeglądu wyłącz wtyczkę.</p>
		<?php settings_errors(DESIGN_REVIEW_OPTION); ?>
		<form method="post" action="options.php">
			<?php settings_fields('design_review'); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="design-review-origin">Adres Design Review</label></th>
					<td>
						<input type="url" class="regular-text code" id="design-review-origin"
							name="<?php echo esc_attr(DESIGN_REVIEW_OPTION); ?>"
							value="<?php echo esc_attr($value); ?>" placeholder="https://review.example.com">
						<p class="description">Sam adres aplikacji, bez ścieżki. Puste pole wyłącza działanie wtyczki.</p>
					</td>
				</tr>
			</table>
			<?php submit_button('Zapisz'); ?>
		</form>

		<?php if ($origin !== '') : ?>
			<h2>Sprawdzenie</h2>
			<p>Pobiera stronę główną z nagłówkami dodanymi przez serwer i ocenia, czy widok recenzji może ją wyświetlić.</p>
			<p><a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('options-general.php?page=design-review&design_review_check=1'), 'design_review_check')); ?>">Sprawdź nagłówki</a></p>
			<?php if ($check) : ?>
				<div style="border-left:4px solid <?php echo esc_attr($colors[$check['status']]); ?>;background:#fff;padding:.6em 1em;max-width:60em">
					<p><?php echo esc_html($check['message']); ?></p>
				</div>
			<?php endif; ?>
			<?php $cache = design_review_page_cache_plugin(); if ($cache) : ?>
				<p><strong>Uwaga:</strong> działa <?php echo esc_html($cache); ?>. Strony podawane z pamięci podręcznej
					mogą nie mieć nagłówka zezwalającego na ramkę – po włączeniu wtyczki wyczyść cache.</p>
			<?php endif; ?>
			<p class="description">Jeśli wcześniej skrypt Design Review był wklejony ręcznie (Elementor → Custom Code, WPCode),
				usuń go – wtyczka wstawia go sama.</p>
		<?php endif; ?>
	</div>
	<?php
}

function design_review_uninstall() {
	delete_option(DESIGN_REVIEW_OPTION);
}
register_uninstall_hook(__FILE__, 'design_review_uninstall');

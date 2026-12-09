<?php
/**
 * Surveillance des mises à jour du thème et des extensions.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Recipes;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * Après une mise à jour (ou l'activation, la désactivation d'une extension,
 * un changement de thème), relit le code HTML des pages de l'assistant de
 * compatibilité, sans navigateur, et le compare à celui relevé lors de la
 * dernière analyse : seuls les nouveaux scripts justifient de relancer
 * l'analyse. L'administrateur est alors prévenu par un message.
 *
 * Mécanisme générique : il compare des numéros de version et des listes de
 * scripts (identifiant ou adresse), sans connaître aucun thème ni extension.
 * L'analyse elle-même reste lancée par l'administrateur (elle a besoin d'un
 * navigateur) ; rien n'est appliqué automatiquement.
 */
final class UpdateWatch
{
	public const OPTION = 'celeris_update_watch';

	public const CRON_HOOK = 'celeris_update_watch';

	/** Paramètre ajouté aux adresses relues : la page est générée, jamais lue dans le cache. */
	private const SCAN_PARAM = 'celeris-scan';

	/** Nouveaux scripts affichés au plus dans le message. */
	private const MAX_LISTED = 12;

	private const DISMISS_ACTION = 'celeris_update_watch_dismiss';

	public static function register(): void
	{
		add_action('upgrader_process_complete', [self::class, 'schedule'], 20);
		add_action('activated_plugin', [self::class, 'schedule']);
		add_action('deactivated_plugin', [self::class, 'schedule']);
		add_action('switch_theme', [self::class, 'schedule']);
		add_action(self::CRON_HOOK, [self::class, 'run']);
		add_action('admin_init', [self::class, 'ensureDaily']);
		add_action('admin_notices', [self::class, 'notice']);
		add_action('admin_post_' . self::DISMISS_ACTION, [self::class, 'dismiss']);
	}

	/**
	 * Contrôle quotidien (mises à jour faites hors de l'administration : FTP, outil d'hébergement).
	 */
	public static function ensureDaily(): void
	{
		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
		}
	}

	/**
	 * Programme un contrôle dans une minute (le nouveau code est alors chargé).
	 */
	public static function schedule(): void
	{
		$next = wp_next_scheduled(self::CRON_HOOK, ['soon']);
		if ($next === false) {
			wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::CRON_HOOK, ['soon']);
		}
	}

	public static function deactivate(): void
	{
		wp_clear_scheduled_hook(self::CRON_HOOK);
		wp_clear_scheduled_hook(self::CRON_HOOK, ['soon']);
		wp_clear_scheduled_hook(self::CRON_HOOK, ['baseline']);
	}

	/**
	 * État enregistré.
	 *
	 * @return array{versions: array<string, string>, baseline: list<string>, baseline_date: int, changes: list<string>, new_scripts: list<string>, checked: int, notice: bool, analyzed: bool}
	 */
	public static function state(): array
	{
		$stored = get_option(self::OPTION);
		$stored = is_array($stored) ? $stored : [];

		return [
			'versions'      => is_array($stored['versions'] ?? null) ? array_map('strval', $stored['versions']) : [],
			'baseline'      => is_array($stored['baseline'] ?? null) ? array_values(array_map('strval', $stored['baseline'])) : [],
			'baseline_date' => (int) ($stored['baseline_date'] ?? 0),
			'changes'       => is_array($stored['changes'] ?? null) ? array_values(array_map('strval', $stored['changes'])) : [],
			'new_scripts'   => is_array($stored['new_scripts'] ?? null) ? array_values(array_map('strval', $stored['new_scripts'])) : [],
			'checked'       => (int) ($stored['checked'] ?? 0),
			'notice'        => !empty($stored['notice']),
			'analyzed'      => !empty($stored['analyzed']),
		];
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function save(array $state): void
	{
		update_option(self::OPTION, $state, false);
	}

	/**
	 * Une analyse de l'assistant vient d'être faite : versions actuelles notées,
	 * message retiré, scripts des pages relevés comme référence (en tâche de fond).
	 */
	public static function recordAnalysis(): void
	{
		$state             = self::state();
		$state['versions'] = self::versions();
		$state['changes']  = [];
		$state['new_scripts'] = [];
		$state['notice']   = false;
		$state['analyzed'] = true;
		self::save($state);

		if (wp_next_scheduled(self::CRON_HOOK, ['baseline']) === false) {
			wp_schedule_single_event(time(), self::CRON_HOOK, ['baseline']);
		}
	}

	/**
	 * Tâche planifiée : référence après une analyse, ou contrôle après une mise à jour.
	 */
	public static function run(string $mode = ''): void
	{
		$state = self::state();

		if ($mode === 'baseline') {
			$state['baseline']      = self::scan();
			$state['baseline_date'] = time();
			self::save($state);
			return;
		}

		$current = self::versions();

		// Premier passage : rien à comparer, les versions actuelles servent de point de départ.
		if ($state['versions'] === []) {
			$state['versions'] = $current;
			self::save($state);
			return;
		}

		$changes = self::describeChanges($state['versions'], $current);
		if ($changes === []) {
			return;
		}

		$state['versions'] = $current;
		// Changements d'avant gardés seulement si leur message n'a pas encore été vu.
		$state['changes']  = array_values(array_unique(array_merge($state['notice'] ? $state['changes'] : [], $changes)));
		$state['new_scripts'] = $state['notice'] ? $state['new_scripts'] : [];
		$state['checked']  = time();

		if ($state['baseline'] !== []) {
			$found                = array_values(array_diff(self::scan(), $state['baseline']));
			$state['new_scripts'] = array_values(array_unique(array_merge($state['new_scripts'], $found)));
			$state['notice']      = $state['new_scripts'] !== [];
		} else {
			// Jamais analysé : impossible de comparer, l'analyse est conseillée si des scripts sont retardés.
			$state['notice'] = !empty(Settings::get()['delay_js']);
		}

		self::save($state);
	}

	/**
	 * Versions du thème (parent et enfant) et des extensions actives, Celeris excepté.
	 *
	 * @return array<string, string>
	 */
	public static function versions(): array
	{
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$versions = [];
		$plugins  = get_plugins();
		$active   = (array) get_option('active_plugins', []);
		if (is_multisite()) {
			$active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
		}

		foreach (array_unique(array_map('strval', $active)) as $file) {
			if ($file === plugin_basename(\Celeris\PLUGIN_FILE) || !isset($plugins[$file])) {
				continue;
			}
			$versions['plugin:' . $file] = (string) ($plugins[$file]['Name'] ?? $file) . '|' . (string) ($plugins[$file]['Version'] ?? '');
		}

		foreach (array_unique([get_template(), get_stylesheet()]) as $slug) {
			$theme = wp_get_theme($slug);
			$versions['theme:' . $slug] = (string) $theme->get('Name') . '|' . (string) $theme->get('Version');
		}

		ksort($versions);

		return $versions;
	}

	/**
	 * Changements lisibles entre deux relevés de versions.
	 *
	 * @param array<string, string> $before
	 * @param array<string, string> $after
	 * @return list<string>
	 */
	public static function describeChanges(array $before, array $after): array
	{
		$changes = [];
		$label   = static fn(string $value): array => array_pad(explode('|', $value, 2), 2, '');

		foreach ($after as $key => $value) {
			[$name, $version] = $label($value);
			if (!isset($before[$key])) {
				/* translators: 1: plugin or theme name, 2: version. */
				$changes[] = sprintf(__('%1$s %2$s (added)', 'celeris-cache'), $name, $version);
				continue;
			}
			[, $old] = $label($before[$key]);
			if ($old !== $version) {
				/* translators: 1: plugin or theme name, 2: old version, 3: new version. */
				$changes[] = sprintf(__('%1$s %2$s → %3$s', 'celeris-cache'), $name, $old, $version);
			}
		}

		foreach (array_diff_key($before, $after) as $value) {
			[$name] = $label($value);
			/* translators: %s: plugin or theme name. */
			$changes[] = sprintf(__('%s (removed)', 'celeris-cache'), $name);
		}

		return $changes;
	}

	/**
	 * Scripts des pages de l'assistant, lus dans leur code HTML généré pour l'occasion.
	 *
	 * @return list<string>
	 */
	public static function scan(): array
	{
		$scripts = [];

		foreach (Assistant::suggestedPages() as $page) {
			// Adresse de ce site seulement (permalien filtré vers un autre domaine ou un autre port).
			if (!\Celeris\Urls::isOwnUrl((string) $page['url'])) {
				continue;
			}

			$response = wp_remote_get(
				add_query_arg(self::SCAN_PARAM, '1', (string) $page['url']),
				[
					'timeout'             => 20,
					'redirection'         => 0,
					'limit_response_size' => 2 * MB_IN_BYTES,
					'sslverify'           => \Celeris\Urls::verifyLocalSsl(),
					'cookies'             => [],
					'user-agent'  => 'Celeris update check',
					'headers'     => ['Accept' => 'text/html'],
				]
			);
			if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
				continue;
			}
			array_push($scripts, ...self::scriptsOf((string) wp_remote_retrieve_body($response)));
		}

		$scripts = array_values(array_unique($scripts));
		sort($scripts);

		return $scripts;
	}

	/**
	 * Scripts d'une page : identifiant, sinon chemin du fichier (sans paramètres).
	 * Les scripts sans identifiant ni fichier, et ceux de Celeris, sont ignorés.
	 *
	 * @return list<string>
	 */
	public static function scriptsOf(string $html): array
	{
		$found     = [];
		$processor = new \WP_HTML_Tag_Processor($html);

		while ($processor->next_tag('script')) {
			$id  = trim((string) $processor->get_attribute('id'));
			$src = $processor->get_attribute('src');
			$src = is_string($src) ? $src : $processor->get_attribute('data-celeris-src');

			if (str_starts_with($id, 'celeris') || $processor->get_attribute('data-celeris') !== null) {
				continue;
			}

			if ($id !== '') {
				$found[] = $id;
			} elseif (is_string($src) && $src !== '') {
				$path = (string) wp_parse_url($src, PHP_URL_PATH);
				if ($path !== '') {
					$found[] = $path;
				}
			}
		}

		return array_values(array_unique($found));
	}

	/**
	 * Message dans l'administration, sur les écrans où l'on gère les mises à jour.
	 */
	public static function notice(): void
	{
		if (!current_user_can('manage_options')) {
			return;
		}

		$state = self::state();
		if (!$state['notice']) {
			return;
		}

		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		$id     = $screen !== null ? (string) $screen->id : '';
		if (!in_array($id, ['dashboard', 'plugins', 'themes', 'update-core'], true) && !str_contains($id, \Celeris\Admin\Admin::SLUG)) {
			return;
		}

		$analyze = admin_url('admin.php?page=' . \Celeris\Admin\Admin::SLUG . '#compat');
		$dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION), self::DISMISS_ACTION);
		$listed  = array_slice($state['new_scripts'], 0, self::MAX_LISTED);
		?>
		<div class="notice notice-warning">
			<p><strong><?php esc_html_e('Celeris: the theme or plugins of the site have been updated.', 'celeris-cache'); ?></strong>
				<?php echo esc_html(implode(', ', $state['changes'])); ?></p>
			<?php if ($state['baseline'] !== []) : ?>
				<p><?php esc_html_e('New scripts appeared in the pages since the last compatibility analysis. Run the analysis again to check that the pages still display without waiting for the first gesture of the visitor.', 'celeris-cache'); ?></p>
				<p><?php echo esc_html(implode(', ', $listed)); ?><?php echo count($state['new_scripts']) > count($listed) ? ' …' : ''; ?></p>
			<?php else : ?>
				<p><?php esc_html_e('No compatibility analysis has been run on this site yet: run it to check that the pages display without waiting for the first gesture of the visitor.', 'celeris-cache'); ?></p>
			<?php endif; ?>
			<p>
				<a class="button button-primary" href="<?php echo esc_url($analyze); ?>"><?php esc_html_e('Open the compatibility assistant', 'celeris-cache'); ?></a>
				<a class="button" href="<?php echo esc_url($dismiss); ?>"><?php esc_html_e('Ignore', 'celeris-cache'); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Masque le message (jusqu'à la prochaine mise à jour qui apporte de nouveaux scripts).
	 */
	public static function dismiss(): void
	{
		if (!current_user_can('manage_options')) {
			wp_die(esc_html__('Sorry, you are not allowed to do that.', 'celeris-cache'), 403);
		}
		check_admin_referer(self::DISMISS_ACTION);

		$state = self::state();
		// Scripts signalés et ignorés : ajoutés à la référence, pour ne pas les signaler de nouveau.
		$state['baseline']    = array_values(array_unique(array_merge($state['baseline'], $state['new_scripts'])));
		$state['notice']      = false;
		$state['changes']     = [];
		$state['new_scripts'] = [];
		self::save($state);

		wp_safe_redirect(wp_get_referer() ?: admin_url());
		exit;
	}
}

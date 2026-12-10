<?php
/**
 * Branchement du vidage du cache sur les événements WordPress.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Hooks de vidage automatique du cache.
 */
final class Hooks
{
	/**
	 * Options dont la modification change l'apparence de tout le site.
	 */
	private const GLOBAL_OPTIONS = [
		'blogname',
		'blogdescription',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'permalink_structure',
		'category_base',
		'tag_base',
		'sidebars_widgets',
		'stylesheet',
		'template',
		'site_icon',
	];

	/**
	 * Préfixes d'options ayant le même effet (widgets, réglages du thème).
	 * Complétés par le filtre celeris_cache_global_option_prefixes.
	 */
	private const GLOBAL_OPTION_PREFIXES = [
		'widget_',
		'theme_mods_',
	];

	/**
	 * Configuration à réécrire à la requête suivante (extension ou thème changé).
	 */
	public const REFRESH_OPTION = 'celeris_config_refresh';

	/**
	 * Options qui modifient aussi la configuration du drop-in.
	 */
	private const CONFIG_OPTIONS = [
		'home',
		'siteurl',
		'blog_charset',
		'permalink_structure',
	];

	public static function register(): void
	{
		// Contenus.
		add_action('transition_post_status', [self::class, 'onTransition'], 10, 3);
		add_action('post_updated', [self::class, 'onPostUpdated'], 10, 3);
		add_action('wp_trash_post', [self::class, 'onTrash']);
		add_action('before_delete_post', [self::class, 'onDeletePost']);

		// Commentaires et avis produits.
		add_action('wp_set_comment_status', [self::class, 'onCommentStatus'], 10, 2);
		add_action('edit_comment', [self::class, 'onComment']);
		add_action('comment_post', [self::class, 'onCommentPost'], 10, 2);

		// Termes, menus, thème, extensions : tout le site est concerné.
		foreach (['created_term', 'edited_term', 'delete_term'] as $hook) {
			add_action($hook, [self::class, 'onTermChanged'], 10, 3);
		}
		foreach (['wp_update_nav_menu', 'wp_delete_nav_menu', 'customize_save_after', 'upgrader_process_complete'] as $hook) {
			add_action($hook, [self::class, 'purgeAll']);
		}
		// Changement de domaine : l'ancien n'est plus servi depuis le cache.
		add_action('update_option_home', [self::class, 'onHomeChanged'], 10, 2);
		// Vidage complet reporté par Purger::flush() (vidages automatiques rapprochés).
		add_action(Purger::DEFERRED_HOOK, [Purger::class, 'purgeAll']);
		foreach (['switch_theme', 'activated_plugin', 'deactivated_plugin'] as $hook) {
			add_action($hook, [self::class, 'onExtensionsChanged']);
		}
		// Après le chargement des modules de compatibilité de la requête suivante.
		add_action('wp_loaded', [self::class, 'maybeRefreshConfig']);

		add_action('updated_option', [self::class, 'onOptionUpdated']);
		add_action('added_option', [self::class, 'onOptionUpdated']);

		// Durée de vie : nettoyage horaire des pages expirées.
		add_action(Lifecycle::CRON_HOOK, [Purger::class, 'purgeExpired']);
		add_action(Lifecycle::CRON_HOOK, [Optimizer\Styles::class, 'cleanup']);
		add_action(Lifecycle::CRON_HOOK, [Vitals\Store::class, 'cleanup']);
		add_action(Lifecycle::CRON_HOOK, [Vitals\Beacon::class, 'cleanupAddressCounters']);
		add_action(Lifecycle::CRON_HOOK, [Config::class, 'rotateKeys']);
		add_action(Lifecycle::CRON_HOOK, [NginxServe::class, 'audit']);
	}

	/**
	 * Publication, mise à jour ou dépublication d'un contenu.
	 */
	public static function onTransition(string $newStatus, string $oldStatus, \WP_Post $post): void
	{
		if ($newStatus !== 'publish' && $oldStatus !== 'publish') {
			return;
		}

		if (wp_is_post_revision($post) !== false || wp_is_post_autosave($post) !== false) {
			return;
		}

		Purger::queuePost($post->ID);
	}

	/**
	 * Mise à jour d'un contenu : l'ancienne adresse doit aussi être vidée
	 * (changement de slug, de parent, passage en privé ou en brouillon).
	 *
	 * Après la mise à jour, get_permalink() d'un contenu non publié renvoie
	 * une adresse du type ?page_id=… : on calcule donc l'adresse publique
	 * telle qu'elle était avant.
	 */
	public static function onPostUpdated(int $postId, \WP_Post $after, \WP_Post $before): void
	{
		if ($before->post_status !== 'publish') {
			return;
		}

		$changed = $before->post_name !== $after->post_name
			|| $before->post_parent !== $after->post_parent
			|| $after->post_status !== 'publish';

		if ($changed) {
			Purger::queueUrls(Urls::publishedUrls($before));
		}
	}

	/**
	 * Mise à la corbeille d'un contenu publié : son adresse publique est vidée
	 * avant que WordPress ne renomme son slug (suffixe __trashed).
	 */
	public static function onTrash(int $postId): void
	{
		$post = get_post($postId);

		if ($post instanceof \WP_Post && $post->post_status === 'publish') {
			Purger::queueUrls(Urls::publishedUrls($post));
		}
	}

	/**
	 * Suppression définitive d'un contenu publié.
	 */
	public static function onDeletePost(int $postId): void
	{
		if (get_post_status($postId) === 'publish') {
			Purger::queuePost($postId);
		}
	}

	public static function onCommentStatus(int|string $commentId, string $status): void
	{
		self::onComment((int) $commentId);
	}

	public static function onCommentPost(int $commentId, int|string $approved): void
	{
		if ($approved === 1 || $approved === '1') {
			self::onComment($commentId);
		}
	}

	public static function onComment(int|string $commentId): void
	{
		$comment = get_comment((int) $commentId);

		if ($comment instanceof \WP_Comment) {
			Purger::queuePost((int) $comment->comment_post_ID);
		}
	}

	/**
	 * Vidage complet (hooks dont les arguments ne servent pas).
	 */
	public static function purgeAll(): void
	{
		Purger::queueAll();
	}

	/**
	 * Adresse du site changée de domaine : configuration et copies de l'ancien domaine supprimées.
	 * Sans cela, le drop-in, Apache et nginx continuaient de servir les pages figées de l'ancien
	 * domaine, s'il pointe encore vers ce serveur.
	 */
	public static function onHomeChanged(mixed $old, mixed $new): void
	{
		$oldHost = Engine\Request::normalizeHost((string) wp_parse_url((string) $old, PHP_URL_HOST));
		$newHost = Engine\Request::normalizeHost((string) wp_parse_url((string) $new, PHP_URL_HOST));

		if ($oldHost === '' || $oldHost === $newHost) {
			return;
		}

		// Nouveau domaine : son certificat sera essayé à nouveau (Urls::verifyLocalSsl()).
		delete_option(Urls::LOCAL_SSL_SEEN_OPTION);
		delete_transient(Urls::LOCAL_SSL_TRANSIENT);

		$config = Config::configDir() . $oldHost . '.php';
		if (is_file($config)) {
			wp_delete_file($config);
		}
		Filesystem::deleteTree(Config::cacheDir() . $oldHost . '/');
	}

	/**
	 * Terme créé, modifié ou supprimé : tout le cache est vidé, seulement pour une
	 * taxonomie affichée sur le site. Un terme créé par un utilisateur qui ne gère pas
	 * cette taxonomie (étiquette ajoutée par un Contributeur à son brouillon) ne vide
	 * rien : il n'apparaît nulle part avant la publication d'un contenu, qui vide alors
	 * ses propres pages.
	 */
	public static function onTermChanged(int $termId, int $ttId = 0, string $taxonomy = ''): void
	{
		$tax = get_taxonomy($taxonomy);
		if (!$tax instanceof \WP_Taxonomy || !is_taxonomy_viewable($tax)) {
			return;
		}

		// Terme créé par quelqu'un qui ne gère pas la taxonomie, y compris un visiteur anonyme (formulaire
		// public d'une extension) : il n'apparaît nulle part avant une publication, qui vide alors ses pages.
		// Une tâche planifiée ou WP-CLI (import) vident toujours.
		$automated = wp_doing_cron() || (defined('WP_CLI') && WP_CLI);
		if (current_action() === 'created_term' && !$automated && !current_user_can($tax->cap->manage_terms)) {
			return;
		}

		Purger::queueAll();
	}

	/**
	 * Extension activée ou désactivée, thème changé : vidage complet et
	 * configuration réécrite tout de suite, puis une seconde fois à la requête
	 * suivante. Les modules de compatibilité sont choisis au démarrage de la
	 * requête : pendant celle de l'activation, le module d'une extension qui
	 * vient d'être activée n'est pas encore chargé, et ses exclusions (pages,
	 * cookies) manqueraient à la configuration.
	 */
	public static function onExtensionsChanged(mixed $plugin = ''): void
	{
		$self = is_string($plugin) && $plugin === plugin_basename(PLUGIN_FILE);

		// Celeris lui-même désactivé : sa désactivation vient de tout retirer (configuration, bloc
		// .htaccess, cache, tâches) ; un vidage en fin de requête les recréerait.
		if (($self && doing_action('deactivated_plugin')) || Purger::$halted) {
			return;
		}

		Purger::queueAll(true);
		Recipes\Recipes::maybeCompile();

		// Celeris lui-même activé : la configuration vient d'être écrite.
		if ($self) {
			return;
		}

		update_option(self::REFRESH_OPTION, 1, true);
	}

	/**
	 * Seconde réécriture de la configuration, avec les modules de la nouvelle situation.
	 */
	public static function maybeRefreshConfig(): void
	{
		if (get_option(self::REFRESH_OPTION) === false) {
			return;
		}

		delete_option(self::REFRESH_OPTION);
		Purger::queueAll(true);
		Recipes\Recipes::maybeCompile();
	}

	/**
	 * Modification d'une option.
	 */
	public static function onOptionUpdated(string $option): void
	{
		if (in_array($option, self::CONFIG_OPTIONS, true)) {
			Purger::queueAll(true);
			return;
		}

		/**
		 * Options dont la modification vide tout le cache.
		 *
		 * @param list<string> $options
		 */
		$options = (array) apply_filters('celeris_cache_global_options', self::GLOBAL_OPTIONS);
		if (in_array($option, $options, true)) {
			Purger::queueAll();
			return;
		}

		/**
		 * Préfixes d'options dont la modification vide tout le cache.
		 *
		 * @param list<string> $prefixes
		 */
		$prefixes = (array) apply_filters('celeris_cache_global_option_prefixes', self::GLOBAL_OPTION_PREFIXES);

		foreach ($prefixes as $prefix) {
			if (is_string($prefix) && $prefix !== '' && str_starts_with($option, $prefix)) {
				Purger::queueAll();
				return;
			}
		}

		if (self::isThemeOptionsSave($option)) {
			Purger::queueAll();
		}
	}

	/**
	 * Options du thème enregistrées par un administrateur.
	 *
	 * Beaucoup de thèmes rangent leurs réglages dans une option qui porte leur
	 * nom (préfixe ou suffixe), hors du personnaliseur. Le nom du thème actif
	 * (parent et enfant) est lu sur le site : aucun thème n'est nommé ici.
	 * Seulement pour un envoi de formulaire ou une requête AJAX d'un
	 * utilisateur qui peut modifier l'apparence (pas l'affichage d'une page
	 * d'administration, ni le battement de cœur, ni une tâche planifiée), et
	 * jamais pour les données temporaires.
	 */
	private static function isThemeOptionsSave(string $option): bool
	{
		if (str_starts_with($option, '_transient') || str_starts_with($option, '_site_transient') || str_starts_with($option, 'celeris')) {
			return false;
		}

		if (wp_doing_cron() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- lecture seule, aucun traitement.
		if (wp_doing_ajax() && ($_POST['action'] ?? '') === 'heartbeat') {
			return false;
		}

		if (!current_user_can('edit_theme_options')) {
			return false;
		}

		$normalize = static fn(string $name): string => str_replace('-', '_', strtolower($name));
		$name      = $normalize($option);

		foreach (array_unique([get_template(), get_stylesheet()]) as $theme) {
			$slug = $normalize((string) $theme);
			if (strlen($slug) >= 3 && preg_match('/(^|_)' . preg_quote($slug, '/') . '(_|$)/', $name) === 1) {
				return true;
			}
		}

		return false;
	}
}

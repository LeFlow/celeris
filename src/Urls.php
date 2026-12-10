<?php
/**
 * URL publiques liées à un contenu.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris;

defined('ABSPATH') || exit;

/**
 * Calcule les URL à vider quand un contenu change.
 */
final class Urls
{
	/**
	 * Adresse de ce site, qu'il peut demander lui-même sans risque : http(s), même
	 * hôte que l'adresse du site, même port, sans identifiants (« user:pass@ »).
	 *
	 * Seul point de contrôle avant toute requête du site vers une adresse qu'il n'a
	 * pas construite lui-même (préchargement, liens de traduction, adresses vidées,
	 * pages analysées) : sans lui, une adresse du même domaine sur un autre port
	 * (« https://site:6379/ ») faisait interroger un autre service du serveur.
	 */
	public static function isOwnUrl(string $url, bool $sameScheme = false): bool
	{
		// Requête qui porte un secret : même schéma que l'adresse du site (jamais en clair vers un site en https).
		if ($sameScheme && strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) !== strtolower((string) wp_parse_url(home_url(), PHP_URL_SCHEME))) {
			return false;
		}

		$parts = wp_parse_url($url);
		$home  = wp_parse_url(home_url());

		// Hôte du site non reconnu (IDN en Unicode, IPv6, « _ ») : aucune adresse n'est acceptée.
		if (Config::host() === '' || !is_array($parts) || !is_array($home) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}

		if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
			return false;
		}

		// « hote:8080:8080 » : parse_url() laisse un port dans l'hôte, retiré ensuite par normalizeHost().
		if (str_contains((string) ($parts['host'] ?? ''), ':')) {
			return false;
		}

		return Engine\Request::normalizeHost((string) ($parts['host'] ?? '')) === Config::host()
			&& ($parts['port'] ?? null) === ($home['port'] ?? null);
	}

	/** Résultat de l'essai du certificat du site : « 1 » vérifiable, « 0 » refusé, « retry » essai à refaire. */
	public const LOCAL_SSL_TRANSIENT = 'celeris_local_ssl';

	/** Le certificat du site a été accepté au moins une fois : la vérification n'est plus retirée. */
	public const LOCAL_SSL_SEEN_OPTION = 'celeris_local_ssl_seen';

	/**
	 * Vérification du certificat pour les requêtes du site vers lui-même (préchargement,
	 * diagnostics), qui portent parfois une clé interne : vérifié dès que le certificat du
	 * site est accepté. Un essai (accueil demandé avec vérification, résultat gardé un jour)
	 * décide : certificat jamais accepté (local ou autosigné) → sans vérification, comme
	 * WordPress par défaut ; certificat accepté une fois → toujours vérifié. Le filtre de
	 * WordPress https_local_ssl_verify à true l'impose toujours ; le filtre
	 * celeris_local_ssl_verify permet de forcer l'un ou l'autre.
	 */
	public static function verifyLocalSsl(): bool
	{
		if (apply_filters('https_local_ssl_verify', false)) {
			return true;
		}

		/**
		 * Vérification du certificat pour les requêtes du site vers lui-même.
		 *
		 * @param bool|null $verify Null : décidé par l'essai du certificat.
		 */
		$forced = apply_filters('celeris_local_ssl_verify', null);
		if (is_bool($forced)) {
			return $forced;
		}

		$home = (string) home_url('/');
		if (wp_parse_url($home, PHP_URL_SCHEME) !== 'https') {
			return true;
		}

		// Certificat déjà accepté une fois : toujours vérifié ensuite (1.70.11). Un échec de l'essai
		// (intercepteur qui présente un autre certificat, site lent) ne coupe plus la vérification :
		// les demandes échouent et l'état de l'installation le signale (Status).
		$seen  = (bool) get_option(self::LOCAL_SSL_SEEN_OPTION);
		$known = get_transient(self::LOCAL_SSL_TRANSIENT);
		if ($known === '1' && !$seen) {
			// Essai réussi avant la 1.70.11 : retenu.
			update_option(self::LOCAL_SSL_SEEN_OPTION, 1, false);
			$seen = true;
		}
		if ($known === '1' || $known === '0' || $known === 'retry') {
			return $seen || $known !== '0';
		}

		$response = wp_remote_head($home, ['timeout' => 5, 'redirection' => 0, 'sslverify' => true, 'cookies' => []]);
		if (!is_wp_error($response)) {
			set_transient(self::LOCAL_SSL_TRANSIENT, '1', DAY_IN_SECONDS);
			if (!$seen) {
				update_option(self::LOCAL_SSL_SEEN_OPTION, 1, false);
			}

			return true;
		}

		// Échec du certificat (cURL 51, 58, 60, 77 ; message des autres transports) : noté un jour.
		// Certificat jamais accepté (local ou autosigné) : sans vérification, comme WordPress par
		// défaut. Autre échec (délai dépassé…) : la vérification reste, nouvel essai dans une heure.
		$refused = (bool) preg_match('/cURL error (?:51|58|60|77)\b|certificate|SSL/i', $response->get_error_message());
		if (!$refused) {
			set_transient(self::LOCAL_SSL_TRANSIENT, 'retry', HOUR_IN_SECONDS);

			return true;
		}
		set_transient(self::LOCAL_SSL_TRANSIENT, '0', DAY_IN_SECONDS);

		return $seen;
	}

	/**
	 * Certificat du site accepté une fois, refusé au dernier essai (expiré, remplacé, ou demande
	 * interceptée) : les demandes du site à lui-même échouent (état de l'installation).
	 */
	public static function localSslBroken(): bool
	{
		return get_transient(self::LOCAL_SSL_TRANSIENT) === '0' && (bool) get_option(self::LOCAL_SSL_SEEN_OPTION)
			&& apply_filters('celeris_local_ssl_verify', null) === null && !apply_filters('https_local_ssl_verify', false);
	}

	/**
	 * URL affectées par la modification d'un contenu : la page elle-même,
	 * l'accueil, l'archive du type de contenu et les archives de ses termes.
	 *
	 * @return list<string>
	 */
	public static function forPost(\WP_Post $post): array
	{
		$producer = static function () use ($post): array {
			$urls = [
				(string) get_permalink($post),
				home_url('/'),
			];

			$archive = get_post_type_archive_link($post->post_type);
			if (is_string($archive)) {
				$urls[] = $archive;
			}

			if ($post->post_type === 'post') {
				$postsPage = (int) get_option('page_for_posts');
				if ($postsPage > 0) {
					$urls[] = (string) get_permalink($postsPage);
				}
			}

			foreach (get_object_taxonomies($post->post_type, 'objects') as $taxonomy) {
				if (!$taxonomy->public) {
					continue;
				}

				$terms = get_the_terms($post, $taxonomy->name);
				if (!is_array($terms)) {
					continue;
				}

				foreach ($terms as $term) {
					// Le terme et ses parents : l'archive d'une catégorie parente affiche aussi le contenu.
					$ids = array_merge([$term->term_id], get_ancestors($term->term_id, $taxonomy->name, 'taxonomy'));

					foreach ($ids as $termId) {
						$link = get_term_link((int) $termId, $taxonomy->name);
						if (is_string($link)) {
							$urls[] = $link;
						}
					}
				}
			}

			/**
			 * URL à vider pour un contenu, dans la langue courante.
			 * Appelé une fois par langue sur un site multilingue.
			 *
			 * @param list<string> $urls
			 * @param \WP_Post     $post
			 */
			return (array) apply_filters('celeris_cache_post_urls', $urls, $post);
		};

		return self::localize($producer, ['post' => $post]);
	}

	/**
	 * URL publiques d'un contenu telles qu'elles étaient quand il était publié
	 * (dans toutes les langues), même s'il vient d'être dépublié ou renommé.
	 *
	 * @return list<string>
	 */
	public static function publishedUrls(\WP_Post $post): array
	{
		$published              = clone $post;
		$published->post_status = 'publish';
		// Slug d'origine d'un contenu mis à la corbeille.
		$published->post_name   = (string) preg_replace('/__trashed(-\d+)?$/', '', $published->post_name);

		return self::localize(static fn(): array => [(string) get_permalink($published)], ['post' => $published]);
	}

	/**
	 * URL d'une page dans toutes les langues du site.
	 *
	 * @return list<string>
	 */
	public static function forPage(int $pageId): array
	{
		if ($pageId <= 0 || get_post_status($pageId) !== 'publish') {
			return [];
		}

		return self::localize(static fn(): array => [(string) get_permalink($pageId)], ['page_id' => $pageId]);
	}

	/**
	 * Exécute le calcul d'URL dans la langue courante, puis laisse les
	 * extensions multilingues le relancer dans les autres langues.
	 *
	 * @param callable(): list<string> $producer Calcule les URL dans la langue courante.
	 * @param array<string, mixed>     $context  Contexte transmis au filtre.
	 * @return list<string>
	 */
	public static function localize(callable $producer, array $context = []): array
	{
		$urls = $producer();

		/**
		 * Ajoute les URL des autres langues.
		 *
		 * @param list<string>              $urls     URL dans la langue courante.
		 * @param callable(): list<string>  $producer À relancer après avoir changé de langue.
		 * @param array<string, mixed>      $context  Contexte (post, page_id…).
		 */
		$urls = (array) apply_filters('celeris_cache_localized_urls', $urls, $producer, $context);

		return array_values(array_unique(array_filter(array_map('strval', $urls))));
	}
}

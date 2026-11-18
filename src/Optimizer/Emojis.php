<?php
/**
 * Désactivation des emojis de WordPress.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

use Celeris\Settings;

defined('ABSPATH') || exit;

/**
 * WordPress ajoute à chaque page un script et des styles pour afficher les
 * emojis sur les très vieux navigateurs. Les navigateurs actuels les
 * affichent eux-mêmes : on économise une requête et du code en ligne.
 */
final class Emojis
{
	public static function register(): void
	{
		add_action('init', [self::class, 'disable']);
	}

	public static function disable(): void
	{
		if (!Settings::get()['disable_emojis']) {
			return;
		}

		remove_action('wp_head', 'print_emoji_detection_script', 7);
		remove_action('wp_print_styles', 'print_emoji_styles');
		remove_action('wp_enqueue_scripts', 'wp_enqueue_emoji_styles');
		remove_action('embed_head', 'print_emoji_detection_script');
		remove_filter('the_content_feed', 'wp_staticize_emoji');
		remove_filter('comment_text_rss', 'wp_staticize_emoji');
		remove_filter('wp_mail', 'wp_staticize_emoji_for_email');

		// Plus besoin de préconnexion vers le CDN des emojis.
		add_filter(
			'emoji_svg_url',
			'__return_false'
		);
	}
}

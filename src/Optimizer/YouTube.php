<?php
/**
 * Aperçu léger des vidéos YouTube.
 *
 * @package Celeris
 */

declare(strict_types=1);

namespace Celeris\Optimizer;

defined('ABSPATH') || exit;

/**
 * Remplace chaque lecteur YouTube intégré par sa miniature et un bouton
 * de lecture. Le vrai lecteur (plusieurs centaines de Ko de scripts) n'est
 * chargé qu'au clic.
 */
final class YouTube
{
	/** Iframe YouTube (www.youtube.com ou youtube-nocookie.com) et son identifiant de vidéo. */
	private const IFRAME_REGEX = '#<iframe\b(?:[^>"\'<]|"[^"<]*+"|\'[^\'<]*+\')*?\bsrc=(["\'])((?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{11})[^"\']*)\1(?:[^>"\'<]|"[^"<]*+"|\'[^\'<]*+\')*>\s*</iframe>#i';

	/**
	 * @param array<string, mixed> $settings
	 */
	public static function process(string $html, array $settings): string
	{
		if (empty($settings['youtube_facade']) || stripos($html, 'youtube') === false) {
			return $html;
		}

		$exclusions = (array) $settings['lazyload_exclusions'];
		$replaced   = 0;

		// Les zones où un code d'intégration n'est que du texte (script, style, textarea,
		// template, commentaires) sont mises de côté : les modifier casserait la page.
		$masked = [];
		$work   = preg_replace_callback(
			// Bloc non fermé : mis de côté jusqu'à la fin de la page. Sans cela, chaque balise ouvrante
			// sans fermeture faisait parcourir toute la suite de la page (temps quadratique : plusieurs
			// secondes pour une page remplie de <textarea> non fermés).
			'#<(script|style|textarea|template)\b[^>]*>.*?(?:</\1\s*>|\z)|<!--.*?(?:-->|\z)#is',
			static function (array $match) use (&$masked): string {
				$key          = "\x02" . count($masked) . "\x02";
				$masked[$key] = $match[0];
				return $key;
			},
			$html
		);

		if ($work === null || str_contains($html, "\x02")) {
			return $html;
		}

		$work = preg_replace_callback(
			self::IFRAME_REGEX,
			static function (array $match) use ($exclusions, &$replaced): string {
				// Playlists (embed/videoseries?list=…) : pas de miniature unique.
				if (strtolower($match[3]) === 'videoseries') {
					return $match[0];
				}

				foreach ($exclusions as $keyword) {
					if ($keyword !== '' && stripos($match[0], $keyword) !== false) {
						return $match[0];
					}
				}

				++$replaced;

				return self::facade($match[0], html_entity_decode($match[2], ENT_QUOTES), $match[3]);
			},
			$work
		);

		if ($work === null || $replaced === 0) {
			return $html;
		}

		return self::injectAssets(strtr($work, $masked));
	}

	/**
	 * Aperçu : miniature, bouton de lecture et lecteur d'origine en réserve.
	 */
	private static function facade(string $iframe, string $src, string $videoId): string
	{
		$processor = new \WP_HTML_Tag_Processor($iframe);
		$processor->next_tag('iframe');

		// Dimensions en pixels seulement : « 100% » ne donne pas un rapport largeur / hauteur.
		$rawWidth  = trim((string) $processor->get_attribute('width'));
		$rawHeight = trim((string) $processor->get_attribute('height'));
		$width     = ctype_digit($rawWidth) ? (int) $rawWidth : 0;
		$height    = ctype_digit($rawHeight) ? (int) $rawHeight : 0;
		$title  = (string) ($processor->get_attribute('title') ?? '');

		// Lecture automatique au clic : l'utilisateur a déjà demandé la vidéo.
		$processor->set_attribute('src', add_query_arg('autoplay', '1', $src));
		$processor->remove_attribute('loading');
		$player = $processor->get_updated_html();

		$ratio = $width > 0 && $height > 0 ? $width . ' / ' . $height : '16 / 9';
		$style = 'aspect-ratio:' . $ratio . ';' . ($width > 0 ? 'max-width:' . $width . 'px;' : '');

		/* translators: %s: video title. */
		$label = $title !== '' ? sprintf(__('Play the video: %s', 'celeris-cache'), $title) : __('Play the video', 'celeris-cache');

		return sprintf(
			'<div class="celeris-yt" style="%1$s" data-celeris-yt><img src="%2$s" alt="" loading="lazy" decoding="async" width="480" height="360"><button type="button" class="celeris-yt-play" aria-label="%3$s"></button><template>%4$s</template></div>',
			esc_attr($style),
			esc_url('https://i.ytimg.com/vi/' . $videoId . '/hqdefault.jpg'),
			esc_attr($label),
			$player
		);
	}

	/**
	 * Styles et script de l'aperçu, ajoutés une fois avant </body>.
	 */
	private static function injectAssets(string $html): string
	{
		$assets = '<style id="celeris-yt-css">'
			. '.celeris-yt{position:relative;display:block;width:100%;background:#000;cursor:pointer;overflow:hidden}'
			. '.celeris-yt img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
			. '.celeris-yt iframe{position:absolute;inset:0;width:100%;height:100%;border:0}'
			. '.celeris-yt-play{position:absolute;left:50%;top:50%;width:68px;height:48px;transform:translate(-50%,-50%);border:0;border-radius:12px;background:rgba(23,23,23,.8);cursor:pointer;transition:background-color .2s}'
			. '.celeris-yt-play::before{content:"";position:absolute;left:26px;top:14px;border-style:solid;border-width:10px 0 10px 18px;border-color:transparent transparent transparent #fff}'
			. '.celeris-yt:hover .celeris-yt-play,.celeris-yt-play:focus-visible{background:#f00}'
			. '</style>'
			. '<script id="celeris-yt-js" ' . Scripts::NO_DELAY_ATTRIBUTE . '>'
			. 'document.addEventListener("click",function(e){var b=e.target.closest("[data-celeris-yt]");if(!b)return;var t=b.querySelector("template");if(!t)return;var f=t.content.querySelector("iframe");if(!f)return;b.replaceChildren(f.cloneNode(true));b.style.cursor="auto"});'
			. '</script>';

		$position = strripos($html, '</body>');

		return $position === false ? $html . $assets : substr_replace($html, $assets, $position, 0);
	}
}

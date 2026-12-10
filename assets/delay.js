/**
 * Chargeur des scripts retardés par Celeris.
 *
 * Les scripts retardés sont marqués type="celeris/delay" : le navigateur ne
 * les exécute pas. À la première interaction du visiteur (ou après le délai
 * choisi), ils sont exécutés un par un : d'abord les scripts normaux, puis
 * ceux marqués « defer », comme lors d'un chargement classique.
 *
 * Précautions :
 * - les gestionnaires DOMContentLoaded / load (et window.onload) enregistrés
 *   par ces scripts arrivent après ces événements : ils sont appelés une
 *   fois tous les scripts exécutés ;
 * - un clic fait pendant le chargement est mémorisé et rejoué ensuite, sinon
 *   le premier clic sur un menu ou un bouton serait perdu ;
 * - document.write, appelé après le chargement de la page, l'effacerait :
 *   le contenu est inséré après le script à la place ;
 * - un script qui ne répond pas ne bloque pas la suite (délai de garde) ;
 * - le navigateur reprend la main régulièrement (toutes les 30 ms environ) :
 *   une longue suite de scripts en ligne ne forme plus une seule tâche
 *   longue, qui figerait la page juste après le premier geste (INP).
 */
(function () {
	'use strict';

	var events = ['keydown', 'mousedown', 'mousemove', 'touchstart', 'touchmove', 'wheel', 'scroll'];
	var options = { passive: true };
	var current = document.currentScript;
	var timeout = current ? parseInt(current.getAttribute('data-timeout') || '0', 10) : 0;
	var token = current ? (current.getAttribute('data-token') || '').replace(/[^a-f0-9]/g, '') : '';
	var SCRIPT_TIMEOUT = 10000;
	var SLICE = 30;
	var started = false;
	var loading = false;
	var pendingClick = null;

	function start() {
		if (started) {
			return;
		}
		started = true;
		loading = true;

		events.forEach(function (name) {
			window.removeEventListener(name, start, options);
		});

		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', run);
		} else {
			run();
		}
	}

	events.forEach(function (name) {
		window.addEventListener(name, start, options);
	});

	// Clic pendant le chargement des scripts : mémorisé puis rejoué (les gestionnaires n'existent pas encore).
	document.addEventListener('click', function (event) {
		if (!loading || !event.isTrusted) {
			return;
		}
		var target = event.target && event.target.closest ? event.target.closest('a, button, [role="button"], input, label, summary, [onclick]') : null;
		// Bannière de consentement (non retardée) : son choix part tout de suite, jamais après les scripts retardés.
		if (target && target.closest('[id*="cookie" i], [class*="cookie" i], [id*="consent" i], [class*="consent" i], [id*="gdpr" i], [class*="gdpr" i]')) {
			return;
		}
		if (target) {
			event.preventDefault();
			event.stopImmediatePropagation();
			pendingClick = target;
		}
	}, true);

	if (timeout > 0) {
		setTimeout(start, timeout * 1000);
	}

	function call(listener, target, event) {
		try {
			if (typeof listener === 'function') {
				listener.call(target, event);
			} else if (listener && typeof listener.handleEvent === 'function') {
				listener.handleEvent(event);
			}
		} catch (error) {
			if (window.console) {
				window.console.error(error);
			}
		}
	}

	function now() {
		return window.performance && performance.now ? performance.now() : Date.now();
	}

	// Rend la main au navigateur puis continue : scheduler.yield garde la priorité de la suite,
	// MessageChannel évite le délai minimal de setTimeout.
	var channel = null;
	var waiting = [];
	function pause(callback) {
		if (window.scheduler && typeof window.scheduler.yield === 'function') {
			window.scheduler.yield().then(callback, callback);
			return;
		}
		if (!channel && typeof MessageChannel === 'function') {
			channel = new MessageChannel();
			channel.port1.onmessage = function () {
				var callbacks = waiting;
				waiting = [];
				callbacks.forEach(function (fn) { fn(); });
			};
		}
		if (channel) {
			waiting.push(callback);
			channel.port2.postMessage(0);
		} else {
			setTimeout(callback, 0);
		}
	}

	// Seuls les fichiers du site sont préchargés : un outil de consentement qui bloque les scripts
	// d'autres domaines quand ils sont insérés ne voit pas un lien de préchargement, qui contacterait
	// le service (suivi, publicité) avant le choix du visiteur.
	function sameOrigin(src) {
		try {
			return new URL(src, document.baseURI).origin === window.location.origin;
		} catch (e) {
			return false;
		}
	}

	function preload(scripts) {
		var head = document.head || document.documentElement;
		var seen = {};

		scripts.forEach(function (original) {
			var src = original.getAttribute('data-celeris-src');
			if (!src || seen[src] || !sameOrigin(src)) {
				return;
			}
			seen[src] = true;

			var link = document.createElement('link');
			link.rel = 'preload';
			link.as = 'script';
			// Mêmes attributs que la balise finale, sinon le navigateur téléchargerait le fichier deux fois.
			['crossorigin', 'integrity', 'referrerpolicy'].forEach(function (name) {
				if (original.hasAttribute(name)) {
					link.setAttribute(name, original.getAttribute(name));
				}
			});
			link.href = src;
			head.appendChild(link);
		});
	}

	function run() {
		var documentAdd = document.addEventListener;
		var windowAdd = window.addEventListener;
		var documentWrite = document.write;
		var documentWriteln = document.writeln;
		var ready = [];
		var loaded = [];
		var running = null;

		// Capture des événements déjà passés, enregistrés par les scripts retardés.
		document.addEventListener = function (type, listener, opts) {
			if (type === 'DOMContentLoaded') {
				ready.push([document, listener]);
				return;
			}
			return documentAdd.call(document, type, listener, opts);
		};

		window.addEventListener = function (type, listener, opts) {
			if (type === 'DOMContentLoaded') {
				ready.push([window, listener]);
				return;
			}
			if (type === 'load' && document.readyState === 'complete') {
				loaded.push([window, listener]);
				return;
			}
			return windowAdd.call(window, type, listener, opts);
		};

		// document.write après le chargement effacerait la page : insertion après le script en cours.
		document.write = function () {
			var html = Array.prototype.join.call(arguments, '');
			if (running && running.parentNode) {
				running.insertAdjacentHTML('afterend', html);
			}
		};
		document.writeln = function () {
			document.write(Array.prototype.join.call(arguments, '') + '\n');
		};

		var onloadBefore = window.onload;

		var selector = 'script[type="celeris/delay"]' + (token ? '[data-celeris-delay="' + token + '"]' : '');
		var all = Array.prototype.slice.call(document.querySelectorAll(selector));
		var scripts = all.filter(function (script) { return !script.hasAttribute('defer'); })
			.concat(all.filter(function (script) { return script.hasAttribute('defer'); }));

		// Tous les fichiers sont demandés tout de suite, en parallèle : l'exécution reste une à une,
		// dans l'ordre, mais chaque script n'attend plus le téléchargement du précédent.
		preload(scripts);

		var sliceStart = now();

		// Script suivant, dans la même tâche tant que le budget n'est pas épuisé.
		function advance() {
			if (now() - sliceStart < SLICE) {
				next();
				return;
			}
			pause(function () {
				sliceStart = now();
				next();
			});
		}

		function next() {
			var original = scripts.shift();

			if (!original) {
				finish();
				return;
			}

			if (!original.parentNode) {
				next();
				return;
			}

			var script = document.createElement('script');

			// L'attribut onload est recopié tel quel : le navigateur l'exécute au chargement, sous les
			// mêmes règles (politique de sécurité du contenu) que sans retardement.
			Array.prototype.forEach.call(original.attributes, function (attribute) {
				if (['type', 'data-celeris-type', 'data-celeris-src'].indexOf(attribute.name) === -1) {
					script.setAttribute(attribute.name, attribute.value);
				}
			});

			var type = original.getAttribute('data-celeris-type');
			if (type) {
				script.type = type;
			}

			var src = original.getAttribute('data-celeris-src');
			running = script;

			if (src) {
				// Script externe : on attend son exécution (ou le délai de garde) avant de passer au suivant.
				var done = false;
				var proceed = function () {
					if (done) {
						return;
					}
					done = true;
					// Fin de téléchargement ou d'exécution : nouvelle tâche, nouveau budget.
					sliceStart = now();
					next();
				};
				script.async = false;
				script.addEventListener('load', proceed);
				script.addEventListener('error', proceed);
				setTimeout(proceed, SCRIPT_TIMEOUT);
				script.src = src;
				original.parentNode.replaceChild(script, original);
			} else {
				script.text = original.text;
				original.parentNode.replaceChild(script, original);
				advance();
			}
		}

		function finish() {
			document.addEventListener = documentAdd;
			window.addEventListener = windowAdd;
			document.write = documentWrite;
			document.writeln = documentWriteln;
			running = null;

			ready.forEach(function (entry) {
				call(entry[1], entry[0], new Event('DOMContentLoaded'));
			});
			loaded.forEach(function (entry) {
				call(entry[1], entry[0], new Event('load'));
			});

			// window.onload affecté par un script retardé, après l'événement load.
			if (document.readyState === 'complete' && typeof window.onload === 'function' && window.onload !== onloadBefore) {
				call(window.onload, window, new Event('load'));
			}

			loading = false;
			document.dispatchEvent(new Event('celeris:scripts-loaded'));

			if (pendingClick && document.contains(pendingClick)) {
				var target = pendingClick;
				pendingClick = null;
				target.click();
			}
		}

		next();
	}
})();

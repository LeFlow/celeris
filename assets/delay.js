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
 * - un script qui ne répond pas ne bloque pas la suite (délai de garde).
 */
(function () {
	'use strict';

	var events = ['keydown', 'mousedown', 'mousemove', 'touchstart', 'touchmove', 'wheel', 'scroll'];
	var options = { passive: true };
	var current = document.currentScript;
	var timeout = current ? parseInt(current.getAttribute('data-timeout') || '0', 10) : 0;
	var SCRIPT_TIMEOUT = 10000;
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

		var all = Array.prototype.slice.call(document.querySelectorAll('script[type="celeris/delay"]'));
		var scripts = all.filter(function (script) { return !script.hasAttribute('defer'); })
			.concat(all.filter(function (script) { return script.hasAttribute('defer'); }));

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
			var originalOnload = original.getAttribute('onload');

			Array.prototype.forEach.call(original.attributes, function (attribute) {
				if (['type', 'data-celeris-type', 'data-celeris-src', 'onload'].indexOf(attribute.name) === -1) {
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
				var proceed = function (event) {
					if (done) {
						return;
					}
					done = true;
					if (event && event.type === 'load' && originalOnload) {
						try {
							(new Function(originalOnload)).call(script); // eslint-disable-line no-new-func
						} catch (error) {
							if (window.console) {
								window.console.error(error);
							}
						}
					}
					next();
				};
				script.async = false;
				script.onload = proceed;
				script.onerror = proceed;
				setTimeout(proceed, SCRIPT_TIMEOUT);
				script.src = src;
				original.parentNode.replaceChild(script, original);
			} else {
				script.text = original.text;
				original.parentNode.replaceChild(script, original);
				next();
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

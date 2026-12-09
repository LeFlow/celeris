#!/usr/bin/env node
/**
 * Banc de mesure Celeris : Lighthouse en ligne de commande, plusieurs passages, médiane.
 *
 * Outil de développement : il n'est pas inclus dans l'archive distribuée.
 * Nécessite Node 18+, Google Chrome et l'accès à npm (Lighthouse est lancé par npx).
 *
 * Exemples :
 *   node tools/bench.mjs --url https://exemple.test/ --url https://exemple.test/contact/
 *   node tools/bench.mjs --url https://exemple.test/ --runs 5 --profiles mobile,desktop --modes warm,cold
 *   node tools/bench.mjs --url https://exemple.test/ \
 *     --config "sans-celeris=wp plugin deactivate celeris-cache" \
 *     --config "celeris=wp plugin activate celeris-cache"
 *
 * Options :
 *   --url <adresse>         Page à mesurer (option répétable). Ou --urls-file <fichier> (une adresse par ligne).
 *   --runs <n>              Passages par page, profil et situation (défaut : 5). La médiane est retenue.
 *   --profiles <liste>      mobile, desktop (défaut : les deux). Mobile : processeur ralenti 4 fois, réseau lent simulé.
 *   --modes <liste>         warm : page déjà en cache (chargée deux fois avant la mesure) ;
 *                           cold : page générée à chaque passage. Avec --purge-cmd, la commande vide le cache
 *                           avant chaque passage ; sinon un paramètre d'adresse unique contourne le cache
 *                           (la page est générée par WordPress et optimisée, mais pas enregistrée).
 *                           Défaut : warm,cold.
 *   --purge-cmd <commande>  Commande qui vide le cache (ex. « wp celeris purge » ou un appel WP-CLI eval).
 *   --config <nom=commande> Configuration à comparer (option répétable) : la commande est lancée avant sa série,
 *                           puis le cache est vidé si --purge-cmd est fourni. Sans --config : une seule série.
 *   --out <dossier>         Dossier des rapports JSON et du récapitulatif (défaut : ./bench-results/<date>).
 *   --lighthouse <version>  Version de Lighthouse (défaut : 13.6.0).
 *   --insecure              Accepte un certificat HTTPS non reconnu (site local).
 */
import { spawnSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join, resolve } from 'node:path';

const args = parseArgs(process.argv.slice(2));
const urls = [...(args.url || []), ...readUrlsFile(args['urls-file']?.[0])];
if (urls.length === 0) {
	console.error('Indiquez au moins une page : --url https://exemple.test/');
	process.exit(1);
}

if (args.insecure) {
	process.env.NODE_TLS_REJECT_UNAUTHORIZED = '0';
}

const runs = Math.max(1, Number(args.runs?.[0] || 5));
const profiles = list(args.profiles?.[0] || 'mobile,desktop');
const modes = list(args.modes?.[0] || 'warm,cold');
const purgeCmd = args['purge-cmd']?.[0] || '';
const lighthouse = args.lighthouse?.[0] || '13.6.0';
const stamp = new Date().toISOString().replace(/[:T]/g, '-').slice(0, 16);
const outDir = resolve(args.out?.[0] || join('bench-results', stamp));
const configs = (args.config || []).map((spec) => {
	const at = spec.indexOf('=');
	return at > 0 ? { label: spec.slice(0, at), cmd: spec.slice(at + 1) } : { label: spec, cmd: '' };
});
if (configs.length === 0) {
	configs.push({ label: 'actuel', cmd: '' });
}

mkdirSync(outDir, { recursive: true });

const METRICS = [
	['score', 'Score', (v) => String(Math.round(v))],
	['fcp', 'FCP', seconds],
	['lcp', 'LCP', seconds],
	['tbt', 'TBT', (v) => `${Math.round(v)} ms`],
	['cls', 'CLS', (v) => v.toFixed(3)],
	['si', 'Speed Index', seconds],
	['ttfb', 'TTFB', (v) => `${Math.round(v)} ms`],
];

const summary = [];

for (const config of configs) {
	if (config.cmd) {
		console.log(`\n▶ Configuration « ${config.label} » : ${config.cmd}`);
		shell(config.cmd);
	}

	for (const url of urls) {
		for (const profile of profiles) {
			for (const mode of modes) {
				const results = [];

				for (let run = 1; run <= runs; run++) {
					let target = url;

					if (mode === 'cold') {
						if (purgeCmd) {
							shell(purgeCmd);
						} else {
							target = withParam(url, 'celeris-bench', `${Date.now()}${run}`);
						}
					} else {
						// Deux chargements : le premier peut générer la page, le second doit venir du cache.
						await fetchState(url);
					}

					const cacheState = mode === 'warm' ? await fetchState(url) : '';
					const file = join(outDir, slug(`${config.label}-${profile}-${mode}-${url}-${run}`) + '.json');
					const report = runLighthouse(target, profile, file);

					if (!report) {
						console.log(`  ✗ ${profile} ${mode} passage ${run} : échec de Lighthouse`);
						continue;
					}

					const metrics = extract(report);
					metrics.cache = cacheState;
					results.push(metrics);
					console.log(`  ${profile.padEnd(7)} ${mode.padEnd(4)} #${run} ${url}  score ${Math.round(metrics.score)}  LCP ${seconds(metrics.lcp)}  TBT ${Math.round(metrics.tbt)} ms${cacheState ? `  (cache : ${cacheState})` : ''}`);
				}

				if (results.length > 0) {
					summary.push({ config: config.label, url, profile, mode, runs: results.length, median: medians(results), lcpElement: results[0].lcpElement, lcpPhases: medianPhases(results), all: results });
				}
			}
		}
	}
}

writeFileSync(join(outDir, 'summary.json'), JSON.stringify(summary, null, 2));
const table = renderTable(summary);
writeFileSync(join(outDir, 'summary.md'), table);
console.log('\n' + table);
console.log(`Rapports : ${outDir}`);

// ---------------------------------------------------------------------------

function runLighthouse(url, profile, file) {
	const flags = [
		'--yes', `lighthouse@${lighthouse}`, url,
		'--output=json', `--output-path=${file}`, '--quiet',
		'--only-categories=performance',
		'--chrome-flags=--headless=new --ignore-certificate-errors',
	];
	if (profile === 'desktop') {
		flags.push('--preset=desktop');
	}

	// Sans interpréteur de commandes : une adresse contenant « & » ou « | » ne peut pas lancer d'autre commande.
	const npx = process.platform === 'win32' ? 'npx.cmd' : 'npx';
	const result = spawnSync(npx, flags, { shell: false, stdio: ['ignore', 'ignore', 'pipe'], encoding: 'utf8' });
	if (!existsSync(file)) {
		if (result.stderr) {
			console.error(result.stderr.split('\n').slice(-5).join('\n'));
		}
		return null;
	}

	try {
		return JSON.parse(readFileSync(file, 'utf8'));
	} catch {
		return null;
	}
}

function extract(report) {
	const audit = (id) => report.audits?.[id]?.numericValue ?? NaN;
	const metrics = {
		score: (report.categories?.performance?.score ?? NaN) * 100,
		fcp: audit('first-contentful-paint'),
		lcp: audit('largest-contentful-paint'),
		tbt: audit('total-blocking-time'),
		cls: audit('cumulative-layout-shift'),
		si: audit('speed-index'),
		ttfb: audit('server-response-time'),
		lcpElement: '',
		lcpPhases: {},
	};

	// Élément LCP et décomposition (noms des audits variables selon la version de Lighthouse).
	for (const [id, entry] of Object.entries(report.audits || {})) {
		if (!/lcp/.test(id) || !entry.details) {
			continue;
		}
		const items = collectItems(entry.details);
		for (const item of items) {
			const node = item.type === 'node' ? item : item.node;
			if (!metrics.lcpElement && node?.snippet) {
				metrics.lcpElement = `${node.snippet} ${node.nodeLabel || ''}`.trim().slice(0, 160);
			}
			const phase = item.phase || item.subpart || item.label;
			const value = item.timing ?? item.duration;
			if (typeof phase === 'string' && typeof value === 'number') {
				metrics.lcpPhases[phase] = value;
			}
		}
	}

	return metrics;
}

function collectItems(details) {
	const items = [];
	const walk = (value) => {
		if (Array.isArray(value)) {
			value.forEach(walk);
		} else if (value && typeof value === 'object') {
			if (value.node || value.phase || value.subpart || value.type === 'node') {
				items.push(value);
			}
			Object.values(value).forEach(walk);
		}
	};
	walk(details);
	return items;
}

function medians(results) {
	const out = {};
	for (const [key] of METRICS) {
		out[key] = median(results.map((r) => r[key]).filter((v) => Number.isFinite(v)));
	}
	return out;
}

function medianPhases(results) {
	const names = new Set(results.flatMap((r) => Object.keys(r.lcpPhases)));
	const out = {};
	for (const name of names) {
		out[name] = median(results.map((r) => r.lcpPhases[name]).filter((v) => Number.isFinite(v)));
	}
	return out;
}

function median(values) {
	if (values.length === 0) {
		return NaN;
	}
	const sorted = [...values].sort((a, b) => a - b);
	const mid = Math.floor(sorted.length / 2);
	return sorted.length % 2 ? sorted[mid] : (sorted[mid - 1] + sorted[mid]) / 2;
}

function renderTable(rows) {
	const head = ['Configuration', 'Page', 'Profil', 'Cache', 'Passages', ...METRICS.map(([, label]) => label)];
	const lines = [`| ${head.join(' | ')} |`, `|${head.map(() => '---').join('|')}|`];
	for (const row of rows) {
		const cells = [row.config, row.url, row.profile, row.mode === 'warm' ? 'chaud' : 'froid', String(row.runs)];
		for (const [key, , format] of METRICS) {
			cells.push(Number.isFinite(row.median[key]) ? format(row.median[key]) : '—');
		}
		lines.push(`| ${cells.join(' | ')} |`);
	}

	const phases = rows.filter((row) => Object.keys(row.lcpPhases).length > 0);
	if (phases.length > 0) {
		lines.push('', 'Décomposition du LCP (médianes, ms) :', '');
		for (const row of phases) {
			const parts = Object.entries(row.lcpPhases).map(([name, value]) => `${name} ${Math.round(value)}`).join(' · ');
			lines.push(`- ${row.config} · ${row.url} · ${row.profile} · ${row.mode === 'warm' ? 'chaud' : 'froid'} : ${parts}`);
			if (row.lcpElement) {
				lines.push(`  élément : \`${row.lcpElement.replace(/`/g, "'")}\``);
			}
		}
	}

	return lines.join('\n') + '\n';
}

async function fetchState(url) {
	try {
		const response = await fetch(url, { headers: { 'User-Agent': 'Celeris bench' }, redirect: 'manual' });
		await response.arrayBuffer();
		return response.headers.get('x-celeris-cache') || `HTTP ${response.status}`;
	} catch (error) {
		return 'erreur';
	}
}

function shell(command) {
	const result = spawnSync(command, { shell: true, stdio: 'inherit' });
	if (result.status !== 0) {
		console.error(`Commande en échec (${result.status}) : ${command}`);
	}
}

function withParam(url, name, value) {
	const parsed = new URL(url);
	parsed.searchParams.set(name, value);
	return parsed.toString();
}

function seconds(value) {
	return `${(value / 1000).toFixed(1).replace('.', ',')} s`;
}

function slug(text) {
	return text.replace(/^https?:\/\//, '').replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').slice(0, 120);
}

function list(value) {
	return value.split(',').map((v) => v.trim()).filter(Boolean);
}

function readUrlsFile(file) {
	if (!file) {
		return [];
	}
	return readFileSync(file, 'utf8').split(/\r?\n/).map((l) => l.trim()).filter((l) => l && !l.startsWith('#'));
}

function parseArgs(argv) {
	const out = {};
	for (let i = 0; i < argv.length; i++) {
		const arg = argv[i];
		if (!arg.startsWith('--')) {
			continue;
		}
		const eq = arg.indexOf('=');
		const key = eq > 0 ? arg.slice(2, eq) : arg.slice(2);
		const next = argv[i + 1];
		const value = eq > 0 ? arg.slice(eq + 1) : (next === undefined || next.startsWith('--') ? 'true' : argv[++i]);
		(out[key] ||= []).push(value);
	}
	return out;
}

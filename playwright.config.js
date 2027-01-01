import { defineConfig } from '@playwright/test'

export default defineConfig({
	testDir: 'tests/e2e',
	timeout: 30_000,
	fullyParallel: true,
	workers: 4,
	use: {
		baseURL: `http://localhost:${process.env.TEST_PORT ?? 8045}`,
		locale: 'de-DE',
		actionTimeout: 7_000,
		screenshot: 'only-on-failure',
	},
	projects: [
		{ name: 'vorbereiten', testMatch: 'setup.js' },
		// Lesen nur und dürfen deshalb gleichzeitig laufen.
		{ name: 'zugriff', testMatch: ['access.spec.js', 'sort-*.spec.js', 'backup.spec.js'], dependencies: ['vorbereiten'] },
		// Ändert Einstellungen, läuft deshalb allein am Schluss.
		{ name: 'einstellungen', testMatch: 'settings.spec.js', dependencies: ['zugriff'], fullyParallel: false },
	],
})

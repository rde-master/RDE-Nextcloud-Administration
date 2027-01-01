import { defineConfig } from '@playwright/test'

// NUR=1 npx playwright test restore: einen Teil ohne die vorherigen ausführen, beim Entwickeln.
const after = (project) => [process.env.NUR ? 'vorbereiten' : project]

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
	projects: process.env.BILDER ? [{ name: 'vorbereiten', testMatch: 'setup.js' }, { name: 'bilder', testMatch: 'images.js', dependencies: ['vorbereiten'] }] : [
		{ name: 'vorbereiten', testMatch: 'setup.js' },
		// Lesen nur und dürfen deshalb gleichzeitig laufen.
		{ name: 'zugriff', testMatch: ['access.spec.js', 'sort-*.spec.js', 'backup.spec.js'], dependencies: ['vorbereiten'] },
		// Ändert Einstellungen, läuft deshalb allein am Schluss.
		{ name: 'einstellungen', testMatch: 'settings.spec.js', dependencies: after('zugriff'), fullyParallel: false },
		// Ersetzt die ganze Datenbank, kommt deshalb zuletzt.
		{ name: 'wiederherstellung', testMatch: 'restore.spec.js', dependencies: after('einstellungen'), fullyParallel: false },
	],
})

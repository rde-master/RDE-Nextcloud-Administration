// Sammelt die Lizenztexte aller gebündelten Bibliotheken für das Release-Paket.
import { existsSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const list = readFileSync('js/THIRD-PARTY-LICENSES.txt', 'utf8')
const packages = [...list.matchAll(/^(\S+)\nversion: (\S+)\nlicense: (.+)$/gm)]
	.map(([, name, version, license]) => ({ name, version, license }))
if (packages.length === 0) {
	throw new Error('Keine gebündelten Bibliotheken gefunden.')
}

function textOf(name) {
	const files = []
	const collect = (dir) => {
		for (const entry of existsSync(dir) ? readdirSync(dir) : []) {
			const path = join(dir, entry)
			if (/^(licen[sc]es?|copying|notice)/i.test(entry) || dir.endsWith('LICENSES')) {
				statSync(path).isDirectory() ? collect(path) : files.push(path)
			}
		}
	}
	collect(join('node_modules', name))
	return files.map((file) => readFileSync(file, 'utf8').trim()).join('\n\n')
}

for (const entry of packages) {
	entry.text = textOf(entry.name)
}
for (const entry of packages.filter(({ text }) => text === '')) {
	// Manche Pakete nennen nur die Lizenz. Der Wortlaut ist bei GPL und AGPL überall gleich, bei MIT nicht.
	const same = /^A?GPL-/.test(entry.license) && packages.find(({ license, text }) => license === entry.license && text !== '')
	if (!same) {
		throw new Error(`Lizenztext fehlt: ${entry.name} (${entry.license})`)
	}
	entry.text = `Lizenztext wie bei ${same.name}.`
}

writeFileSync('js/THIRD-PARTY-LICENSE-TEXTS.txt', packages
	.map(({ name, version, license, text }) => `${'='.repeat(78)}\n${name} ${version} – ${license}\n${'='.repeat(78)}\n\n${text}\n`)
	.join('\n'))
console.log(`Lizenztexte: ${packages.length} Bibliotheken`)

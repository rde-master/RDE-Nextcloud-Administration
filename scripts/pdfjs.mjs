// Legt die Begleitdateien von pdf.js neben die gebaute Oberfläche.
import { cpSync, mkdirSync } from 'node:fs'

mkdirSync('js/pdfjs', { recursive: true })
for (const folder of ['cmaps', 'standard_fonts', 'wasm', 'iccs']) {
	cpSync(`node_modules/pdfjs-dist/${folder}`, `js/pdfjs/${folder}`, { recursive: true })
}
cpSync('node_modules/pdfjs-dist/build/pdf.worker.min.mjs', 'js/pdfjs/pdf.worker.min.mjs')

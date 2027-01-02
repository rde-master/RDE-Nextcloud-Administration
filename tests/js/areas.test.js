import { expect, test } from 'vitest'
import { areaFromHash, visibleAreas } from '../../src/services/areas.js'

const ids = (access) => visibleAreas(access).map((area) => area.id)

test('jedes Recht zeigt nur seine Bereiche', () => {
	expect(ids({})).toEqual([])
	expect(ids({ sort: true })).toEqual(['sortieren', 'ohne-tags', 'verlauf'])
	expect(ids({ admin: true })).toEqual(['backup', 'einstellungen'])
	expect(ids({ admin: true, sort: true })).toHaveLength(5)
})

test('unerlaubte oder unbekannte Adressen führen zum ersten erlaubten Bereich', () => {
	const areas = visibleAreas({ sort: true })
	expect(areaFromHash('#/verlauf', areas)).toBe('verlauf')
	expect(areaFromHash('#/backup', areas)).toBe('sortieren')
	expect(areaFromHash('', areas)).toBe('sortieren')
	expect(areaFromHash('#/x', [])).toBeNull()
})

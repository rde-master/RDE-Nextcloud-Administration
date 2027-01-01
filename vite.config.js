import { createAppConfig } from '@nextcloud/vite-config'

export default createAppConfig({
	main: 'src/main.js',
}, {
	// Lizenztexte aller gebündelten Bibliotheken gehören ins Paket.
	extractLicenseInformation: {},
	thirdPartyLicense: 'js/THIRD-PARTY-LICENSES.txt',
	inlineCSS: false,
})

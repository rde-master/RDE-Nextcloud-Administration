import { InvalidFilenameError, InvalidFilenameErrorReason, validateFilename } from '@nextcloud/files'

/** Erklärung, warum ein Name nicht geht, sonst ''. Es gelten die Regeln der jeweiligen Nextcloud. */
export function nameError(name, suffix = '') {
	if (name.trim() === '') {
		return 'Bitte einen Namen eingeben.'
	}
	if (name !== name.trim()) {
		return 'Der Name darf nicht mit einem Leerzeichen beginnen oder enden.'
	}
	try {
		validateFilename(name + suffix)
		return ''
	} catch (error) {
		if (!(error instanceof InvalidFilenameError)) {
			throw error
		}
		switch (error.reason) {
		case InvalidFilenameErrorReason.Character:
			return `Das Zeichen „${error.segment}“ ist nicht erlaubt.`
		case InvalidFilenameErrorReason.ReservedName:
			return `Der Name „${error.segment}“ ist reserviert.`
		case InvalidFilenameErrorReason.Extension:
			return `Die Endung „${error.segment}“ ist nicht erlaubt.`
		default:
			return 'Dieser Name ist nicht erlaubt.'
		}
	}
}

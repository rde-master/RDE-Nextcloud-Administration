<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Gemeinsame Festlegungen des Dateiformats, beschrieben in docs/Dateiformat.md. */
final class BackupFormat {
	public const MAGIC = "RDEBAK1\n";
	public const VERSION = 1;
	public const MAX_HEADER = 65536;
	/** Klartext je verschlüsseltem Block */
	public const BLOCK = 262144;

	public const META = 'M';
	public const TABLE = 'T';
	public const ROWS = 'R';
	public const TABLE_END = 'E';
	public const CONFIG = 'C';
	public const INDEX = 'Z';

	public const OPS = 3;
	public const MEMORY = 67108864;
	private const MAX_OPS = 20;
	private const MAX_MEMORY = 1073741824;

	public static function deriveKey(#[\SensitiveParameter] string $password, string $salt, int $ops, int $memory): string {
		// Grenzen, damit eine manipulierte Datei den Server nicht lahmlegt.
		if (strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES
			|| $ops < SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE || $ops > self::MAX_OPS
			|| $memory < SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE || $memory > self::MAX_MEMORY) {
			throw new BackupException('Die Angaben zur Verschlüsselung im Dateikopf sind ungültig.');
		}
		try {
			return sodium_crypto_pwhash(
				SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,
				$password, $salt, $ops, $memory, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13,
			);
		} catch (\SodiumException) {
			throw new BackupException('Der Schlüssel konnte nicht berechnet werden. Vermutlich fehlt Arbeitsspeicher.');
		}
	}

	/** @param list<?string> $values */
	public static function packRow(array $values): string {
		$row = '';
		foreach ($values as $value) {
			$row .= $value === null ? "\0" : "\1" . pack('N', strlen($value)) . $value;
		}
		return $row;
	}

	/** @return \Generator<int, list<?string>> */
	public static function unpackRows(string $data, int $columns): \Generator {
		$position = 0;
		$length = strlen($data);
		while ($position < $length) {
			$row = [];
			for ($i = 0; $i < $columns; $i++) {
				$marker = $data[$position++] ?? '';
				if ($marker === "\0") {
					$row[] = null;
					continue;
				}
				if ($marker !== "\1" || $position + 4 > $length) {
					throw new BackupException('Die Sicherung enthält unlesbare Zeilen.');
				}
				$size = unpack('N', $data, $position)[1];
				$position += 4;
				if ($position + $size > $length) {
					throw new BackupException('Die Sicherung enthält unlesbare Zeilen.');
				}
				$row[] = substr($data, $position, $size);
				$position += $size;
			}
			yield $row;
		}
	}
}

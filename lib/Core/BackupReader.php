<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Liest eine Sicherung und prüft dabei jeden Block. */
final class BackupReader {
	/** @var array<string, mixed> */
	public readonly array $header;
	private readonly string $aad;

	/** @param resource $stream */
	public function __construct(private $stream) {
		[$this->header, $this->aad] = self::parseHeader($stream);
	}

	/**
	 * Angaben aus dem Dateikopf, ohne Passwort lesbar.
	 *
	 * @param resource $stream
	 * @return array{0: array<string, mixed>, 1: string}
	 */
	private static function parseHeader($stream): array {
		$start = self::read($stream, strlen(BackupFormat::MAGIC) + 4);
		if (strlen($start) !== strlen(BackupFormat::MAGIC) + 4 || !str_starts_with($start, BackupFormat::MAGIC)) {
			throw new BackupException('Das ist keine Sicherung dieser App.');
		}
		$length = unpack('N', $start, strlen(BackupFormat::MAGIC))[1];
		$json = $length <= BackupFormat::MAX_HEADER ? self::read($stream, $length) : '';
		$header = strlen($json) === $length ? json_decode($json, true) : null;
		if (!is_array($header)) {
			throw new BackupException('Der Kopf der Sicherung ist beschädigt.');
		}
		if (($header['format'] ?? null) !== BackupFormat::VERSION) {
			throw new BackupException('Dieses Format kennt diese Version nicht. Bitte eine neuere Version verwenden.');
		}
		return [$header, $start . $json];
	}

	/**
	 * Alle Datensätze als [Typ, Inhalt]. Kann je Objekt einmal durchlaufen werden.
	 *
	 * @return \Generator<int, array{0: string, 1: string}>
	 */
	public function records(#[\SensitiveParameter] string $password): \Generator {
		$buffer = '';
		$offset = 0;
		foreach ($this->chunks($password) as $chunk) {
			$buffer = substr($buffer, $offset) . $chunk;
			$offset = 0;
			while (strlen($buffer) - $offset >= 5) {
				$length = unpack('N', $buffer, $offset + 1)[1];
				if (strlen($buffer) - $offset - 5 < $length) {
					break;
				}
				yield [$buffer[$offset], substr($buffer, $offset + 5, $length)];
				$offset += 5 + $length;
			}
		}
		if (strlen($buffer) !== $offset) {
			throw new BackupException('Die Sicherung ist unvollständig.');
		}
	}

	private function chunks(#[\SensitiveParameter] string $password): \Generator {
		$salt = base64_decode((string)($this->header['salt'] ?? ''), true);
		$key = BackupFormat::deriveKey($password, $salt === false ? '' : $salt, (int)($this->header['ops'] ?? 0), (int)($this->header['memory'] ?? 0));
		$streamHeader = self::read($this->stream, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
		if (strlen($streamHeader) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
			throw new BackupException('Die Sicherung ist abgeschnitten.');
		}
		$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $key);
		sodium_memzero($key);
		$inflate = inflate_init(ZLIB_ENCODING_GZIP);
		$aad = $this->aad;
		do {
			$size = self::read($this->stream, 4);
			$length = strlen($size) === 4 ? unpack('N', $size)[1] : 0;
			if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
				|| $length > BackupFormat::BLOCK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
				throw new BackupException($aad === '' ? 'Die Sicherung ist abgeschnitten oder beschädigt.' : 'Die Sicherung ist beschädigt.');
			}
			$cipher = self::read($this->stream, $length);
			$result = strlen($cipher) === $length ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $aad) : false;
			if ($result === false) {
				throw new BackupException($aad !== ''
					? 'Das Passwort ist falsch, oder die Sicherung ist beschädigt.'
					: 'Die Sicherung ist abgeschnitten oder beschädigt.');
			}
			$aad = '';
			[$plain, $tag] = $result;
			// In kleinen Stücken entpacken, damit stark komprimierte Daten den Speicher nicht sprengen.
			foreach (str_split($plain, 16384) as $part) {
				$data = @inflate_add($inflate, $part);
				if ($data === false) {
					throw new BackupException('Die Sicherung lässt sich nicht entpacken.');
				}
				if ($data !== '') {
					yield $data;
				}
			}
		} while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
		if (inflate_get_status($inflate) !== ZLIB_STREAM_END || self::read($this->stream, 1) !== '') {
			throw new BackupException('Die Sicherung ist beschädigt.');
		}
	}

	/** @param resource $stream */
	private static function read($stream, int $length): string {
		$data = '';
		while (strlen($data) < $length) {
			$part = fread($stream, $length - strlen($data));
			if ($part === false || $part === '') {
				break;
			}
			$data .= $part;
		}
		return $data;
	}
}

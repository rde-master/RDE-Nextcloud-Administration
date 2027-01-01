<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Schreibt Datensätze komprimiert und verschlüsselt. Klartext bleibt im Arbeitsspeicher. */
final class BackupWriter {
	private string $state;
	private \DeflateContext $deflate;
	private string $buffer = '';
	private string $aad;

	/**
	 * @param resource $stream
	 * @param array<string, scalar> $info unverschlüsselte Angaben für den Dateikopf
	 */
	public function __construct(private $stream, #[\SensitiveParameter] string $password, array $info) {
		$salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
		$key = BackupFormat::deriveKey($password, $salt, BackupFormat::OPS, BackupFormat::MEMORY);
		$header = json_encode($info + [
			'format' => BackupFormat::VERSION,
			'kdf' => 'argon2id13',
			'salt' => base64_encode($salt),
			'ops' => BackupFormat::OPS,
			'memory' => BackupFormat::MEMORY,
			'cipher' => 'secretstream_xchacha20poly1305',
			'compression' => 'gzip',
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		[$this->state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
		sodium_memzero($key);
		$this->deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
		// Der Kopf ist lesbar, wird aber mit dem ersten Block gegen Änderungen gesichert.
		$this->aad = BackupFormat::MAGIC . pack('N', strlen($header)) . $header;
		$this->write($this->aad . $streamHeader);
	}

	public function record(string $type, string $payload): void {
		$this->compress($type . pack('N', strlen($payload)) . $payload, ZLIB_NO_FLUSH);
	}

	public function finish(): void {
		$this->compress('', ZLIB_FINISH);
		$this->push($this->buffer, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
		$this->buffer = '';
		if (!fflush($this->stream)) {
			throw new BackupException('Die Sicherung konnte nicht geschrieben werden. Vermutlich ist der Speicher voll.');
		}
	}

	private function compress(string $data, int $flush): void {
		$this->buffer .= deflate_add($this->deflate, $data, $flush);
		while (strlen($this->buffer) > BackupFormat::BLOCK) {
			$this->push(substr($this->buffer, 0, BackupFormat::BLOCK), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);
			$this->buffer = substr($this->buffer, BackupFormat::BLOCK);
		}
	}

	private function push(string $plain, int $tag): void {
		$cipher = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $plain, $this->aad, $tag);
		$this->aad = '';
		$this->write(pack('N', strlen($cipher)) . $cipher);
	}

	private function write(string $data): void {
		while ($data !== '') {
			$written = @fwrite($this->stream, $data);
			if ($written === false || $written === 0) {
				throw new BackupException('Die Sicherung konnte nicht geschrieben werden. Vermutlich ist der Speicher voll.');
			}
			$data = substr($data, $written);
		}
	}
}

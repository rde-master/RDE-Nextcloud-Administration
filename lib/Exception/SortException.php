<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Exception;

use OCP\AppFramework\Http;

/** Ein Vorgang geht so nicht. Die Meldung ist für Menschen, der Code für die Oberfläche. */
final class SortException extends \Exception {
	public const GONE = 'gone';
	public const CHANGED = 'changed';
	public const INVALID = 'invalid';
	public const FORBIDDEN = 'forbidden';
	public const EXISTS = 'exists';
	public const MOVED = 'moved';
	public const FAILED = 'failed';

	/** @param array<string, mixed> $data zusätzliche Angaben für die Oberfläche */
	public function __construct(
		public readonly string $reason,
		string $message,
		public readonly array $data = [],
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function status(): int {
		return match ($this->reason) {
			self::GONE => Http::STATUS_NOT_FOUND,
			self::INVALID => Http::STATUS_UNPROCESSABLE_ENTITY,
			self::FORBIDDEN => Http::STATUS_FORBIDDEN,
			self::FAILED => Http::STATUS_INTERNAL_SERVER_ERROR,
			default => Http::STATUS_CONFLICT,
		};
	}
}

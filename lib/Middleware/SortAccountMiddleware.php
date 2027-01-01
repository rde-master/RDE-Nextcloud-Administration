<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Middleware;

use OCA\RdeNextcloudAdministration\Attribute\SortAccountRequired;
use OCA\RdeNextcloudAdministration\Exception\AccessDeniedException;
use OCA\RdeNextcloudAdministration\Exception\SortException;
use OCA\RdeNextcloudAdministration\Service\AccessService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;

final class SortAccountMiddleware extends Middleware {
	public function __construct(
		private readonly AccessService $access,
	) {
	}

	public function beforeController(Controller $controller, string $methodName): void {
		$attributes = (new \ReflectionMethod($controller, $methodName))->getAttributes(SortAccountRequired::class);
		if ($attributes !== [] && !$this->access->isSortAccount()) {
			throw new AccessDeniedException('Dieser Bereich gehört dem festgelegten Sortierkonto.');
		}
	}

	public function afterException(Controller $controller, string $methodName, \Exception $exception): Response {
		if ($exception instanceof AccessDeniedException) {
			return new JSONResponse(['message' => $exception->getMessage()], Http::STATUS_FORBIDDEN);
		}
		if ($exception instanceof SortException) {
			return new JSONResponse(['message' => $exception->getMessage(), 'reason' => $exception->reason] + $exception->data, $exception->status());
		}
		throw $exception;
	}
}

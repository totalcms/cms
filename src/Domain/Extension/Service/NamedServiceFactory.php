<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * An extension's service factory, wrapped so that its failure says whose it is.
 *
 * A factory given to addContainerDefinition() runs on the first get(), long
 * after register(): in a template, a route or another extension. The
 * exception it throws there names only the service, and reaches whichever
 * log that caller writes to. The wrapper puts the extension and the service
 * in the extensions log, and throws the same exception on.
 */
final class NamedServiceFactory
{
	/**
	 * @param callable(ContainerInterface):mixed $factory
	 *
	 * @return \Closure(ContainerInterface):mixed
	 */
	public static function wrap(string $extensionId, string $serviceId, callable $factory, LoggerInterface $logger): \Closure
	{
		return static function (ContainerInterface $container) use ($extensionId, $serviceId, $factory, $logger): mixed {
			try {
				return $factory($container);
			} catch (\Throwable $e) {
				$logger->error("Extension '{$extensionId}': the service '{$serviceId}' could not be built: {$e->getMessage()}", [
					'extension' => $extensionId,
					'service'   => $serviceId,
					'exception' => $e,
				]);

				throw $e;
			}
		};
	}
}

<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Exception;

/**
 * A rating or comment request that is turned down, with the HTTP status the
 * routes answer it with. Its message is written for the visitor.
 */
interface Refusal extends \Throwable
{
	public function status(): int;
}

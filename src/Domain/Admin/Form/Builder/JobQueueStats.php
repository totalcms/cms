<?php

namespace TotalCMS\Domain\Admin\Form\Builder;

use TotalCMS\Domain\JobQueue\Service\JobManager;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

readonly class JobQueueStats implements \Stringable
{
	public function __construct(
		private string $api,
		private JobManager $jobManager,
		private string $collection = '',
	) {
	}

	public function tableByType(string $header = 'Job Queue by Type'): string
	{
		$stats = $this->collection === ''
			? $this->jobManager->queueByType()
			: $this->jobManager->queueByTypeForCollection($this->collection);

		$rows = '';
		foreach ($stats as $key => $value) {
			$col1     = HTMLUtils::element('td', $key);
			$col2     = HTMLUtils::element('td', strval($value));
			$cssClass = str_replace(' ', '-', strtolower($key));
			$rows .= HTMLUtils::element('tr', $col1 . $col2, ['class' => $cssClass]);
		}

		$table = HTMLUtils::element('table', $rows, [
			'class' => 'jobqueue-stats jobqueue-by-type cms-colors',
		]);

		$header  = HTMLUtils::element('h4', $header);

		return HTMLUtils::element('div', $header . $table, [
			'class' => 'jobqueue-stats-wrapper',
		]);
	}

	public function tableByStatus(string $header = 'Job Queue by Status'): string
	{
		$stats = $this->collection === ''
			? $this->jobManager->queueByStatus()
			: $this->jobManager->queueByStatusForCollection($this->collection);

		$rows = '';
		foreach ($stats as $key => $value) {
			$col1 = HTMLUtils::element('td', $key);
			$col2 = HTMLUtils::element('td', strval($value));
			$rows .= HTMLUtils::element('tr', $col1 . $col2, ['class' => strtolower($key)]);
		}

		$table = HTMLUtils::element('table', $rows, [
			'class' => 'jobqueue-stats jobqueue-by-status cms-colors',
		]);

		$header  = HTMLUtils::element('h4', $header);

		return HTMLUtils::element('div', $header . $table, [
			'class' => 'jobqueue-stats-wrapper',
		]);
	}

	public function allStatsTables(): string
	{
		return $this->tableByType() . $this->tableByStatus();
	}

	public function allStats(): string
	{
		$route = $this->collection === ''
			? $this->api . '/jobqueue/stats/html'
			: $this->api . '/jobqueue/stats/' . $this->collection . '/html';

		return HTMLUtils::element('div', $this->allStatsTables(), [
			'class'      => 'jobqueue-all-stats',
			'hx-get'     => $route,
			'hx-trigger' => 'every 5s',
			'hx-swap'    => 'innerHTML',
		]);
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->allStats();
	}
}

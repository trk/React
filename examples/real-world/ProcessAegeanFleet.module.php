<?php declare(strict_types=1);

namespace ProcessWire;

/**
 * Aegean Voyages — Custom ProcessReact Admin Workspace Example.
 *
 * Demonstrates extending ProcessReact with dedicated per-module bundles,
 * RBAC permission checks, and localized UI strings.
 */
class ProcessAegeanFleet extends ProcessReact implements Module
{
	public static function getModuleInfo(): array
	{
		return [
			'title' => 'Aegean Fleet Operations',
			'version' => 100,
			'summary' => 'Custom ProcessReact workspace for managing Aegean Voyages fleet readiness.',
			'permission' => 'page-edit',
			'requires' => ['PHP>=8.4', 'ProcessWire>=3.0.271', 'Inertia', 'React'],
			'page' => [
				'name' => 'aegean-fleet',
				'parent' => 'setup',
				'title' => 'Aegean Fleet',
			],
		];
	}

	public function ___execute(): string
	{
		return $this->renderReact('AegeanFleet/Overview', [
			'kpis' => [
				'activeYachts' => 18,
				'gocekBerths' => 12,
				'bodrumBerths' => 6,
			],
			'marinaFilter' => $this->wire()->input->get->text('marina'),
		]);
	}
}

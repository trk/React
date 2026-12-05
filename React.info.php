<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'React',
	'version' => 41,
	'summary' => 'Shared React 19 + Inertia v3 + Tailwind CSS v4 runtime, admin shell, form controls, rich text editor, vector icons, and interactive data viewports for ProcessWire.',
	'href' => 'https://github.com/trk/React',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'icon' => 'bolt',
	'singular' => true,
	'autoload' => true,
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Inertia',
	],
	'installs' => [
		'MarkupReactTable',
		'MarkupReactCards',
		'MarkupReactTab',
		'InputfieldReactKeyValue',
		'InputfieldReactCondition',
		'InputfieldReactLink',
		'InputfieldReactIcon',
		'InputfieldReactM2O',
		'InputfieldReactM2M',
		'InputfieldReactO2M',
		'InputfieldReactM2A',
		'InputfieldTiptap',
		'TextformatterTiptapMiniBlocks',
		'InputfieldReactFile',
		'InputfieldReactImage',
	],
];

<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Tiptap\TiptapConfigFormBuilder;

/**
 * Module configuration for `InputfieldTiptap` (`Modules > Configure > InputfieldTiptap`).
 */
class InputfieldTiptapConfig extends ModuleConfig
{
	/**
	 * @return array<string, mixed>
	 */
	public function getDefaults(): array
	{
		return [
			'preset' => 'editor',
			'toolbar' => 'styles | bold italic underline strike code highlight | alignleft aligncenter alignright | bullist numlist tasklist blockquote codeblock | link image table hr | removeformat source | undo redo',
			'bubbleToolbar' => 'bold italic underline strike code highlight | link removeformat',
			'headlines' => ['h2', 'h3', 'h4'],
			'features' => ['toolbar', 'stickybars', 'bubbleMenu', 'statusbar', 'spellcheck', 'purifier', 'pasteFilter', 'sourceCode', 'imgUpload', 'imgResize'],
			'toggles' => [4, 16],
			'height' => 260,
			'maxHeight' => 640,
			'inlineMode' => 0,
			'slashMenu' => 0,
			'miniBlocks' => [],
			'imageFields' => [],
			'defaultsJSON' => '',
			'extraCSS' => '',
			'settingsField' => '',
			'settingsJSON' => '',
		];
	}

	public function getInputfields(): InputfieldWrapper
	{
		$this->wire()->classLoader->addNamespace('Totoglu\\React', __DIR__ . '/src/');
		$inputfields = $this->wire(new InputfieldWrapper());
		TiptapConfigFormBuilder::buildModuleConfigInputfields($this, $inputfields);

		return $inputfields;
	}
}

<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Icon\IconManager;
use Totoglu\React\Theme\ThemePreset;
use Totoglu\React\Theme\ThemeTokenParser;

/**
 * Module configuration for `React` (`Modules > Configure > React`).
 */
class ReactConfig extends ModuleConfig
{
	/**
	 * @return array<string, mixed>
	 */
	public function getDefaults(): array
	{
		return [
			'defaultTheme' => 'system',
			'themePreset' => 'native',
			'themeCustomTokens' => '',
			'enableKeyboardShortcuts' => true,
			'adminReturnLabel' => 'Panel',
			'useReactMediaFields' => false,
			'enableAdminVectorIcons' => true,
			'adminIconPreviewSize' => 28,
		];
	}

	public function getInputfields(): InputfieldWrapper
	{
		$wire = $this->wire();
		$wire->classLoader->addNamespace('Totoglu\\React', __DIR__ . '/src/');
		$modules = $wire->modules;
		$inputfields = $this->wire(new InputfieldWrapper());
		$data = array_merge($this->getDefaults(), $this->getArray());

		/** @var InputfieldSelect $theme */
		$theme = $modules->get('InputfieldSelect');
		$theme->attr('name', 'defaultTheme');
		$theme->label = $this->_('Default Theme Mode');
		$theme->description = $this->_('Select the default color theme for React admin pages and data views.');
		$theme->addOptions([
			'system' => $this->_('System Preference (Auto)'),
			'light' => $this->_('Light Mode'),
			'dark' => $this->_('Dark Mode'),
		]);
		$theme->val((string) ($data['defaultTheme'] ?: 'system'));
		$theme->set('rwControl', 'segmented');
		$theme->columnWidth = 50;
		$inputfields->add($theme);

		$resolvedPreset = ThemePreset::tryFrom((string) ($data['themePreset'] ?? 'native')) ?? ThemePreset::Native;

		/** @var InputfieldSelect $themePreset */
		$themePreset = $modules->get('InputfieldSelect');
		$themePreset->attr('name', 'themePreset');
		$themePreset->label = $this->_('Default Theme Preset');
		$themePreset->description = $this->_('Default color theme applied across React workspaces, embedded module panels, overlays, and form controls when a user has not selected a personal theme scheme in their Workspace account menu.');
		$themePreset->required = true;
		$themePreset->addOptions([
			ThemePreset::Native->value => $this->_('ProcessWire Native (Admin Color Scheme)'),
			ThemePreset::Neutral->value => $this->_('Neutral'),
			ThemePreset::Slate->value => $this->_('Slate'),
			ThemePreset::Stone->value => $this->_('Stone'),
			ThemePreset::Ocean->value => $this->_('Ocean'),
			ThemePreset::Indigo->value => $this->_('Indigo'),
			ThemePreset::Teal->value => $this->_('Teal'),
			ThemePreset::Custom->value => $this->_('Custom Theme Tokens'),
		]);
		$themePreset->val($resolvedPreset->value);
		$themePreset->columnWidth = 50;
		$inputfields->add($themePreset);

		/** @var InputfieldTextarea $customTokens */
		$customTokens = $modules->get('InputfieldTextarea');
		$customTokens->attr('name', 'themeCustomTokens');
		$customTokens->label = $this->_('Custom Theme Tokens (CSS)');
		$customTokens->description = $this->_('Paste Tailwind CSS v4 theme variables (`:root { ... }` for light mode and `.dark { ... }` for dark mode). Only recognized color, radius, font, and shadow tokens with safe values are applied; everything else is ignored.');
		$customTokens->attr('rows', 12);
		$customTokens->showIf = 'themePreset=' . ThemePreset::Custom->value;
		$customTokensRaw = (string) ($data['themeCustomTokens'] ?? '');
		$customTokens->val($customTokensRaw);
		$tokenParser = new ThemeTokenParser();
		if (
			$resolvedPreset === ThemePreset::Custom
			&& !$tokenParser->isComplete($tokenParser->parse($customTokensRaw))
		) {
			$customTokens->error($this->_('Custom theme tokens must define at least --background, --foreground, --primary, and --primary-foreground. The native admin theme is used until they are valid.'));
		}
		$inputfields->add($customTokens);

		/** @var InputfieldCheckbox $shortcuts */
		$shortcuts = $modules->get('InputfieldCheckbox');
		$shortcuts->attr('name', 'enableKeyboardShortcuts');
		$shortcuts->label = $this->_('Enable Keyboard Shortcuts');
		$shortcuts->description = $this->_('Enable Cmd/Ctrl+K command palette, shortcut help dialog (?), form save shortcuts, viewport shortcuts, and keyboard navigation inside React workspaces.');
		$shortcuts->attr('checked', !empty($data['enableKeyboardShortcuts']) ? 'checked' : '');
		$inputfields->add($shortcuts);

		/** @var InputfieldText $returnLabel */
		$returnLabel = $modules->get('InputfieldText');
		$returnLabel->attr('name', 'adminReturnLabel');
		$returnLabel->label = $this->_('Admin Return Button Label');
		$returnLabel->description = $this->_('Label displayed on the top-left button that returns from a Workspace to the main Admin panel (default: Panel). Supports multi-language values.');
		$returnLabel->useLanguages = true;
		$returnLabel->val((string) ($data['adminReturnLabel'] ?: 'Panel'));
		$languages = $wire->languages;
		if ($languages !== null) {
			foreach ($languages as $lang) {
				if ($lang instanceof Page && (method_exists($lang, 'isDefault') ? !$lang->isDefault() : $lang->name !== 'default')) {
					$returnLabel->set('value' . (int) $lang->id, (string) ($this->get('adminReturnLabel__' . (int) $lang->id) ?? ''));
				}
			}
		}
		$inputfields->add($returnLabel);

		/** @var InputfieldCheckbox $reactMedia */
		$reactMedia = $modules->get('InputfieldCheckbox');
		$reactMedia->attr('name', 'useReactMediaFields');
		$reactMedia->label = $this->_('Use React Image & File Editors on Pages');
		$reactMedia->description = $this->_('Automatically upgrade standard Image and File fields on Pages (including Repeaters) to use the React Image and React File editors while keeping existing stored data unchanged.');
		$reactMedia->notes = $this->_('Individual fields can also select React Image or React File under Setup > Fields > Details > Inputfield Type.');
		$reactMedia->attr('checked', !empty($data['useReactMediaFields']) ? 'checked' : '');
		$inputfields->add($reactMedia);

		/** @var InputfieldCheckbox $adminIcons */
		$adminIcons = $modules->get('InputfieldCheckbox');
		$adminIcons->attr('name', 'enableAdminVectorIcons');
		$adminIcons->label = $this->_('Enable Vector Icons for ProcessWire Templates, Fields & Admin Pages');
		$adminIcons->description = $this->_('Adds a Vector Icon picker below the standard Icon field on Setup > Templates and Setup > Fields (as well as admin page settings), showing your chosen icon in crisp vector quality across the admin panel.');
		$adminIcons->attr('checked', !empty($data['enableAdminVectorIcons']) ? 'checked' : '');
		$adminIcons->columnWidth = 70;
		$inputfields->add($adminIcons);

		/** @var InputfieldInteger $adminIconSize */
		$adminIconSize = $modules->get('InputfieldInteger');
		$adminIconSize->attr('name', 'adminIconPreviewSize');
		$adminIconSize->label = $this->_('Admin Icon Picker Preview Size (px)');
		$adminIconSize->description = $this->_('Preview icon size on Edit Template and Edit Field screens (16–64).');
		$adminIconSize->val(IconManager::clampSize($data['adminIconPreviewSize'] ?? 28, 28));
		$adminIconSize->showIf = 'enableAdminVectorIcons=1';
		$adminIconSize->columnWidth = 30;
		$inputfields->add($adminIconSize);

		return $inputfields;
	}
}

<?php

declare(strict_types=1);

namespace Totoglu\React\Form;

use ProcessWire\Inputfield;
use ProcessWire\Wire;

/**
 * Pure condition, `valibot` validation-rule, and connected-field (`slug` / `calculation`)
 * normalization helpers extracted from `FormSchemaSerializer`.
 */
final class FormRuleNormalizer
{
	/**
	 * Read an `Inputfield` data/setting key safely, checking `data()` first and discarding `Wire` fuel collisions.
	 */
	public static function readInputfieldDataSetting(Inputfield $inputfield, string $key): mixed
	{
		$val = $inputfield->data($key);
		if ($val === null) {
			$val = $inputfield->getSetting($key);
		}

		return $val instanceof Wire ? null : $val;
	}

	/**
	 * Normalize a condition specification (selector string, `['field' => ..., 'operator' => ..., 'value' => ...]`,
	 * list of rule objects, or associative `['field' => 'value']` map) into a ProcessWire selector string.
	 */
	public static function normalizeConditionExpression(mixed $raw): string
	{
		if (is_string($raw)) {
			return trim($raw);
		}
		if (!is_array($raw) || $raw === []) {
			return '';
		}

		$formatSingleRule = static function (string $field, string $op, mixed $val): string {
			$cleanField = trim($field);
			if ($cleanField === '') {
				return '';
			}
			$cleanOp = trim($op);
			if ($cleanOp === '' || $cleanOp === '==' || $cleanOp === '===') {
				$cleanOp = '=';
			} elseif ($cleanOp === '!==') {
				$cleanOp = '!=';
			}
			if (is_array($val)) {
				$valStr = implode('|', array_map(
					static fn($item): string => is_bool($item) ? ($item ? '1' : '0') : (string) $item,
					$val
				));
			} elseif (is_bool($val)) {
				$valStr = $val ? '1' : '0';
			} elseif ($val === null) {
				$valStr = '';
			} else {
				$valStr = (string) $val;
			}

			return $cleanField . $cleanOp . $valStr;
		};

		if (isset($raw['field']) && is_string($raw['field'])) {
			return $formatSingleRule(
				$raw['field'],
				isset($raw['operator']) && is_string($raw['operator']) ? $raw['operator'] : '=',
				$raw['value'] ?? ''
			);
		}

		$clauses = [];
		if (array_is_list($raw)) {
			foreach ($raw as $entry) {
				if (is_string($entry) && trim($entry) !== '') {
					$clauses[] = trim($entry);
				} elseif (is_array($entry) && isset($entry['field']) && is_string($entry['field'])) {
					$built = $formatSingleRule(
						$entry['field'],
						isset($entry['operator']) && is_string($entry['operator']) ? $entry['operator'] : '=',
						$entry['value'] ?? ''
					);
					if ($built !== '') {
						$clauses[] = $built;
					}
				}
			}

			return implode(', ', $clauses);
		}

		foreach ($raw as $fieldKey => $expectedVal) {
			if (!is_string($fieldKey) || trim($fieldKey) === '') {
				continue;
			}
			$built = $formatSingleRule($fieldKey, '=', $expectedVal);
			if ($built !== '') {
				$clauses[] = $built;
			}
		}

		return implode(', ', $clauses);
	}

	/**
	 * Extract normalized conditional state expressions (`show`, `hide`, `enable`, `disable`, `require`) from a declarative field array.
	 *
	 * @param array<string, mixed> $raw
	 * @return array{show: string, hide: string, enable: string, disable: string, require: string}
	 */
	public static function extractConditionsFromRaw(array $raw): array
	{
		$condMap = isset($raw['conditions']) && is_array($raw['conditions']) ? $raw['conditions'] : [];

		$rawShow = $condMap['show'] ?? $condMap['showIf'] ?? $raw['show'] ?? $raw['showIf'] ?? $raw['show_if'] ?? '';
		$rawHide = $condMap['hide'] ?? $condMap['hideIf'] ?? $raw['hide'] ?? $raw['hideIf'] ?? $raw['hide_if'] ?? '';
		$rawEnable = $condMap['enable'] ?? $condMap['enableIf'] ?? $raw['enable'] ?? $raw['enableIf'] ?? $raw['enable_if'] ?? '';
		$rawDisable = $condMap['disable']
			?? $condMap['disableIf']
			?? $condMap['readOnlyIf']
			?? $raw['disable']
			?? $raw['disableIf']
			?? $raw['disable_if']
			?? $raw['readOnlyIf']
			?? $raw['read_only_if']
			?? '';
		$rawRequire = $condMap['require']
			?? $condMap['requiredIf']
			?? $raw['require']
			?? $raw['requiredIf']
			?? $raw['required_if']
			?? (is_string($raw['required'] ?? null) && !in_array(strtolower(trim($raw['required'])), ['0', '1', 'true', 'false'], true) ? $raw['required'] : '');

		return [
			'show' => self::normalizeConditionExpression($rawShow),
			'hide' => self::normalizeConditionExpression($rawHide),
			'enable' => self::normalizeConditionExpression($rawEnable),
			'disable' => self::normalizeConditionExpression($rawDisable),
			'require' => self::normalizeConditionExpression($rawRequire),
		];
	}

	/**
	 * Extract normalized conditional state expressions (`show`, `hide`, `enable`, `disable`, `require`) from a ProcessWire `Inputfield`.
	 *
	 * @return array{show: string, hide: string, enable: string, disable: string, require: string}
	 */
	public static function extractConditionsFromInputfield(Inputfield $inputfield): array
	{
		$attrs = $inputfield->getAttributes();
		$condMap = $inputfield->get('_rwConditions') ?? $inputfield->get('conditions');
		$condArr = is_array($condMap) ? $condMap : [];

		$rawShow = $condArr['show']
			?? $condArr['showIf']
			?? $inputfield->getSetting('showIf')
			?? $inputfield->get('showIf')
			?? $inputfield->get('show')
			?? FormValueNormalizer::findDataAttribute($attrs, 'show-if', '')
			?? '';
		$rawHide = $condArr['hide']
			?? $condArr['hideIf']
			?? $inputfield->getSetting('hideIf')
			?? $inputfield->get('hideIf')
			?? $inputfield->get('hide')
			?? FormValueNormalizer::findDataAttribute($attrs, 'hide-if', '')
			?? '';
		$rawEnable = $condArr['enable']
			?? $condArr['enableIf']
			?? $inputfield->getSetting('enableIf')
			?? $inputfield->get('enableIf')
			?? $inputfield->get('enable')
			?? FormValueNormalizer::findDataAttribute($attrs, 'enable-if', '')
			?? '';
		$rawDisable = $condArr['disable']
			?? $condArr['disableIf']
			?? $condArr['readOnlyIf']
			?? $inputfield->getSetting('disableIf')
			?? $inputfield->getSetting('readOnlyIf')
			?? $inputfield->get('disableIf')
			?? $inputfield->get('readOnlyIf')
			?? $inputfield->get('disable')
			?? FormValueNormalizer::findDataAttribute($attrs, 'disable-if', '')
			?? FormValueNormalizer::findDataAttribute($attrs, 'readonly-if', '')
			?? '';
		$rawRequire = $condArr['require']
			?? $condArr['requiredIf']
			?? $inputfield->getSetting('requiredIf')
			?? $inputfield->get('requiredIf')
			?? $inputfield->get('require')
			?? FormValueNormalizer::findDataAttribute($attrs, 'required-if', '')
			?? '';

		return [
			'show' => self::normalizeConditionExpression($rawShow),
			'hide' => self::normalizeConditionExpression($rawHide),
			'enable' => self::normalizeConditionExpression($rawEnable),
			'disable' => self::normalizeConditionExpression($rawDisable),
			'require' => self::normalizeConditionExpression($rawRequire),
		];
	}

	/**
	 * Normalize `valibot` validation rules from a declarative field specification.
	 *
	 * Supports both flat rules (`minLength: 3`) and structured rule objects (`minLength: ['value' => 3, 'message' => 'Too short']`).
	 *
	 * @param array<string, mixed> $raw
	 * @param array{show: string, hide: string, enable: string, disable: string, require: string} $conditions
	 * @return array<string, mixed>
	 */
	public static function normalizeValidationRules(array $raw, array $conditions = ['show' => '', 'hide' => '', 'enable' => '', 'disable' => '', 'require' => '']): array
	{
		$nestedRules = [];
		if (isset($raw['rules']) && is_array($raw['rules'])) {
			$nestedRules = array_merge($nestedRules, $raw['rules']);
		}
		if (isset($raw['validation']) && is_array($raw['validation'])) {
			$nestedRules = array_merge($nestedRules, $raw['validation']);
		}

		/** @var array<string, string> $messages */
		$messages = [];
		if (isset($raw['messages']) && is_array($raw['messages'])) {
			foreach ($raw['messages'] as $mk => $mv) {
				if (is_string($mk) && is_scalar($mv) && trim((string) $mv) !== '') {
					$messages[$mk] = trim((string) $mv);
				}
			}
		}
		if (isset($nestedRules['messages']) && is_array($nestedRules['messages'])) {
			foreach ($nestedRules['messages'] as $mk => $mv) {
				if (is_string($mk) && is_scalar($mv) && trim((string) $mv) !== '') {
					$messages[$mk] = trim((string) $mv);
				}
			}
		}

		$unwrapRule = static function (string $ruleKey, mixed $candidate) use (&$messages): mixed {
			if (is_array($candidate) && array_key_exists('value', $candidate)) {
				if (isset($candidate['message']) && is_scalar($candidate['message']) && trim((string) $candidate['message']) !== '') {
					$messages[$ruleKey] = trim((string) $candidate['message']);
				}
				return $candidate['value'];
			}
			return $candidate;
		};

		$pickRule = static function (string $canonicalKey, array $aliases) use ($nestedRules, $raw, $unwrapRule): mixed {
			foreach ($aliases as $alias) {
				if (array_key_exists($alias, $nestedRules)) {
					return $unwrapRule($canonicalKey, $nestedRules[$alias]);
				}
			}
			foreach ($aliases as $alias) {
				if (array_key_exists($alias, $raw)) {
					return $unwrapRule($canonicalKey, $raw[$alias]);
				}
			}
			return null;
		};

		$rawReq = $pickRule('required', ['required']);
		$required = false;
		if (is_string($rawReq)) {
			$trimmedReq = trim($rawReq);
			$lowerReq = strtolower($trimmedReq);
			if ($lowerReq === 'true' || $trimmedReq === '1') {
				$required = true;
			} elseif ($lowerReq !== 'false' && $trimmedReq !== '0' && $trimmedReq !== '') {
				$required = true;
				if (!str_contains($trimmedReq, '=') && !str_contains($trimmedReq, '>') && !str_contains($trimmedReq, '<')) {
					$messages['required'] = $trimmedReq;
				}
			}
		} else {
			$required = (bool) $rawReq;
		}
		if ($conditions['require'] !== '') {
			$required = true;
		}

		$minLengthRaw = $pickRule('minLength', ['minLength', 'minlength', 'min_length']);
		$maxLengthRaw = $pickRule('maxLength', ['maxLength', 'maxlength', 'max_length']);
		$lengthRaw = $pickRule('length', ['length', 'exactLength']);
		$minRaw = $pickRule('min', ['min', 'minValue', 'min_value']);
		$maxRaw = $pickRule('max', ['max', 'maxValue', 'max_value']);
		$stepRaw = $pickRule('step', ['step']);
		$patternRaw = $pickRule('pattern', ['pattern', 'regex', 'validationRegex', 'validation_regex']);
		$formatRaw = $pickRule('format', ['format', 'validator']);

		$supportedFormats = [
			'email', 'url', 'uuid', 'ip', 'ipv4', 'ipv6',
			'isoDate', 'isoDateTime', 'isoTime', 'hexColor',
			'slug', 'alpha', 'alphanumeric', 'numeric', 'digits', 'json', 'creditCard',
		];
		$format = is_string($formatRaw) && trim($formatRaw) !== '' ? trim($formatRaw) : null;
		if ($format === null) {
			foreach ($supportedFormats as $fmtKey) {
				$flagCand = $nestedRules[$fmtKey] ?? $raw[$fmtKey] ?? null;
				if ($flagCand === true || $flagCand === 1 || $flagCand === '1') {
					$format = $fmtKey;
					break;
				}
				if (is_string($flagCand) && trim($flagCand) !== '' && strtolower(trim($flagCand)) !== 'false') {
					$format = $fmtKey;
					$messages['format'] = trim($flagCand);
					$messages[$fmtKey] = trim($flagCand);
					break;
				}
				if (is_array($flagCand) && !empty($flagCand['value'])) {
					$format = $fmtKey;
					if (isset($flagCand['message']) && is_scalar($flagCand['message'])) {
						$messages['format'] = trim((string) $flagCand['message']);
						$messages[$fmtKey] = trim((string) $flagCand['message']);
					}
					break;
				}
			}
		}
		if ($format === null) {
			$fieldType = strtolower(trim((string) ($raw['type'] ?? $raw['field_type'] ?? '')));
			$inputType = strtolower(trim((string) ($raw['inputType'] ?? '')));
			$editorMode = strtolower(trim((string) ($raw['editorMode'] ?? '')));
			if ($fieldType === 'email' || $inputType === 'email') {
				$format = 'email';
			} elseif ($fieldType === 'url' || $inputType === 'url') {
				$format = 'url';
			} elseif ($fieldType === 'slug') {
				$format = 'slug';
			} elseif ($fieldType === 'json' || $editorMode === 'json') {
				$format = 'json';
			}
		}

		$normalizeStringList = static function (mixed $cand): ?array {
			if (is_string($cand) && trim($cand) !== '') {
				return array_values(array_filter(array_map('trim', explode(',', $cand)), static fn(string $s): bool => $s !== ''));
			}
			if (is_array($cand) && $cand !== []) {
				$out = [];
				foreach ($cand as $item) {
					if (is_scalar($item) && trim((string) $item) !== '') {
						$out[] = trim((string) $item);
					}
				}
				return $out !== [] ? $out : null;
			}
			return null;
		};

		$startsWithRaw = $pickRule('startsWith', ['startsWith', 'starts_with']);
		$endsWithRaw = $pickRule('endsWith', ['endsWith', 'ends_with']);
		$includesRaw = $pickRule('includes', ['includes', 'contains']);
		$excludesRaw = $pickRule('excludes', ['excludes', 'notContains', 'not_contains']);
		$inRaw = $pickRule('in', ['in', 'oneOf', 'enum', 'allowedValues']);
		$notInRaw = $pickRule('notIn', ['notIn', 'notOneOf', 'disallowedValues']);

		$equalsFieldRaw = $pickRule('equalsField', ['equalsField', 'sameAs', 'matchField', 'match_field', 'confirmed']);
		$differentFromRaw = $pickRule('differentFrom', ['differentFrom', 'different_from', 'notMatchField']);
		$gtFieldRaw = $pickRule('gtField', ['gtField', 'gt_field']);
		$gteFieldRaw = $pickRule('gteField', ['gteField', 'gte_field', 'afterField', 'minField']);
		$ltFieldRaw = $pickRule('ltField', ['ltField', 'lt_field']);
		$lteFieldRaw = $pickRule('lteField', ['lteField', 'lte_field', 'beforeField', 'maxField']);

		$minItemsRaw = $pickRule('minItems', ['minItems', 'minRows', 'minFiles', 'min_items', 'min_rows']);
		$maxItemsRaw = $pickRule('maxItems', ['maxItems', 'maxRows', 'maxFiles', 'max_items', 'max_rows', 'max_files']);
		$keyPatternRaw = $pickRule('keyPattern', ['keyPattern', 'key_pattern']);
		$keyPatternMsgRaw = $nestedRules['keyPatternMessage'] ?? $raw['keyPatternMessage'] ?? $raw['key_pattern_message'] ?? null;
		if (is_scalar($keyPatternMsgRaw) && trim((string) $keyPatternMsgRaw) !== '' && !isset($messages['keyPattern'])) {
			$messages['keyPattern'] = trim((string) $keyPatternMsgRaw);
		}
		$maxFilesizeRaw = $pickRule('maxFilesize', ['maxFilesize', 'maxFileSize', 'max_file_size']);
		if ($maxFilesizeRaw === null && isset($raw['max_file_size_kb']) && (int) $raw['max_file_size_kb'] > 0) {
			$maxFilesizeRaw = (int) $raw['max_file_size_kb'] * 1024;
		}
		$validateIfRaw = $pickRule('validateIf', ['validateIf', 'validate_if']);

		return [
			'required' => $required,
			'requiredIf' => $conditions['require'],
			'validateIf' => self::normalizeConditionExpression($validateIfRaw),
			'minLength' => $minLengthRaw !== null && is_numeric($minLengthRaw) && (int) $minLengthRaw > 0 ? (int) $minLengthRaw : null,
			'maxLength' => $maxLengthRaw !== null && is_numeric($maxLengthRaw) && (int) $maxLengthRaw > 0 ? (int) $maxLengthRaw : null,
			'length' => $lengthRaw !== null && is_numeric($lengthRaw) && (int) $lengthRaw > 0 ? (int) $lengthRaw : null,
			'min' => $minRaw !== null && $minRaw !== '' ? (is_numeric($minRaw) ? 0 + $minRaw : (string) $minRaw) : null,
			'max' => $maxRaw !== null && $maxRaw !== '' ? (is_numeric($maxRaw) ? 0 + $maxRaw : (string) $maxRaw) : null,
			'step' => $stepRaw !== null && $stepRaw !== '' ? (is_numeric($stepRaw) ? 0 + $stepRaw : (string) $stepRaw) : null,
			'pattern' => is_string($patternRaw) && trim($patternRaw) !== '' ? trim($patternRaw) : null,
			'keyPattern' => is_string($keyPatternRaw) && trim($keyPatternRaw) !== '' ? trim($keyPatternRaw) : null,
			'format' => $format,
			'startsWith' => is_string($startsWithRaw) && $startsWithRaw !== '' ? $startsWithRaw : null,
			'endsWith' => is_string($endsWithRaw) && $endsWithRaw !== '' ? $endsWithRaw : null,
			'includes' => is_string($includesRaw) && $includesRaw !== '' ? $includesRaw : null,
			'excludes' => is_string($excludesRaw) && $excludesRaw !== '' ? $excludesRaw : null,
			'in' => $normalizeStringList($inRaw),
			'notIn' => $normalizeStringList($notInRaw),
			'equalsField' => is_string($equalsFieldRaw) && trim($equalsFieldRaw) !== '' ? trim($equalsFieldRaw) : null,
			'differentFrom' => is_string($differentFromRaw) && trim($differentFromRaw) !== '' ? trim($differentFromRaw) : null,
			'gtField' => is_string($gtFieldRaw) && trim($gtFieldRaw) !== '' ? trim($gtFieldRaw) : null,
			'gteField' => is_string($gteFieldRaw) && trim($gteFieldRaw) !== '' ? trim($gteFieldRaw) : null,
			'ltField' => is_string($ltFieldRaw) && trim($ltFieldRaw) !== '' ? trim($ltFieldRaw) : null,
			'lteField' => is_string($lteFieldRaw) && trim($lteFieldRaw) !== '' ? trim($lteFieldRaw) : null,
			'minItems' => $minItemsRaw !== null && is_numeric($minItemsRaw) && (int) $minItemsRaw > 0 ? (int) $minItemsRaw : null,
			'maxItems' => $maxItemsRaw !== null && is_numeric($maxItemsRaw) && (int) $maxItemsRaw > 0 ? (int) $maxItemsRaw : null,
			'maxFilesize' => $maxFilesizeRaw !== null && is_numeric($maxFilesizeRaw) && (int) $maxFilesizeRaw > 0 ? (int) $maxFilesizeRaw : null,
			'messages' => $messages,
		];
	}

	/**
	 * Extract normalized `valibot` validation rules from a native ProcessWire `Inputfield` and its serialized control metadata.
	 *
	 * @param array<string, mixed> $control
	 * @return array<string, mixed>
	 */
	public static function extractValidationFromInputfield(Inputfield $inputfield, array $control): array
	{
		$rawRules = self::readInputfieldDataSetting($inputfield, '_rwValidation')
			?? self::readInputfieldDataSetting($inputfield, 'validation')
			?? self::readInputfieldDataSetting($inputfield, 'rules');
		$rulesArr = is_array($rawRules) ? $rawRules : [];

		$mergedRaw = array_merge($control, [
			'required' => $control['required'] ?? false,
			'minLength' => $control['minLength'] ?? null,
			'maxLength' => $control['maxLength'] ?? null,
			'min' => $control['min'] ?? null,
			'max' => $control['max'] ?? null,
			'step' => $control['step'] ?? null,
			'pattern' => $control['pattern'] ?? null,
			'keyPattern' => $inputfield->get('keyPattern') ?? $inputfield->getSetting('keyPattern') ?? ($control['keyPattern'] ?? null),
			'keyPatternMessage' => $inputfield->get('keyPatternMessage') ?? $inputfield->getSetting('keyPatternMessage') ?? ($control['keyPatternMessage'] ?? null),
			'minItems' => $inputfield->get('minItems')
				?? $inputfield->getSetting('minItems')
				?? $inputfield->get('minFiles')
				?? $inputfield->getSetting('minFiles')
				?? ($control['minFiles'] ?? null),
			'maxItems' => $inputfield->get('maxItems') ?? $inputfield->getSetting('maxItems') ?? ($control['maxFiles'] ?? null),
			'maxFilesize' => $control['maxFilesize'] ?? null,
			'differentFrom' => $inputfield->get('differentFrom') ?? null,
			'equalsField' => $inputfield->get('equalsField') ?? $inputfield->get('sameAs') ?? $inputfield->get('matchField') ?? null,
			'gtField' => $inputfield->get('gtField') ?? null,
			'gteField' => $inputfield->get('gteField') ?? $inputfield->get('afterField') ?? null,
			'ltField' => $inputfield->get('ltField') ?? null,
			'lteField' => $inputfield->get('lteField') ?? $inputfield->get('beforeField') ?? null,
			'validateIf' => $inputfield->get('validateIf') ?? null,
			'validation' => $rulesArr,
		]);

		$rawConds = is_array($control['conditions'] ?? null) ? $control['conditions'] : null;
		$conditions = $rawConds !== null
			? [
				'show' => (string) ($rawConds['show'] ?? ''),
				'hide' => (string) ($rawConds['hide'] ?? ''),
				'enable' => (string) ($rawConds['enable'] ?? ''),
				'disable' => (string) ($rawConds['disable'] ?? ''),
				'require' => (string) ($rawConds['require'] ?? ''),
			]
			: self::extractConditionsFromInputfield($inputfield);

		return self::normalizeValidationRules($mergedRaw, $conditions);
	}

	/**
	 * Extract connected field metadata (`slug` or `calculation`) from a declarative field specification.
	 *
	 * @param array<string, mixed> $raw
	 * @param list<array{id: int, name: string, title: string, isDefault: bool, inputName: string, value: string}> $langTabs
	 * @return array<string, mixed>|null
	 */
	public static function extractConnectionFromRaw(array $raw, string $type, mixed $currentVal, array $langTabs = []): ?array
	{
		$connMap = isset($raw['connection']) && is_array($raw['connection']) ? $raw['connection'] : [];
		$connType = strtolower(trim((string) ($connMap['type'] ?? '')));

		$slugSource = trim((string) (
			$connMap['sourceField']
			?? $connMap['from']
			?? $raw['slugFrom']
			?? $raw['from']
			?? $raw['connectedField']
			?? ($type === 'slug' ? 'title' : '')
		));

		if ($connType === 'slug' || $slugSource !== '') {
			$hasInitialVal = $langTabs !== []
				? array_all($langTabs, static fn(array $lt): bool => trim((string) ($lt['value'] ?? '')) !== '')
				: (is_scalar($currentVal) && trim((string) $currentVal) !== '');
			$lockWhenPopulated = array_key_exists('lockWhenPopulated', $connMap)
				? ((bool) $connMap['lockWhenPopulated'] && $hasInitialVal)
				: (array_key_exists('slugLocked', $raw) ? (bool) $raw['slugLocked'] : $hasInitialVal);

			return [
				'type' => 'slug',
				'sourceField' => $slugSource !== '' ? $slugSource : 'title',
				'separator' => (string) ($connMap['separator'] ?? $raw['slugSeparator'] ?? $raw['separator'] ?? '-'),
				'maxLength' => max(1, (int) ($connMap['maxLength'] ?? $raw['maxLength'] ?? $raw['maxlength'] ?? 128)),
				'lockWhenPopulated' => $lockWhenPopulated,
				'lowercase' => array_key_exists('lowercase', $connMap) ? (bool) $connMap['lowercase'] : true,
			];
		}

		$formula = trim((string) ($connMap['formula'] ?? $raw['formula'] ?? ''));
		if ($connType === 'calculation' || $type === 'calculation' || $formula !== '') {
			return [
				'type' => 'calculation',
				'formula' => $formula,
				'precision' => (int) ($connMap['precision'] ?? $raw['precision'] ?? 2),
			];
		}

		return null;
	}

	/**
	 * Extract connected field metadata (`slug` or `calculation`) from a native ProcessWire `Inputfield`.
	 *
	 * @param array<string, mixed> $control
	 * @return array<string, mixed>|null
	 */
	public static function extractConnectionFromInputfield(Inputfield $inputfield, array $control): ?array
	{
		$rawConn = $inputfield->get('_rwConnection') ?? $inputfield->get('connection');
		if (is_array($rawConn) && isset($rawConn['type'])) {
			return $rawConn;
		}

		$slugFrom = trim((string) ($control['slugFrom'] ?? ''));
		if ($slugFrom !== '') {
			return [
				'type' => 'slug',
				'sourceField' => $slugFrom,
				'separator' => (string) ($control['slugSeparator'] ?? '-'),
				'maxLength' => max(1, (int) (($control['maxLength'] ?? 0) > 0 ? $control['maxLength'] : 128)),
				'lockWhenPopulated' => !empty($control['slugLocked']),
				'lowercase' => true,
			];
		}

		$formula = trim((string) ($control['formula'] ?? $inputfield->get('formula') ?? ''));
		if ($formula !== '') {
			return [
				'type' => 'calculation',
				'formula' => $formula,
				'precision' => (int) ($control['precision'] ?? $inputfield->get('precision') ?? 2),
			];
		}

		return null;
	}
}

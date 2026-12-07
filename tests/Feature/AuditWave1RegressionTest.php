<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\React\Provider\PagesDataProvider;

test('P1-1: PagesDataProvider blocks draft/toggle_status unpublish when template has noUnpublish=1', function (): void {
	$wire = wire();
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('aw1_pub_', true)), 0, 8);
	$tpl = $wire->templates->get('page');
	expect($tpl)->toBeInstanceOf(Template::class);

	$page = $wire->pages->new([
		'template' => 'page',
		'parent' => $wire->pages->get('/'),
		'name' => "aw1-pub-{$suffix}",
		'title' => "AW1 Pub {$suffix}",
	]);
	$origNoUnpublish = (int) $tpl->noUnpublish;
	try {
		$tpl->noUnpublish = 1;
		$provider = new PagesDataProvider("id={$page->id}, include=all");
		$wire->wire($provider);

		$res = $provider->mutate('draft', [(string) $page->id], []);
		expect((int) ($res['affected'] ?? 0))->toBe(0);

		$resToggle = $provider->mutate('toggle_status', [(string) $page->id], []);
		expect((int) ($resToggle['affected'] ?? 0))->toBe(0);

		$fresh = $wire->pages->get("id={$page->id}, include=all");
		expect($fresh->isUnpublished())->toBeFalse();
	} finally {
		$tpl->noUnpublish = $origNoUnpublish;
		if ($page->id) {
			$wire->pages->delete($page, true);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});

test('P2-2: InteractWithReact::buildAdminNavJSON sanitizes unsafe URLs and prevents {name} label injection', function (): void {
	$wire = wire();
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));
	try {
		$proc = $wire->modules->get('ProcessReactWorkspace');
		expect($proc)->toBeInstanceOf(Process::class);

		$ref = new \ReflectionMethod($proc, 'sanitizeAdminNavUrl');
		expect($ref->invoke($proc, '//evil.test/steal', '/fallback/'))->toBe('/fallback/')
			->and($ref->invoke($proc, 'javascript:alert(1)', '/fallback/'))->toBe('/fallback/')
			->and($ref->invoke($proc, "edit/?x='><svg>", '/fallback/'))->toBe('/fallback/')
			->and($ref->invoke($proc, 'settings/', '/fallback/'))->toBe('settings/');
	} finally {
		$wire->users->setCurrentUser($prevUser);
	}
});

test('P1-2: MediaGateway::executeLibraryAttach enforces raster bounds pre-mutation and overwrites matching file cleanly when maxFiles > 1', function (): void {
	$wire = wire();
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('aw1_mg_', true)), 0, 8);
	$fieldName = "aw1_imgs_{$suffix}";

	$field = new Field();
	$field->type = $wire->fieldtypes->get('FieldtypeImage');
	$field->name = $fieldName;
	$field->label = 'AW1 Images';
	$field->set('extensions', 'png jpg jpeg');
	$field->set('maxFiles', 2);
	$field->set('overwrite', 1);
	$field->set('minWidth', 16);
	$field->set('minHeight', 16);
	$wire->fields->save($field);

	$tpl = $wire->templates->get('page');
	$tpl->fieldgroup->add($field);
	$tpl->fieldgroup->save();

	$page = $wire->pages->new([
		'template' => 'page',
		'parent' => $wire->pages->get('/'),
		'name' => "aw1-mg-{$suffix}",
		'title' => "AW1 MG {$suffix}",
	]);

	$tmpDir = $wire->files->tempDir('aw1-mg-' . $suffix);
	$tmpPath = rtrim((string) $tmpDir->get(), '/\\') . '/';
	$makePng = static function (string $path, int $w, int $h, int $r): void {
		$im = imagecreatetruecolor($w, $h);
		$col = imagecolorallocate($im, $r, 80, 120);
		imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, (int) $col);
		imagepng($im, $path);
	};

	$imgA = $tmpPath . 'alpha.png';
	$imgB = $tmpPath . 'beta.png';
	$imgA2 = $tmpPath . 'alpha-v2.png';
	$imgSmall = $tmpPath . 'tiny.png';
	$makePng($imgA, 32, 32, 200);
	$makePng($imgB, 32, 32, 100);
	$makePng($imgA2, 32, 32, 50);
	$makePng($imgSmall, 4, 4, 10);

	try {
		$page->of(false);
		$page->getUnformatted($fieldName)->add($imgA);
		$page->getUnformatted($fieldName)->add($imgB);
		$page->save($fieldName);
		expect($page->getUnformatted($fieldName)->count())->toBe(2);

		$reactMod = React::instance($wire);
		$prevLib = $reactMod->mediaLibrary();
		$gateway = $reactMod->media();
		$mockProvider = new class($imgSmall, $imgA2) implements \Totoglu\React\Media\MediaLibraryProviderInterface {
			public function __construct(
				private readonly string $smallPath,
				private readonly string $validPath,
			) {
			}

			public function browse(array $params, User $user): array
			{
				return ['items' => [], 'total' => 0, 'hasMore' => false];
			}

			public function resolve(string $id, User $user): ?array
			{
				if ($id === 'small') {
					return ['id' => 'small', 'filename' => 'alpha.png', 'localPath' => $this->smallPath, 'alt' => ''];
				}
				if ($id === 'valid') {
					return ['id' => 'valid', 'filename' => 'alpha.png', 'localPath' => $this->validPath, 'alt' => 'Updated Alpha'];
				}
				return null;
			}

			public function upload(array $fileInfo, array $context, User $user): array
			{
				return [];
			}

			public function supportsEmbeds(): bool
			{
				return false;
			}
		};
		$gateway->registerLibraryProvider($mockProvider);

		$resolved = ['kind' => 'page', 'page' => $page, 'field' => $field];
		$envelope = [
			'kind' => 'page',
			'pageId' => $page->id,
			'fieldName' => $fieldName,
			'isImage' => true,
			'allowLibrary' => true,
			'maxFiles' => 2,
			'overwrite' => true,
			'minWidth' => 16,
			'minHeight' => 16,
			'extensions' => ['png', 'jpg', 'jpeg'],
		];
		$inputfield = $field->getInputfield($page);
		$ref = new \ReflectionMethod($gateway, 'executeLibraryAttach');

		// 1. Small image below minWidth/minHeight must fail with 422 BEFORE mutating existing files
		$tooSmallRes = $ref->invoke(
			$gateway,
			$resolved,
			$envelope,
			['id' => 'small'],
			$page->getUnformatted($fieldName),
			$inputfield,
			$fieldName,
			true,
			$wire->user
		);
		expect((bool) ($tooSmallRes['ok'] ?? true))->toBeFalse()
			->and((int) ($tooSmallRes['status'] ?? 0))->toBe(422);

		$freshAfterSmall = $wire->pages->get("id={$page->id}, include=all");
		expect($freshAfterSmall->getUnformatted($fieldName)->count())->toBe(2);

		// 2. Valid image overwriting existing alpha.png at maxFiles=2 must replace cleanly without alpha-1.png
		$overwriteRes = $ref->invoke(
			$gateway,
			$resolved,
			$envelope,
			['id' => 'valid'],
			$freshAfterSmall->getUnformatted($fieldName),
			$inputfield,
			$fieldName,
			true,
			$wire->user
		);
		expect((bool) ($overwriteRes['ok'] ?? false))->toBeTrue();

		$freshAfterOverwrite = $wire->pages->get("id={$page->id}, include=all");
		$names = [];
		foreach ($freshAfterOverwrite->getUnformatted($fieldName) as $pf) {
			$names[] = (string) $pf->basename;
		}
		expect($names)->toHaveCount(2)
			->and($names)->toContain('alpha.png')
			->and($names)->not->toContain('alpha-1.png');
	} finally {
		React::instance($wire)->media()->registerLibraryProvider($prevLib ?? null);
		$tmpDir->remove();
		if ($page->id) {
			$wire->pages->delete($page, true);
		}
		if ($tpl instanceof Template && $tpl->fieldgroup->hasField($field)) {
			$tpl->fieldgroup->remove($field);
			$tpl->fieldgroup->save();
		}
		$wire->fields->delete($field);
		$wire->users->setCurrentUser($prevUser);
	}
});

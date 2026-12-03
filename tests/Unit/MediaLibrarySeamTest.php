<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\React;
use ProcessWire\User;
use ProcessWire\Wire;
use Totoglu\React\Media\MediaGateway;
use Totoglu\React\Media\MediaLibraryProviderInterface;
use Totoglu\React\Tiptap\TiptapContentPolicy;
use function ProcessWire\wire;

test('React::deferMediaLibraryRegistration registers lazily and detaches cleanly on forgetDeferredRegistrations', function (): void {
	$react = React::instance();
	$previousProvider = $react->media()->getLibraryProvider();

	$dummyModule = new class () extends Wire {};
	wire($dummyModule);

	$stubProvider = new class () implements MediaLibraryProviderInterface {
		public function browse(array $params, User $user): array
		{
			return [
				'items' => [
					[
						'id' => 'asset-001',
						'kind' => 'image',
						'title' => 'Sample Asset',
						'filename' => 'sample.png',
						'extension' => 'png',
						'url' => '/site/assets/files/sample.png',
						'thumbUrl' => '/site/assets/files/sample.png',
						'width' => 100,
						'height' => 100,
					],
				],
				'total' => 1,
				'hasMore' => false,
			];
		}

		public function resolve(string $id, User $user): ?array
		{
			if ($id !== 'asset-001') {
				return null;
			}

			return [
				'id' => 'asset-001',
				'kind' => 'image',
				'title' => 'Sample Asset',
				'filename' => 'sample.png',
				'extension' => 'png',
				'url' => '/site/assets/files/sample.png',
			];
		}

		public function upload(array $fileInfo, array $context, User $user): array
		{
			return [
				'id' => 'asset-uploaded',
				'filename' => $fileInfo['name'],
			];
		}

		public function supportsEmbeds(): bool
		{
			return true;
		}
	};

	try {
		$react->media()->registerLibraryProvider(null);
		React::deferMediaLibraryRegistration($dummyModule, static function (MediaGateway $gateway) use ($stubProvider): void {
			$gateway->registerLibraryProvider($stubProvider);
		});

		expect($react->mediaLibrary())->toBe($stubProvider)
			->and($react->mediaLibrary()?->supportsEmbeds())->toBeTrue();

		$superuser = wire()->users->get('roles=superuser');
		expect($superuser)->toBeInstanceOf(User::class)
			->and((int) $superuser->id)->toBeGreaterThan(0);

		$tiptap = $react->tiptap();
		$token = $tiptap->sign(['pageId' => 0, 'readOnly' => false], (int) $superuser->id);

		$browseRes = $tiptap->handleAction([
			'action' => 'library_browse',
			'tiptapToken' => $token,
			'q' => 'sample',
		], false, $superuser);

		expect($browseRes['ok'] ?? false)->toBeTrue()
			->and($browseRes['total'] ?? 0)->toBe(1)
			->and($browseRes['items'][0]['id'] ?? '')->toBe('asset-001');

		$resolveRes = $tiptap->handleAction([
			'action' => 'library_resolve',
			'tiptapToken' => $token,
			'id' => 'asset-001',
		], false, $superuser);

		expect($resolveRes['ok'] ?? false)->toBeTrue()
			->and($resolveRes['item']['id'] ?? '')->toBe('asset-001');

		// Verify MediaGateway denies library_browse when allowLibrary is false on the envelope
		$gateway = $react->media();
		$deniedToken = $gateway->sign([
			'kind' => 'page',
			'pageId' => 1,
			'fieldName' => 'images',
			'isImage' => true,
			'allowLibrary' => false,
		], (int) $superuser->id);
		$deniedRes = $gateway->handleAction([
			'action' => 'library_browse',
			'mediaToken' => $deniedToken,
		], false, $superuser);
		expect($deniedRes['ok'] ?? true)->toBeFalse();

		React::forgetDeferredRegistrations($dummyModule);
		$react->media()->registerLibraryProvider(null);
		expect($react->media()->getLibraryProvider())->toBeNull();
	} finally {
		React::forgetDeferredRegistrations($dummyModule);
		$react->media()->registerLibraryProvider($previousProvider);
	}
});

test('TiptapContentPolicy preserves valid data-media-id attributes and strips invalid values', function (): void {
	$html = '<p><img src="/site/assets/files/hero.jpg" alt="Hero" data-media-id="01960a1b-2c3d-7e4f-8a9b-0c1d2e3f4a5b"><img src="/site/assets/files/bad.jpg" alt="Bad" data-media-id="invalid value!!"><a href="/docs" data-media-id="doc_123">Doc</a></p>';
	$sanitized = TiptapContentPolicy::sanitizeHtml($html, [
		'features' => ['purifier'],
		'toggles' => [],
	]);

	expect($sanitized)->toContain('data-media-id="01960a1b-2c3d-7e4f-8a9b-0c1d2e3f4a5b"')
		->and($sanitized)->toContain('data-media-id="doc_123"')
		->and($sanitized)->not->toContain('invalid value');
});

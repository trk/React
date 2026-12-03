<?php

declare(strict_types=1);

namespace Totoglu\React\Media;

use ProcessWire\User;

/**
 * Domain-agnostic extension seam allowing an upper-layer asset library module
 * to expose browse, resolve, and upload capabilities to `TiptapMediaLinkGateway`,
 * `InputfieldReactImage`, and `InputfieldReactFile` without coupling `React` to
 * any specific asset library implementation.
 */
interface MediaLibraryProviderInterface
{
	/**
	 * Browse accessible public library items with optional search/filter/pagination parameters.
	 *
	 * @param array<string, mixed> $params Supported keys: `q`, `kind`, `folder`, `page`, `limit`, `extensions`
	 * @return array{
	 *   items: list<array<string, mixed>>,
	 *   folders?: list<array<string, mixed>>,
	 *   total: int,
	 *   hasMore: bool
	 * }
	 */
	public function browse(array $params, User $user): array;

	/**
	 * Resolve a single accessible library item descriptor by its stable identifier.
	 *
	 * @return array<string, mixed>|null
	 */
	public function resolve(string $id, User $user): ?array;

	/**
	 * Ingest a validated uploaded file into the asset library and return the serialized item descriptor.
	 *
	 * @param array{path: string, name: string, mimeType?: string, size?: int} $fileInfo
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public function upload(array $fileInfo, array $context, User $user): array;

	/**
	 * Whether this provider supports external media embeds (e.g. video URLs).
	 */
	public function supportsEmbeds(): bool;
}

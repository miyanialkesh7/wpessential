<?php
/**
 * Definition repository that stores definitions through a table gateway.
 *
 * @package WPEssential\Core
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal and never echoed raw: they reach admins as JSON validation issues (shown with textContent) or through escaped notices.

namespace WPEssential\Platform\Definitions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use JsonException;
use RuntimeException;
use WPEssential\Contracts\DefinitionCreateOnlyRepositoryInterface;
use WPEssential\Contracts\DefinitionDeletableRepositoryInterface;
use WPEssential\Contracts\DefinitionDeletableTableGatewayInterface;
use WPEssential\Contracts\DefinitionTableGatewayInterface;

/**
 * Saves and reads definitions as rows, checking revisions so concurrent writes cannot overwrite each other.
 */
final class PersistentDefinitionRepository implements DefinitionCreateOnlyRepositoryInterface, DefinitionDeletableRepositoryInterface {

	/**
	 * Creates the repository.
	 *
	 * @param DefinitionTableGatewayInterface $gateway Table gateway.
	 * @param DefinitionRowCodec              $codec   Converts definitions to and from rows.
	 */
	public function __construct(
		private readonly DefinitionTableGatewayInterface $gateway,
		private readonly DefinitionRowCodec $codec = new DefinitionRowCodec(),
	) {
	}

	/**
	 * Atomic create-only: delegate directly to the transactional gateway INSERT and its physical (scope,id) / (scope,type,slug) unique keys. Never read then save, upsert or convert an insertion conflict to update.
	 *
	 * @param Definition $definition The definition, at revision 1.
	 * @return void
	 * @throws RuntimeException When the revision is not 1.
	 */
	public function create( Definition $definition ): void {
		if ( $definition->revision !== 1 ) {
			throw new RuntimeException( 'Created persisted definitions must begin at revision 1.' );
		}

		$row = $this->codec->encode( $definition );
		$this->gateway->insert( $row, $definition->dependencies );
	}

	/**
	 * Saves a definition: inserts a new one at revision 1, or updates an existing one if its revision advances and nobody else changed it meanwhile.
	 *
	 * @param Definition $definition The definition.
	 * @return void
	 * @throws RuntimeException When a new definition is not at revision 1, the revision does not advance, or the stored revision changed concurrently.
	 */
	public function save( Definition $definition ): void {
		$row         = $this->codec->encode( $definition );
		$existingRow = $this->gateway->find( $definition->id );

		if ( $existingRow === null ) {
			if ( $definition->revision !== 1 ) {
				throw new RuntimeException( 'New persisted definitions must begin at revision 1.' );
			}
			$this->gateway->insert( $row, $definition->dependencies );
			return;
		}

		$existing = $this->decodeGatewayRow( $existingRow );
		if ( $definition->revision <= $existing->revision ) {
			throw new RuntimeException( 'Definition revision must advance monotonically.' );
		}

		if ( ! $this->gateway->updateIfCurrentRevision(
			$definition->id,
			$existing->revision,
			$row,
			$definition->dependencies,
		) ) {
			throw new RuntimeException( 'Definition write conflict: persisted revision changed concurrently.' );
		}
	}

	/**
	 * Deletes a definition if it is still at the revision the caller saw.
	 *
	 * @param string $id               Definition ID.
	 * @param int    $expectedRevision Revision the caller read.
	 * @return bool False when the definition is gone or its revision moved on.
	 * @throws RuntimeException When the table gateway does not support deleting.
	 */
	public function deleteIfCurrentRevision( string $id, int $expectedRevision ): bool {
		if ( ! $this->gateway instanceof DefinitionDeletableTableGatewayInterface ) {
			throw new RuntimeException( 'This definition store does not support deleting definitions.' );
		}

		return $this->gateway->deleteIfCurrentRevision( $id, $expectedRevision );
	}

	/**
	 * Finds a definition by ID.
	 *
	 * @param string $id Definition ID.
	 * @return Definition|null The definition, or null when unknown.
	 */
	public function get( string $id ): ?Definition {
		$row = $this->gateway->find( $id );
		return $row === null ? null : $this->decodeGatewayRow( $row );
	}

	/**
	 * Lists the definitions of one type.
	 *
	 * @param string $type Definition type.
	 * @return list<Definition> The definitions.
	 */
	public function byType( string $type ): array {
		return array_map( $this->decodeGatewayRow( ... ), $this->gateway->findByType( $type ) );
	}

	/**
	 * Lists the definitions that depend on another one.
	 *
	 * @param string $id ID of the definition others depend on.
	 * @return list<Definition> The dependents.
	 */
	public function dependentsOf( string $id ): array {
		return array_map( $this->decodeGatewayRow( ... ), $this->gateway->findDependents( $id ) );
	}

	/**
	 * Decodes a gateway row into a definition, reading its dependencies from _dependencies_json.
	 *
	 * @param array<string, scalar|null> $row Gateway row.
	 * @return Definition The definition.
	 * @throws RuntimeException When the dependency data is invalid.
	 */
	private function decodeGatewayRow( array $row ): Definition {
		$dependenciesJson = $row['_dependencies_json'] ?? '[]';
		unset( $row['_dependencies_json'] );

		if ( ! is_string( $dependenciesJson ) ) {
			throw new RuntimeException( 'Persisted definition dependency projection is invalid.' );
		}

		try {
			$dependencies = json_decode( $dependenciesJson, true, flags: JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			throw new RuntimeException( 'Persisted definition dependency projection is invalid.', 0, $exception );
		}

		if ( ! is_array( $dependencies ) || array_filter( $dependencies, static fn ( $item ): bool => ! is_string( $item ) ) !== [] ) {
			throw new RuntimeException( 'Persisted definition dependencies must be a list of UUID strings.' );
		}

		return $this->codec->decode( $row, array_values( $dependencies ) );
	}
}

<?php
/**
 * In-memory definition table gateway.
 *
 * @package WPEssential\Core
 */

declare(strict_types=1);

namespace WPEssential\Platform\Definitions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RuntimeException;
use WPEssential\Contracts\DefinitionDeletableTableGatewayInterface;

/**
 * Keeps definition rows and dependency edges in memory, mirroring the unique type and slug key of the real table.
 */
final class InMemoryDefinitionTableGateway implements DefinitionDeletableTableGatewayInterface {

	/**
	 * Rows by definition ID.
	 *
	 * @var array<string, array<string, scalar|null>>
	 */
	private array $rows = [];

	/**
	 * Dependency IDs by definition ID.
	 *
	 * @var array<string, list<string>>
	 */
	private array $dependencies = [];

	/**
	 * Finds a definition row by ID, with its dependencies as JSON in _dependencies_json.
	 *
	 * @param string $id Definition ID.
	 * @return array<string, scalar|null>|null The row, or null when unknown.
	 */
	public function find( string $id ): ?array {
		$row = $this->rows[ $id ] ?? null;
		if ( $row === null ) {
			return null;
		}
		$row['_dependencies_json'] = json_encode( $this->dependencies[ $id ] ?? [], JSON_THROW_ON_ERROR );
		return $row;
	}

	/**
	 * Inserts a definition row and its dependency edges.
	 *
	 * @param array<string, scalar|null> $row          Row to insert.
	 * @param list<string>               $dependencies IDs the definition depends on.
	 * @return void
	 * @throws RuntimeException When the ID already exists or is invalid, or the type and slug already exist.
	 */
	public function insert( array $row, array $dependencies ): void {
		$id = (string) ( $row['id'] ?? '' );
		if ( $id === '' || isset( $this->rows[ $id ] ) ) {
			throw new RuntimeException( 'Definition row already exists or has invalid id.' );
		}

		// Mirror the physical scope_type_slug UNIQUE KEY enforced in MySQL.
		// This disposable gateway instance represents one scoped table view.
		foreach ( $this->rows as $existing ) {
			if (
				( $existing['type'] ?? null ) === ( $row['type'] ?? null )
				&& ( $existing['slug'] ?? null ) === ( $row['slug'] ?? null )
			) {
				throw new RuntimeException( 'Definition type and slug already exist.' );
			}
		}

		$this->rows[ $id ]         = $row;
		$this->dependencies[ $id ] = array_values( $dependencies );
	}

	/**
	 * Updates a definition row only if it is still at the revision the caller saw.
	 *
	 * @param string                     $id               Definition ID.
	 * @param int                        $expectedRevision Revision the caller read.
	 * @param array<string, scalar|null> $row              New row.
	 * @param list<string>               $dependencies     IDs the definition depends on.
	 * @return bool True when the row was updated.
	 */
	public function updateIfCurrentRevision( string $id, int $expectedRevision, array $row, array $dependencies ): bool {
		$current = $this->rows[ $id ] ?? null;
		if ( $current === null || (int) ( $current['revision'] ?? 0 ) !== $expectedRevision ) {
			return false;
		}
		$this->rows[ $id ]         = $row;
		$this->dependencies[ $id ] = array_values( $dependencies );
		return true;
	}

	/**
	 * Removes the row and its dependency edges when the revision still matches.
	 *
	 * @param string $id               Definition ID.
	 * @param int    $expectedRevision Revision the caller read.
	 * @return bool True when the row was removed.
	 */
	public function deleteIfCurrentRevision( string $id, int $expectedRevision ): bool {
		$current = $this->rows[ $id ] ?? null;
		if ( $current === null || (int) ( $current['revision'] ?? 0 ) !== $expectedRevision ) {
			return false;
		}
		unset( $this->rows[ $id ], $this->dependencies[ $id ] );
		return true;
	}

	/**
	 * Lists the rows of one definition type.
	 *
	 * @param string $type Definition type.
	 * @return list<array<string, scalar|null>> The rows.
	 */
	public function findByType( string $type ): array {
		$rows = [];
		foreach ( $this->rows as $id => $row ) {
			if ( ( $row['type'] ?? null ) === $type ) {
				$row['_dependencies_json'] = json_encode( $this->dependencies[ $id ] ?? [], JSON_THROW_ON_ERROR );
				$rows[]                    = $row;
			}
		}
		return $rows;
	}

	/**
	 * Lists the rows that depend on a definition.
	 *
	 * @param string $id ID of the definition others depend on.
	 * @return list<array<string, scalar|null>> The rows.
	 */
	public function findDependents( string $id ): array {
		$rows = [];
		foreach ( $this->rows as $definitionId => $row ) {
			if ( in_array( $id, $this->dependencies[ $definitionId ] ?? [], true ) ) {
				$row['_dependencies_json'] = json_encode( $this->dependencies[ $definitionId ] ?? [], JSON_THROW_ON_ERROR );
				$rows[]                    = $row;
			}
		}
		return $rows;
	}
}

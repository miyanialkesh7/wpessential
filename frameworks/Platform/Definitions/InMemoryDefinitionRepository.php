<?php
/**
 * In-memory definition repository.
 *
 * @package WPEssential\Core
 */

declare(strict_types=1);

namespace WPEssential\Platform\Definitions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use RuntimeException;
use WPEssential\Contracts\DefinitionCreateOnlyRepositoryInterface;
use WPEssential\Contracts\DefinitionDeletableRepositoryInterface;

/**
 * Keeps definitions in memory, for tests and development. It supports create-only and revision-checked delete.
 */
final class InMemoryDefinitionRepository implements DefinitionCreateOnlyRepositoryInterface, DefinitionDeletableRepositoryInterface {

	/**
	 * Definitions by ID.
	 *
	 * @var array<string, Definition>
	 */
	private array $definitions = [];

	/**
	 * Inserts a definition. It never updates an existing one, and there is no check-then-save path.
	 *
	 * @param Definition $definition The definition, at revision 1.
	 * @return void
	 * @throws RuntimeException When the revision is not 1, the checksum does not match, or the ID or type and slug already exist.
	 */
	public function create( Definition $definition ): void {
		if ( $definition->revision !== 1 ) {
			throw new RuntimeException( 'Created definitions must start at revision 1.' );
		}
		if (
			$definition->checksum !== null
			&& ! hash_equals( $definition->checksum, $definition->computedChecksum() )
		) {
			throw new RuntimeException( 'Definition checksum does not match canonical payload.' );
		}
		if ( isset( $this->definitions[ $definition->id ] ) ) {
			throw new RuntimeException( 'Definition already exists; create-only cannot overwrite.' );
		}

		foreach ( $this->definitions as $existing ) {
			if ( $existing->type === $definition->type && $existing->slug === $definition->slug ) {
				throw new RuntimeException( 'Definition type and slug already exist; create-only cannot overwrite.' );
			}
		}

		$this->definitions[ $definition->id ] = $definition;
	}

	/**
	 * Saves a definition. The revision must be higher than the stored one.
	 *
	 * @param Definition $definition The definition.
	 * @return void
	 * @throws RuntimeException When the revision does not advance or the checksum does not match.
	 */
	public function save( Definition $definition ): void {
		$existing = $this->definitions[ $definition->id ] ?? null;
		if ( $existing instanceof Definition && $definition->revision <= $existing->revision ) {
			throw new RuntimeException( 'Definition revision must advance monotonically.' );
		}
		if ( $definition->checksum !== null && ! hash_equals( $definition->checksum, $definition->computedChecksum() ) ) {
			throw new RuntimeException( 'Definition checksum does not match canonical payload.' );
		}
		$this->definitions[ $definition->id ] = $definition;
	}

	/**
	 * Deletes a definition if it is still at the revision the caller saw.
	 *
	 * @param string $id               Definition ID.
	 * @param int    $expectedRevision Revision the caller read.
	 * @return bool False when the definition is gone or its revision moved on.
	 */
	public function deleteIfCurrentRevision( string $id, int $expectedRevision ): bool {
		$existing = $this->definitions[ $id ] ?? null;
		if ( ! $existing instanceof Definition || $existing->revision !== $expectedRevision ) {
			return false;
		}
		unset( $this->definitions[ $id ] );
		return true;
	}

	/**
	 * Finds a definition by ID.
	 *
	 * @param string $id Definition ID.
	 * @return Definition|null The definition, or null when unknown.
	 */
	public function get( string $id ): ?Definition {
		return $this->definitions[ $id ] ?? null;
	}

	/**
	 * Lists the definitions of one type.
	 *
	 * @param string $type Definition type.
	 * @return list<Definition> The definitions.
	 */
	public function byType( string $type ): array {
		return array_values(
			array_filter(
				$this->definitions,
				static fn ( Definition $definition ): bool => $definition->type === $type,
			)
		);
	}

	/**
	 * Lists the definitions that depend on another one.
	 *
	 * @param string $id ID of the definition others depend on.
	 * @return list<Definition> The dependents.
	 */
	public function dependentsOf( string $id ): array {
		return array_values(
			array_filter(
				$this->definitions,
				static fn ( Definition $definition ): bool => in_array( $id, $definition->dependencies, true ),
			)
		);
	}
}

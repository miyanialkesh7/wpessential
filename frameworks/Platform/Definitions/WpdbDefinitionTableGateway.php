<?php
/**
 * Definition table gateway for the WordPress database.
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
use Throwable;
use WPEssential\Contracts\DefinitionDeletableTableGatewayInterface;
use WPEssential\Platform\Database\DatabaseAdapterInterface;

/**
 * Reads and writes definition rows and dependency edges with prepared queries, always within one scope. Writes run in transactions.
 */
final class WpdbDefinitionTableGateway implements DefinitionDeletableTableGatewayInterface {

	/**
	 * Definition table names.
	 *
	 * @var DefinitionTableNames
	 */
	private readonly DefinitionTableNames $tables;

	/**
	 * Creates the gateway.
	 *
	 * @param DatabaseAdapterInterface $database Database adapter.
	 * @param DefinitionScope          $scope    Network and site the gateway works in.
	 */
	public function __construct(
		private readonly DatabaseAdapterInterface $database,
		private readonly DefinitionScope $scope,
	) {
		$this->tables = new DefinitionTableNames( $database );
	}

	/**
	 * Finds a definition row by ID, with its dependencies as JSON in _dependencies_json.
	 *
	 * @param string $id Definition ID.
	 * @return array<string, scalar|null>|null The row, or null when unknown.
	 */
	public function find( string $id ): ?array {
		$row = $this->database->getRow(
			$this->database->prepare(
				"SELECT id, slug, type, schema_version, owner_surface_id, status, payload_json, revision, checksum FROM `{$this->tables->definitions}` WHERE network_id = %d AND site_id = %d AND id = %s",
				$this->scope->networkId,
				$this->scope->databaseSiteId(),
				$id,
			)
		);

		return $row === null ? null : $this->withDependencies( $row );
	}

	/**
	 * Inserts a definition row and its dependency edges in one transaction.
	 *
	 * @param array<string, scalar|null> $row          Row to insert.
	 * @param list<string>               $dependencies IDs the definition depends on.
	 * @return void
	 * @throws RuntimeException When the transaction fails; it is rolled back first.
	 */
	public function insert( array $row, array $dependencies ): void {
		$this->database->beginTransaction();
		try {
			$now = gmdate( 'Y-m-d H:i:s' );
			$this->database->insert(
				$this->tables->definitions,
				[
					'network_id'       => $this->scope->networkId,
					'site_id'          => $this->scope->databaseSiteId(),
					'id'               => (string) ( $row['id'] ?? '' ),
					'slug'             => (string) ( $row['slug'] ?? '' ),
					'type'             => (string) ( $row['type'] ?? '' ),
					'schema_version'   => (int) ( $row['schema_version'] ?? 0 ),
					'owner_surface_id' => (int) ( $row['owner_surface_id'] ?? 0 ),
					'status'           => (string) ( $row['status'] ?? '' ),
					'payload_json'     => (string) ( $row['payload_json'] ?? '' ),
					'revision'         => (int) ( $row['revision'] ?? 0 ),
					'checksum'         => (string) ( $row['checksum'] ?? '' ),
					'created_at'       => $now,
					'updated_at'       => $now,
				],
				[ '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s' ]
			);

			$this->replaceDependencies( (string) ( $row['id'] ?? '' ), $dependencies );
			$this->database->commit();
		} catch ( Throwable $exception ) {
			$this->safeRollback();
			throw new RuntimeException( 'Definition insert transaction failed.', 0, $exception );
		}
	}

	/**
	 * Updates a definition row and its dependency edges in one transaction, only if the stored revision is still the one the caller saw.
	 *
	 * @param string                     $id               Definition ID.
	 * @param int                        $expectedRevision Revision the caller read.
	 * @param array<string, scalar|null> $row              New row.
	 * @param list<string>               $dependencies     IDs the definition depends on.
	 * @return bool True when the row was updated, false when the revision had moved on.
	 * @throws RuntimeException When the transaction fails; it is rolled back first.
	 */
	public function updateIfCurrentRevision( string $id, int $expectedRevision, array $row, array $dependencies ): bool {
		$this->database->beginTransaction();
		try {
			$affected = $this->database->query(
				$this->database->prepare(
					"UPDATE `{$this->tables->definitions}` SET slug = %s, type = %s, schema_version = %d, owner_surface_id = %d, status = %s, payload_json = %s, revision = %d, checksum = %s, updated_at = UTC_TIMESTAMP(6) WHERE network_id = %d AND site_id = %d AND id = %s AND revision = %d",
					(string) ( $row['slug'] ?? '' ),
					(string) ( $row['type'] ?? '' ),
					(int) ( $row['schema_version'] ?? 0 ),
					(int) ( $row['owner_surface_id'] ?? 0 ),
					(string) ( $row['status'] ?? '' ),
					(string) ( $row['payload_json'] ?? '' ),
					(int) ( $row['revision'] ?? 0 ),
					(string) ( $row['checksum'] ?? '' ),
					$this->scope->networkId,
					$this->scope->databaseSiteId(),
					$id,
					$expectedRevision,
				)
			);

			if ( $affected !== 1 ) {
				$this->database->rollBack();
				return false;
			}

			$this->replaceDependencies( $id, $dependencies );
			$this->database->commit();
			return true;
		} catch ( Throwable $exception ) {
			$this->safeRollback();
			throw new RuntimeException( 'Definition update transaction failed.', 0, $exception );
		}
	}

	/**
	 * Removes a definition row and its dependency edges in one transaction, only if the stored revision is still the one the caller saw.
	 *
	 * @param string $id               Definition ID.
	 * @param int    $expectedRevision Revision the caller read.
	 * @return bool True when the row was removed, false when the revision had moved on.
	 * @throws RuntimeException When the transaction fails; it is rolled back first.
	 */
	public function deleteIfCurrentRevision( string $id, int $expectedRevision ): bool {
		$this->database->beginTransaction();
		try {
			$affected = $this->database->query(
				$this->database->prepare(
					"DELETE FROM `{$this->tables->definitions}` WHERE network_id = %d AND site_id = %d AND id = %s AND revision = %d",
					$this->scope->networkId,
					$this->scope->databaseSiteId(),
					$id,
					$expectedRevision,
				)
			);
			if ( $affected !== 1 ) {
				$this->database->rollBack();
				return false;
			}
			$this->replaceDependencies( $id, [] );
			$this->database->commit();
			return true;
		} catch ( Throwable $exception ) {
			$this->safeRollback();
			throw new RuntimeException( 'Definition delete transaction failed.', 0, $exception );
		}
	}

	/**
	 * Lists the rows of one definition type.
	 *
	 * @param string $type Definition type.
	 * @return list<array<string, scalar|null>> The rows.
	 */
	public function findByType( string $type ): array {
		$rows = $this->database->getResults(
			$this->database->prepare(
				"SELECT id, slug, type, schema_version, owner_surface_id, status, payload_json, revision, checksum FROM `{$this->tables->definitions}` WHERE network_id = %d AND site_id = %d AND type = %s ORDER BY slug ASC, id ASC",
				$this->scope->networkId,
				$this->scope->databaseSiteId(),
				$type,
			)
		);

		return array_map( $this->withDependencies( ... ), $rows );
	}

	/**
	 * Lists the rows that depend on a definition.
	 *
	 * @param string $id ID of the definition others depend on.
	 * @return list<array<string, scalar|null>> The rows.
	 */
	public function findDependents( string $id ): array {
		$rows = $this->database->getResults(
			$this->database->prepare(
				"SELECT d.id, d.slug, d.type, d.schema_version, d.owner_surface_id, d.status, d.payload_json, d.revision, d.checksum FROM `{$this->tables->definitions}` d INNER JOIN `{$this->tables->dependencies}` x ON x.network_id = d.network_id AND x.site_id = d.site_id AND x.definition_id = d.id WHERE d.network_id = %d AND d.site_id = %d AND x.dependency_id = %s ORDER BY d.type ASC, d.slug ASC, d.id ASC",
				$this->scope->networkId,
				$this->scope->databaseSiteId(),
				$id,
			)
		);

		return array_map( $this->withDependencies( ... ), $rows );
	}

	/**
	 * Adds the definition's dependency IDs to a row as JSON in _dependencies_json.
	 *
	 * @param array<string, mixed> $row Definition row.
	 * @return array<string, scalar|null> The row with its dependencies.
	 * @throws RuntimeException When the dependencies cannot be encoded.
	 */
	private function withDependencies( array $row ): array {
		$id             = (string) ( $row['id'] ?? '' );
		$dependencyRows = $this->database->getResults(
			$this->database->prepare(
				"SELECT dependency_id FROM `{$this->tables->dependencies}` WHERE network_id = %d AND site_id = %d AND definition_id = %s ORDER BY dependency_id ASC",
				$this->scope->networkId,
				$this->scope->databaseSiteId(),
				$id,
			)
		);
		$dependencies   = array_map( static fn ( array $dependency ): string => (string) ( $dependency['dependency_id'] ?? '' ), $dependencyRows );

		try {
			$row['_dependencies_json'] = json_encode( $dependencies, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		} catch ( JsonException $exception ) {
			throw new RuntimeException( 'Unable to encode persisted definition dependency projection.', 0, $exception );
		}

		/**
		 * The row now carries its dependency projection.
		 *
		 * @var array<string, scalar|null> $row
		 */
		return $row;
	}

	/**
	 * Replaces the dependency edges of a definition.
	 *
	 * @param string       $definitionId Definition ID.
	 * @param list<string> $dependencies IDs the definition depends on.
	 * @return void
	 */
	private function replaceDependencies( string $definitionId, array $dependencies ): void {
		$this->database->query(
			$this->database->prepare(
				"DELETE FROM `{$this->tables->dependencies}` WHERE network_id = %d AND site_id = %d AND definition_id = %s",
				$this->scope->networkId,
				$this->scope->databaseSiteId(),
				$definitionId,
			)
		);

		foreach ( $dependencies as $dependencyId ) {
			$this->database->insert(
				$this->tables->dependencies,
				[
					'network_id'    => $this->scope->networkId,
					'site_id'       => $this->scope->databaseSiteId(),
					'definition_id' => $definitionId,
					'dependency_id' => $dependencyId,
					'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				],
				[ '%d', '%d', '%s', '%s', '%s' ]
			);
		}
	}

	/**
	 * Rolls back the transaction without hiding the original error.
	 *
	 * @return void
	 */
	private function safeRollback(): void {
		try {
			$this->database->rollBack();
		} catch ( Throwable ) {
			// Rollback failure must not mask the original exception.
		}
	}
}

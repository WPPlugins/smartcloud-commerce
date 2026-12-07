<?php

namespace SmartCloud\WPSuite\Hub;

/** Admin MCP operation policy shared by the Hub and its WordPress providers. */
final class McpAdminPermissions {
	public const ROLES  = array( 'reader', 'contributor', 'publisher', 'site-builder' );
	public const RESOURCE_SCOPE_NAMES = array( 'read', 'draft', 'propose', 'publish.request', 'site.build' );
	public const UNKNOWN_CLIENT_POLICIES = array( 'deny', 'reader', 'human-role' );
	// Operation grants reuse the deployed OAuth scopes as an independent boundary.
	public const PERMISSIONS = array(
		'content.read' => 'read', 'content.draft' => 'draft', 'content.propose' => 'propose', 'content.publish' => 'publish.request',
		'composer.config.read' => 'site.build', 'composer.config.write' => 'site.build',
		'flow.read' => 'read', 'flow.write' => 'site.build', 'flow.execution.read' => 'site.build',
		'ai-kit.knowledge.read' => 'site.build', 'ai-kit.knowledge.write' => 'site.build', 'ai-kit.knowledge.sync' => 'site.build',
		'ai-kit.knowledge.test' => 'site.build',
		'ai-kit.prompts.read' => 'site.build', 'ai-kit.prompts.write' => 'site.build',
		'ai-kit.presentation.read' => 'site.build',
		'static-publisher.read' => 'read', 'static-publisher.write' => 'site.build', 'static-publisher.publish' => 'site.build',
		'gatey.read' => 'site.build', 'gatey.write' => 'site.build',
		'commerce.read' => 'site.build',
		'consent.read' => 'site.build', 'content-relations.read' => 'site.build',
		'host.read' => 'site.build', 'host.restart' => 'site.build', 'plugins.install' => 'site.build', 'theme.install' => 'site.build',
		'theme.export' => 'site.build', 'theme.candidate' => 'site.build', 'theme.apply' => 'site.build',
	);

	public static function role_permissions( string $role, array $profiles = array() ): array {
		if ( isset( $profiles[ $role ] ) ) { return $profiles[ $role ]['permissions']; }
		if ( ! in_array( $role, self::ROLES, true ) ) { return array(); }
		$grants = array( 'content.read', 'flow.read', 'static-publisher.read' );
		if ( 'reader' !== $role ) { array_push( $grants, 'content.draft', 'content.propose' ); }
		if ( in_array( $role, array( 'publisher', 'site-builder' ), true ) ) { array_push( $grants, 'content.publish', 'static-publisher.publish' ); }
		if ( 'site-builder' === $role ) {
			$grants = array_merge( $grants, array_keys( array_filter( self::PERMISSIONS, static fn( string $scope, string $permission ): bool => 'site.build' === $scope && 'theme.apply' !== $permission, ARRAY_FILTER_USE_BOTH ) ) );
		}
		return array_values( array_unique( $grants ) );
	}

	public static function canonical_scope( string $scope, string $resource, bool $allow_legacy_alias ): ?string {
		foreach ( self::RESOURCE_SCOPE_NAMES as $name ) {
			$canonical = 'composer.' . $name;
			if ( $scope === $canonical || ( '' !== $resource && $scope === $resource . '/' . $name )
				|| ( $allow_legacy_alias && $scope === 'composer/' . $name ) ) {
				return $canonical;
			}
		}
		return null;
	}

	/**
	 * Built-in roles use the role-based evaluator (null). An explicitly empty
	 * grant list denies every operation and must survive the relay round trip.
	 * Roles and profiles come from normalized site settings, scopes from the guard.
	 */
	public static function operation_grants( array $mapped_roles, array $profiles, ?string $client_ceiling, array $scopes ): ?array {
		if ( ! array_intersect( $mapped_roles, array_keys( $profiles ) ) && ! isset( $profiles[ $client_ceiling ] ) ) {
			return null;
		}

		$assigned = array();
		foreach ( $mapped_roles as $role ) {
			$assigned = array_merge( $assigned, self::role_permissions( $role, $profiles ) );
		}
		if ( null !== $client_ceiling ) {
			$assigned = array_intersect( $assigned, self::role_permissions( $client_ceiling, $profiles ) );
		}
		return array_values( array_filter(
			array_unique( $assigned ),
			static fn( string $operation ): bool => isset( self::PERMISSIONS[ $operation ] )
				&& in_array( 'composer.' . self::PERMISSIONS[ $operation ], $scopes, true )
		) );
	}
}

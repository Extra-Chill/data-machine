<?php
/**
 * Validation and defaults for per-agent conversation response policies.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

final class WP_Agent_Response_Policy {
	public const MEMBER_PATTERN = '^(agent:[a-z0-9_-]{1,185}|user:[1-9][0-9]{0,19})$';
	private const WHO_PATTERN   = '^(owner|role:[a-z0-9_-]+|agent:[a-z0-9_-]{1,185}|user:[1-9][0-9]{0,19})$';
	private const VALUES        = array(
		'respond'  => array( 'always', 'mention', 'never' ),
		'start'    => array( 'message', 'mention', 'command' ),
		'continue' => array( 'eligible', 'starter', 'participants', 'mention', 'addressed', 'judge' ),
		'join'     => array( 'mention', 'message', 'never' ),
		'other'    => array( 'context', 'ignore' ),
		'agents'   => array( 'mention', 'message', 'never' ),
	);

	/** Longest text telling an agent which messages to answer. */
	public const CRITERIA_MAX_LENGTH = 1000;

	public static function is_member( string $member ): bool {
		return 1 === preg_match( '/' . self::MEMBER_PATTERN . '/D', $member );
	}

	/**
	 * @param mixed $policy A sparse policy object decoded as an array.
	 * @phpstan-assert-if-true array<string,mixed> $policy
	 */
	public static function is_valid( mixed $policy ): bool {
		if ( ! is_array( $policy ) ) {
			return false;
		}
		foreach ( $policy as $field => $value ) {
			if ( 'who' === $field ) {
				if ( 'everyone' === $value ) {
					continue;
				}
				if ( ! is_array( $value ) || array() === $value || ! array_is_list( $value ) ) {
					return false;
				}
				foreach ( $value as $entry ) {
					if ( ! is_string( $entry ) || 1 !== preg_match( '/' . self::WHO_PATTERN . '/D', $entry ) ) {
						return false;
					}
				}
			} elseif ( 'criteria' === $field ) {
				if ( ! is_string( $value ) || mb_strlen( $value ) > self::CRITERIA_MAX_LENGTH ) {
					return false;
				}
			} elseif ( ! isset( self::VALUES[ $field ] ) || ! in_array( $value, self::VALUES[ $field ], true ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return array<string,mixed> Ability schema for the flat policy object. */
	public static function schema(): array {
		$properties = array();
		foreach ( self::VALUES as $field => $values ) {
			$properties[ $field ] = array(
				'type' => 'string',
				'enum' => $values,
			);
		}
		$properties['who']      = array(
			'oneOf' => array(
				array(
					'type' => 'string',
					'enum' => array( 'everyone' ),
				),
				array(
					'type'     => 'array',
					'minItems' => 1,
					'items'    => array(
						'type'    => 'string',
						'pattern' => self::WHO_PATTERN,
					),
				),
			),
		);
		$properties['criteria'] = array(
			'type'        => 'string',
			'maxLength'   => self::CRITERIA_MAX_LENGTH,
			'description' => 'Which messages the agent should answer, in plain words. Applies when it judges whether to answer.',
		);
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}

	/**
	 * Fill unset fields after resolving all overrides. The default start depends on respond,
	 * and an agent with criteria judges by them unless told otherwise.
	 *
	 * @param array<string,mixed> $policy Resolved policy fields.
	 * @return array<string,mixed>
	 */
	public static function with_defaults( array $policy ): array {
		return $policy + array(
			'respond'  => 'mention',
			'who'      => 'everyone',
			'start'    => 'always' === ( $policy['respond'] ?? 'mention' ) ? 'message' : 'mention',
			'continue' => '' === ( $policy['criteria'] ?? '' ) ? 'eligible' : 'judge',
			'join'     => 'mention',
			'other'    => 'ignore',
			'agents'   => 'mention',
		);
	}
}

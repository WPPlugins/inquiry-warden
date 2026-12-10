<?php
namespace InquiryWarden\Alerts;

use InquiryWarden\Alerts\Channels\Registry;
use InquiryWarden\Database\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 44: alert routing rules. No rules = every alert goes to every channel (default).
 * With at least one rule, only enabled matching rules decide.
 */
final class Rules {

	public const OPTION = 'inqw_alert_rules';
	public const MAX    = 20;
	public const KINDS  = array( 'test_failure', 'email_missing', 'email_failing', 'email_handoff', 'volume_drop', 'slow_down', 'flapping', 'tests_stale', 'webhook_failing' );
	private const RANK  = array(
		'info' => 1,
		'warning' => 2,
		'critical' => 3,
	);

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		return array_values( array_filter( (array) get_option( self::OPTION, array() ), 'is_array' ) );
	}

	/** @return array<int,string> every channel key that exists right now ("email" and "ch_<id>") */
	public static function all_channel_keys(): array {
		$keys = array( 'email' );
		foreach ( Registry::enabled() as $c ) {
			$keys[] = 'ch_' . $c['id'];
		}
		return $keys;
	}

	/**
	 * Channels that should receive this alert now, with the rules that asked for them.
	 *
	 * @param array<string,mixed> $alert presented alert.
	 * @return array<string,array<int,string>> channel key => rule ids ("default" when no rules exist)
	 */
	public static function plan( array $alert ): array {
		$rules = self::all();
		$all   = self::all_channel_keys();
		if ( ! $rules ) {
			return array_fill_keys( $all, array( 'default' ) );
		}
		$plan = array();
		foreach ( $rules as $r ) {
			if ( empty( $r['enabled'] ) || ! self::matches( $r, $alert ) ) {
				continue;
			}
			$chs = ! empty( $r['channels'] ) ? array_values( array_intersect( (array) $r['channels'], $all ) ) : $all;
			foreach ( $chs as $c ) {
				$plan[ $c ][] = (string) $r['id'];
			}
		}
		return $plan;
	}

	/** @param array<string,mixed> $r @param array<string,mixed> $alert */
	private static function matches( array $r, array $alert ): bool {
		if ( ! empty( $r['kinds'] ) && ! in_array( (string) $alert['kind'], (array) $r['kinds'], true ) ) {
			return false;
		}
		if ( ! empty( $r['forms'] ) && ! in_array( (int) $alert['form_id'], array_map( 'intval', (array) $r['forms'] ), true ) ) {
			return false;
		}
		if ( ( self::RANK[ $alert['severity'] ] ?? 2 ) < ( self::RANK[ $r['min_severity'] ?? 'info' ] ?? 1 ) ) {
			return false;
		}
		return (int) $alert['occurrences'] >= max( 1, (int) ( $r['min_occurrences'] ?? 1 ) );
	}

	/** @return array<int,array<string,mixed>> */
	public static function public_list(): array {
		return array_map(
			static fn( $r ) => array(
				'id'              => (string) $r['id'],
				'name'            => (string) $r['name'],
				'enabled'         => ! empty( $r['enabled'] ),
				'kinds'           => array_values( (array) ( $r['kinds'] ?? array() ) ),
				'forms'           => array_map( 'intval', (array) ( $r['forms'] ?? array() ) ),
				'min_severity'    => (string) ( $r['min_severity'] ?? 'info' ),
				'min_occurrences' => (int) ( $r['min_occurrences'] ?? 1 ),
				'channels'        => array_values( (array) ( $r['channels'] ?? array() ) ),
			),
			self::all()
		);
	}

	/**
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>|\WP_Error the stored rule
	 */
	public static function add( array $in ) {
		$name = trim( sanitize_text_field( (string) ( $in['name'] ?? '' ) ) );
		if ( '' === $name || mb_strlen( $name ) > 60 ) {
			return new \WP_Error( 'inqw_bad_name', __( 'Give the rule a name of up to 60 characters.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$kinds = array_values( array_unique( array_map( 'strval', (array) ( $in['kinds'] ?? array() ) ) ) );
		if ( array_diff( $kinds, self::KINDS ) ) {
			return new \WP_Error( 'inqw_bad_kind', __( 'Unknown problem type.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$forms = array_values( array_unique( array_map( 'intval', (array) ( $in['forms'] ?? array() ) ) ) );
		if ( $forms ) {
			$known = Db::from( 'forms' )->where_in( 'id', $forms )->count();
			if ( $known !== count( $forms ) ) {
				return new \WP_Error( 'inqw_bad_form', __( 'One of the selected forms does not exist.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
		}
		$sev = (string) ( $in['min_severity'] ?? 'info' );
		if ( ! isset( self::RANK[ $sev ] ) ) {
			return new \WP_Error( 'inqw_bad_severity', __( 'Unknown severity.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$min = (int) ( $in['min_occurrences'] ?? 1 );
		if ( $min < 1 || $min > 10 ) {
			return new \WP_Error( 'inqw_bad_occurrences', __( 'The repeat count must be between 1 and 10.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$channels = array_values( array_unique( array_map( 'strval', (array) ( $in['channels'] ?? array() ) ) ) );
		$known    = array_merge( array( 'email' ), array_map( static fn( $c ) => 'ch_' . $c['id'], Registry::all_public() ) );
		if ( array_diff( $channels, $known ) ) {
			return new \WP_Error( 'inqw_bad_channel', __( 'One of the selected channels does not exist.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		$rules = self::all();
		if ( count( $rules ) >= self::MAX ) {
			return new \WP_Error( 'inqw_rule_limit', __( 'At most 20 rules are allowed.', 'inquiry-warden' ), array( 'status' => 409 ) );
		}
		$rule    = array(
			'id' => strtolower( wp_generate_password( 8, false ) ),
			'name' => $name,
			'enabled' => ! isset( $in['enabled'] ) || (bool) $in['enabled'],
			'kinds' => $kinds,
			'forms' => $forms,
			'min_severity' => $sev,
			'min_occurrences' => $min,
			'channels' => $channels,
		);
		$rules[] = $rule;
		update_option( self::OPTION, $rules, false );
		return $rule;
	}

	/** @param array<string,mixed> $changes */
	public static function update( string $id, array $changes ): bool {
		$rules = self::all();
		foreach ( $rules as $i => $r ) {
			if ( (string) $r['id'] === $id ) {
				if ( isset( $changes['enabled'] ) ) {
					$rules[ $i ]['enabled'] = (bool) $changes['enabled'];
				}
				if ( isset( $changes['name'] ) && '' !== trim( (string) $changes['name'] ) ) {
					$rules[ $i ]['name'] = mb_substr( trim( sanitize_text_field( (string) $changes['name'] ) ), 0, 60 );
				}
				update_option( self::OPTION, $rules, false );
				return true;
			}
		}
		return false;
	}

	public static function remove( string $id ): bool {
		$rules = self::all();
		$new   = array_values( array_filter( $rules, static fn( $r ) => (string) $r['id'] !== $id ) );
		if ( count( $new ) === count( $rules ) ) {
			return false;
		}
		update_option( self::OPTION, $new, false );
		return true;
	}
}

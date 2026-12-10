<?php
namespace InquiryWarden\Conflicts;

use InquiryWarden\Database\Db;
use InquiryWarden\Diagnostics\Categorizer;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 79: which recent changes most likely caused the form's current failure. Correlation, not proof.
 */
final class Detector {

	public const WINDOW = 72 * HOUR_IN_SECONDS;
	public const PAIR   = 600;
	public const SITE   = 900;

	/** @return int|null timestamp when the current failing streak began */
	public static function failing_since( int $form_id ): ?int {
		$rows = (array) Db::results( "SELECT status, started_at FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY started_at DESC, id DESC LIMIT 200", array( $form_id ) );
		if ( ! $rows || 'failed' !== $rows[0]->status ) {
			return null;
		}
		$since = null;
		foreach ( $rows as $r ) {
			if ( 'failed' !== $r->status ) {
				break;
			}
			$since = (int) strtotime( $r->started_at . ' UTC' );
		}
		return $since;
	}

	private static function failure_category( int $form_id ): ?string {
		$rid = Db::var( "SELECT r.id FROM {test_runs} r WHERE r.form_id = %d AND r.status = 'failed' AND EXISTS ( SELECT 1 FROM {test_checks} c WHERE c.run_id = r.id ) ORDER BY r.started_at DESC, r.id DESC LIMIT 1", array( $form_id ) );
		if ( ! $rid ) {
			return null;
		}
		$cats = array();
		foreach ( (array) Db::results( "SELECT check_key, status, message FROM {test_checks} WHERE run_id = %d AND status IN ('fail','warn')", array( (int) $rid ) ) as $c ) {
			$k          = Categorizer::for_check( (string) $c->check_key, (string) $c->status, (string) $c->message );
			$cats[ $k ] = ( $cats[ $k ] ?? 0 ) + 1;
		}
		if ( ! $cats ) {
			return null;
		}
		arsort( $cats );
		return (string) array_key_first( $cats );
	}

	/** @return array<string,mixed> */
	public static function for_form( int $form_id ): array {
		$since = self::failing_since( $form_id );
		$out   = array(
			'form_id' => $form_id,
			'failing_since' => null,
			'sitewide' => false,
			'candidates' => array(),
			'pairs' => array(),
		);
		if ( null === $since ) {
			return $out;
		}
		$out['failing_since'] = gmdate( 'Y-m-d\TH:i:s\Z', $since );
		foreach ( (array) Db::col( "SELECT id FROM {forms} WHERE status = 'active' AND id <> %d", array( $form_id ) ) as $other ) {
			$o = self::failing_since( (int) $other );
			if ( null !== $o && abs( $o - $since ) <= self::SITE ) {
				$out['sitewide'] = true;
				break;
			}
		}
		$cat  = self::failure_category( $form_id );
		$list = array();
		foreach ( Journal::all() as $j ) {
			$t = (int) strtotime( (string) $j['at'] );
			if ( $t > $since || $since - $t > self::WINDOW ) {
				continue;
			}
			$minutes = (int) round( ( $since - $t ) / 60 );
			$kind    = (string) $j['kind'];
			$closeness = max( 0.0, 100 - 100 * ( $since - $t ) / self::WINDOW );
			$weight  = array(
				'plugin_update' => 1.0,
				'plugin_install' => 1.0,
				'plugin_activated' => 1.0,
				'core_update' => 0.9,
				'theme_update' => 0.8,
				'theme_install' => 0.8,
				'theme_switched' => 0.8,
				'plugin_deactivated' => 0.5,
			)[ $kind ] ?? 0.6;
			$adj     = 0;
			$reasons = array( sprintf( /* translators: %s: how long before the failure */ __( 'It happened %s before the first failure.', 'inquiry-warden' ), self::ago( $minutes ) ) );
			if ( $cat && in_array( $cat, array( 'javascript', 'ajax', 'rendering', 'captcha', 'validation' ), true ) && 0 === strpos( $kind, 'plugin_' ) ) {
				$adj      = 10;
				$reasons[] = sprintf( /* translators: %s: failure category */ __( 'The failure is of the kind "%s", which plugin changes often cause.', 'inquiry-warden' ), Categorizer::label( $cat ) );
			} elseif ( 'availability' === $cat && ( 'core_update' === $kind || 0 === strpos( $kind, 'theme_' ) ) ) {
				$adj      = 10;
				$reasons[] = __( 'The page itself stopped answering properly, which WordPress or theme changes often cause.', 'inquiry-warden' );
			}
			if ( 'plugin_deactivated' === $kind ) {
				$reasons[] = __( 'Switching a plugin off can remove something the form needs.', 'inquiry-warden' );
			}
			if ( $out['sitewide'] ) {
				$reasons[] = __( 'Other forms started failing at the same time, so a site-wide change is likely.', 'inquiry-warden' );
			}
			$score  = min( 99, (int) round( $closeness * $weight ) + $adj + ( $out['sitewide'] ? 10 : 0 ) );
			$list[] = array(
				'kind' => $kind,
				'label' => Journal::label( $kind ),
				'name' => (string) $j['name'],
				'version' => (string) $j['version'],
				'at' => (string) $j['at'],
				'minutes_before' => $minutes,
				'likelihood' => $score >= 70 ? 'high' : ( $score >= 40 ? 'medium' : 'low' ),
				'score' => $score,
				'reasons' => $reasons,
				't' => $t,
			);
		}
		usort( $list, static fn( $a, $b ) => $b['score'] <=> $a['score'] ?: $b['t'] <=> $a['t'] );
		$plugins = array_values( array_filter( $list, static fn( $c ) => 0 === strpos( $c['kind'], 'plugin_' ) ) );
		usort( $plugins, static fn( $a, $b ) => $a['t'] <=> $b['t'] );
		for ( $i = 1, $n = count( $plugins ); $i < $n; $i++ ) {
			if ( $plugins[ $i ]['t'] - $plugins[ $i - 1 ]['t'] <= self::PAIR && $plugins[ $i ]['name'] !== $plugins[ $i - 1 ]['name'] ) {
				$out['pairs'][] = array(
					'a' => $plugins[ $i - 1 ]['name'],
					'b' => $plugins[ $i ]['name'],
					'minutes_apart' => (int) round( ( $plugins[ $i ]['t'] - $plugins[ $i - 1 ]['t'] ) / 60 ),
				);
			}
		}
		$out['candidates'] = array_map( static function ( $c ) {
			unset( $c['t'] );
			return $c;
		}, array_slice( $list, 0, 10 ) );
		return $out;
	}

	private static function ago( int $minutes ): string {
		if ( $minutes < 60 ) {
			return sprintf( /* translators: %d: minutes */ _n( '%d minute', '%d minutes', max( 1, $minutes ), 'inquiry-warden' ), max( 1, $minutes ) );
		}
		$h = (int) floor( $minutes / 60 );
		return sprintf( /* translators: %d: hours */ _n( '%d hour', '%d hours', $h, 'inquiry-warden' ), $h );
	}
}

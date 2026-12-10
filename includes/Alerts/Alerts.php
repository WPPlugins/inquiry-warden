<?php
namespace InquiryWarden\Alerts;

use InquiryWarden\Database\Db;
use InquiryWarden\Events\EventBus;
use InquiryWarden\Logging\Logger;
use InquiryWarden\Support\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Features 41+: alerts for confirmed problems. One open alert per form and kind; repeats only count.
 * Alert text holds the form name, the problem and an admin link: never visitor data.
 */
final class Alerts implements \InquiryWarden\Core\Bootable {

	public const OPT_ENABLED    = 'inqw_alerts_enabled';
	public const OPT_RECIPIENTS = 'inqw_alerts_recipients';
	public const OPT_RECOVERY   = 'inqw_alerts_recovery';
	public const EMAIL_LIMIT    = 20;
	public const MAX_RECIPIENTS = 5;

	public static function init(): void {
		EventBus::listen( 'form.failure_confirmed', array( self::class, 'on_failure_confirmed' ) );
		EventBus::listen( 'form.email_problem', array( self::class, 'on_email_problem' ) );
		EventBus::listen( 'mail.handoff_failed', array( self::class, 'on_handoff_failed' ) );
		EventBus::listen( 'form.tested', array( self::class, 'on_tested' ) );
		$handler = new self();
		add_action( 'admin_post_inqw_alerts_export', array( $handler, 'download' ) );
		EventBus::listen( 'form.email_recovered', array( self::class, 'on_email_recovered' ) );
		EventBus::listen( 'mail.handoff_ok', array( self::class, 'on_handoff_ok' ) );
	}

	public static function enabled(): bool {
		return (bool) get_option( self::OPT_ENABLED, 1 );
	}

	public static function recovery_enabled(): bool {
		return (bool) get_option( self::OPT_RECOVERY, 1 );
	}

	/** Record one step of an alert's life. Never throws. */
	public static function log_event( int $alert_id, string $event, string $detail = '', ?int $user_id = null ): void {
		try {
			if ( 'repeat' === $event && (int) Db::var( "SELECT COUNT(*) FROM {alert_events} WHERE alert_id = %d AND event = 'repeat'", array( $alert_id ) ) >= 50 ) {
				return;
			}
			Db::insert( 'alert_events', array(
				'alert_id' => $alert_id,
				'event' => mb_substr( $event, 0, 24 ),
				'detail' => mb_substr( $detail, 0, 300 ),
				'user_id' => $user_id ?: null,
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			) );
		} catch ( \Throwable $e ) {
			Logger::error( 'Alert history write failed: ' . $e->getMessage(), array(), 'integration', 'alerts' );
		}
	}

	/** @return array<int,array<string,mixed>>|null */
	public static function history( int $alert_id ): ?array {
		if ( ! Db::var( 'SELECT id FROM {alerts} WHERE id = %d', array( $alert_id ) ) ) {
			return null;
		}
		$rows = (array) Db::results( 'SELECT * FROM {alert_events} WHERE alert_id = %d ORDER BY id ASC', array( $alert_id ) );
		return array_map(
			static function ( $r ) {
				$u = $r->user_id ? get_userdata( (int) $r->user_id ) : null;
				return array(
					'id' => (int) $r->id,
					'event' => (string) $r->event,
					'detail' => (string) $r->detail,
					'user_name' => $r->user_id ? ( $u ? (string) $u->display_name : __( 'former user', 'inquiry-warden' ) ) : '',
					'at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->created_at . ' UTC' ) ),
				);
			},
			$rows
		);
	}

	/** @return array<int,string> */
	public static function recipients(): array {
		$list = array_values( array_filter( array_map( 'sanitize_email', (array) get_option( self::OPT_RECIPIENTS, array() ) ), 'is_email' ) );
		return $list ? $list : array_filter( array( (string) get_option( 'admin_email' ) ), 'is_email' );
	}

	/** @param mixed $v @return array<int,string>|\WP_Error */
	public static function sanitize_recipients( $v ) {
		$out = array();
		foreach ( (array) $v as $e ) {
			$e = sanitize_email( trim( (string) $e ) );
			if ( '' === $e || ! is_email( $e ) ) {
				return new \WP_Error( 'inqw_bad_recipient', __( 'Every recipient must be a valid email address.', 'inquiry-warden' ), array( 'status' => 400 ) );
			}
			$out[ strtolower( $e ) ] = $e;
		}
		if ( count( $out ) > self::MAX_RECIPIENTS ) {
			return new \WP_Error( 'inqw_too_many', __( 'At most 5 recipients are allowed.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		return array_values( $out );
	}

	private static function form_name( int $form_id ): string {
		return (string) Db::var( 'SELECT name FROM {forms} WHERE id = %d', array( $form_id ) );
	}

	/** @param array<string,mixed> $p */
	public static function on_failure_confirmed( array $p ): void {
		$id   = (int) ( $p['form_id'] ?? 0 );
		$name = self::form_name( $id );
		/* translators: %s: form name */
		self::raise( $id, 'test_failure', 'critical', sprintf( __( 'Form "%s" is not working', 'inquiry-warden' ), $name ), __( 'The form failed its automatic test and every retest. Visitors may not be able to use it.', 'inquiry-warden' ) );
	}

	/** @param array<string,mixed> $p */
	public static function on_email_problem( array $p ): void {
		$id      = (int) ( $p['form_id'] ?? 0 );
		$name    = self::form_name( $id );
		$missing = 'missing' === ( $p['status'] ?? '' );
		self::raise(
			$id,
			$missing ? 'email_missing' : 'email_failing',
			'critical',
			/* translators: %s: form name */
			sprintf( $missing ? __( 'Form "%s" is not sending notification emails', 'inquiry-warden' ) : __( 'Notification emails of form "%s" are failing', 'inquiry-warden' ), $name ),
			$missing ? __( 'Submissions arrived but no notification email was sent for them. Messages may be going unnoticed.', 'inquiry-warden' ) : __( 'The latest notification email could not be handed to the mail system.', 'inquiry-warden' )
		);
	}

	/** @param array<string,mixed> $p */
	public static function on_handoff_failed( array $p ): void {
		$id = (int) ( $p['form_id'] ?? 0 );
		/* translators: %s: form name */
		self::raise( $id, 'email_handoff', 'warning', sprintf( __( 'A notification email of form "%s" failed to send', 'inquiry-warden' ), self::form_name( $id ) ), __( 'WordPress could not send the notification email for a new submission.', 'inquiry-warden' ) );
	}

	/** @param array<string,mixed> $p */
	public static function on_tested( array $p ): void {
		if ( in_array( (string) ( $p['status'] ?? '' ), array( 'passed', 'warning' ), true ) ) {
			self::resolve_for( (int) ( $p['form_id'] ?? 0 ), array( 'test_failure' ) );
		}
	}

	/** @param array<string,mixed> $p */
	public static function on_email_recovered( array $p ): void {
		self::resolve_for( (int) ( $p['form_id'] ?? 0 ), array( 'email_missing', 'email_failing' ) );
	}

	/** @param array<string,mixed> $p */
	public static function on_handoff_ok( array $p ): void {
		self::resolve_for( (int) ( $p['form_id'] ?? 0 ), array( 'email_handoff' ) );
	}

	/** Resolve every open alert of the given kinds for a form. @param array<int,string> $kinds */
	public static function resolve_for( int $form_id, array $kinds ): void {
		if ( ! $form_id || ! $kinds ) {
			return;
		}
		$ids = Db::from( 'alerts' )->select( 'id' )->where_eq( 'form_id', $form_id )->where( "status = 'open'" )->where_in( 'kind', array_values( $kinds ), 's' )->col();
		foreach ( $ids as $id ) {
			self::resolve( (int) $id );
		}
	}

	/**
	 * Give an open alert an owner (or null to unassign). The new owner is emailed unless they assign it to themselves.
	 *
	 * @return true|\WP_Error
	 */
	public static function assign( int $alert_id, ?int $user_id, int $by ) {
		$a = self::get( $alert_id );
		if ( ! $a ) {
			return new \WP_Error( 'inqw_not_found', __( 'Alert not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( 'open' !== $a['status'] ) {
			return new \WP_Error( 'inqw_alert_closed', __( 'This alert is already resolved.', 'inquiry-warden' ), array( 'status' => 409 ) );
		}
		if ( null !== $user_id && ( ! get_userdata( $user_id ) || ! \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::VIEW_MONITORING, $user_id ) ) ) {
			return new \WP_Error( 'inqw_bad_user', __( 'Choose a user who is allowed to view monitoring.', 'inquiry-warden' ), array( 'status' => 400 ) );
		}
		if ( $a['assigned_to'] === $user_id ) {
			return true;
		}
		Db::update( 'alerts', array(
			'assigned_to' => $user_id,
			'assigned_at' => null === $user_id ? null : gmdate( 'Y-m-d H:i:s' ),
			'acknowledged_by' => null,
			'acknowledged_at' => null,
		), array( 'id' => $alert_id ) );
		self::log_event( $alert_id, 'assigned', null === $user_id ? __( 'Unassigned', 'inquiry-warden' ) : sprintf( /* translators: %s: user */ __( 'Assigned to %s', 'inquiry-warden' ), (string) ( get_userdata( $user_id )->display_name ?? '' ) ), $by );
		EventBus::emit( 'alert.assigned', array(
			'alert_id' => $alert_id,
			'form_id' => $a['form_id'],
			'user_id' => $user_id,
			'by' => $by,
		) );
		if ( $user_id && $user_id !== $by ) {
			$u = get_userdata( $user_id );
			wp_mail(
				$u->user_email,
				'[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . sprintf( /* translators: %s: alert title */ __( 'Alert assigned to you: %s', 'inquiry-warden' ), $a['title'] ),
				$a['title'] . "\n\n" . $a['message'] . "\n\n" . sprintf( /* translators: %s: link */ __( 'Open Inquiry Warden: %s', 'inquiry-warden' ), admin_url( 'admin.php?page=inquiry-warden-alerts' ) ) . "\n"
			);
		}
		return true;
	}

	/** @return true|\WP_Error */
	public static function acknowledge( int $alert_id, int $user_id ) {
		$a = self::get( $alert_id );
		if ( ! $a ) {
			return new \WP_Error( 'inqw_not_found', __( 'Alert not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
		}
		if ( 'open' !== $a['status'] ) {
			return new \WP_Error( 'inqw_alert_closed', __( 'This alert is already resolved.', 'inquiry-warden' ), array( 'status' => 409 ) );
		}
		$done = Db::run( 'UPDATE {alerts} SET acknowledged_by = %d, acknowledged_at = %s WHERE id = %d AND acknowledged_at IS NULL', array( $user_id, gmdate( 'Y-m-d H:i:s' ), $alert_id ) );
		if ( $done ) {
			self::log_event( $alert_id, 'acknowledged', '', $user_id );
			EventBus::emit( 'alert.acknowledged', array(
				'alert_id' => $alert_id,
				'form_id' => $a['form_id'],
				'user_id' => $user_id,
			) );
		}
		return true;
	}

	/** @param array<string,mixed> $a @return array<int,string> channel keys that actually got the alert */
	private static function delivered_keys( array $a ): array {
		return array_keys( array_filter( (array) $a['delivery'], static fn( $v ) => is_array( $v ) && in_array( $v['status'] ?? '', array( 'ok', 'failed' ), true ) ) );
	}

	/** Send the recovery message of a resolved alert now and store the outcome. */
	public static function send_recovery( int $alert_id, bool $log_resolved = false ): void {
		$a = self::get( $alert_id );
		if ( ! $a ) {
			return;
		}
		$delivered = self::delivered_keys( $a );
		if ( self::enabled() && self::recovery_enabled() && ! $delivered ) {
			$results = array(
				'email' => array(
					'status' => 'skipped',
					'reason' => 'no_alert_was_sent',
				),
			);
		} elseif ( self::enabled() && self::recovery_enabled() ) {
			$results = in_array( 'email', $delivered, true ) ? array( 'email' => Channels\Email::send_recovery( $a ) ) : array();
			$results += Channels\Registry::dispatch( $a, 'alert.resolved', $delivered );
		} else {
			$results = array(
				'email' => array(
					'status' => 'skipped',
					'reason' => self::enabled() ? 'recovery_off' : 'alerts_off',
				),
			);
		}
		Db::update( 'alerts', array( 'recovery_json' => wp_json_encode( $results ) ), array( 'id' => $alert_id ) );
		if ( $log_resolved ) {
			self::log_event( $alert_id, 'resolved', sprintf( /* translators: %d: seconds */ __( 'Problem over after %d seconds', 'inquiry-warden' ), (int) $a['duration_seconds'] ) );
		}
		self::log_event( $alert_id, 'recovery_sent', self::summarise( $results ) );
	}

	/** Close one open alert and send the recovery message. */
	public static function resolve( int $alert_id ): bool {
		try {
			$now = gmdate( 'Y-m-d H:i:s' );
			$ok  = Db::run( "UPDATE {alerts} SET status = 'resolved', resolved_at = %s WHERE id = %d AND status = 'open'", array( $now, $alert_id ) );
			if ( ! $ok ) {
				return false;
			}
			$a = self::get( $alert_id );
			if ( ! $a ) {
				return false;
			}
			$until = ( self::enabled() && self::recovery_enabled() && Quiet::is_quiet() ) ? Quiet::window_end() : null;
			if ( null !== $until && self::delivered_keys( $a ) ) {
				Db::update( 'alerts', array(
					'recovery_json' => wp_json_encode( array(
						'email' => array(
							'status' => 'skipped',
							'reason' => 'quiet_hours',
							'until' => gmdate( 'Y-m-d\TH:i:s\Z', $until ),
						),
					) ),
				), array( 'id' => $alert_id ) );
				self::log_event( $alert_id, 'resolved', sprintf( /* translators: %d: seconds */ __( 'Problem over after %d seconds', 'inquiry-warden' ), (int) $a['duration_seconds'] ) );
				self::log_event( $alert_id, 'recovery_sent', sprintf( /* translators: %s: time */ __( 'Held for quiet hours until %s UTC', 'inquiry-warden' ), gmdate( 'H:i', $until ) ) );
				Quiet::defer( $alert_id, 'recovery', $until );
			} else {
				self::send_recovery( $alert_id, true );
			}
			EventBus::emit( 'alert.resolved', array(
				'alert_id' => $alert_id,
				'form_id' => $a['form_id'],
				'kind' => $a['kind'],
				'duration_seconds' => $a['duration_seconds'],
			) );
			return true;
		} catch ( \Throwable $e ) {
			Logger::error( 'Resolving an alert failed: ' . $e->getMessage(), array(), 'integration', 'alerts' );
			return false;
		}
	}

	/**
	 * Open an alert unless the same problem is already open.
	 *
	 * @return int alert id (0 when nothing could be stored)
	 */
	public static function raise( int $form_id, string $kind, string $severity, string $title, string $message ): int {
		try {
			$key  = sha1( $form_id . '|' . $kind );
			$now  = gmdate( 'Y-m-d H:i:s' );
			$open = Db::row( "SELECT id FROM {alerts} WHERE dedupe_key = %s AND status = 'open' LIMIT 1", array( $key ) );
			if ( $open ) {
				Db::run( 'UPDATE {alerts} SET occurrences = occurrences + 1, last_at = %s WHERE id = %d', array( $now, (int) $open->id ) );
				self::log_event( (int) $open->id, 'repeat', __( 'The same problem was seen again.', 'inquiry-warden' ) );
				self::deliver( (int) $open->id );
				return (int) $open->id;
			}
			Db::insert( 'alerts', array(
				'form_id'     => $form_id,
				'kind'        => mb_substr( $kind, 0, 40 ),
				'severity'    => in_array( $severity, array( 'critical', 'warning', 'info' ), true ) ? $severity : 'warning',
				'title'       => mb_substr( $title, 0, 190 ),
				'message'     => mb_substr( $message, 0, 500 ),
				'status'      => 'open',
				'dedupe_key'  => $key,
				'occurrences' => 1,
				'first_at'    => $now,
				'last_at'     => $now,
			) );
			$id = (int) Db::insert_id();
			self::log_event( $id, 'opened', $title );
			$owner = Owners::for_form( $form_id );
			if ( $owner ) {
				self::assign( $id, $owner, 0 );
			}
			self::deliver( $id );
			EventBus::emit( 'alert.opened', array(
				'alert_id' => $id,
				'form_id' => $form_id,
				'kind' => $kind,
				'severity' => $severity,
			) );
			return $id;
		} catch ( \Throwable $e ) {
			Logger::error( 'Raising an alert failed: ' . $e->getMessage(), array( 'kind' => $kind ), 'integration', 'alerts', $form_id );
			return 0;
		}
	}

	/**
	 * Send an alert to the channels the rules ask for that have not received it yet, and store the outcome.
	 * Called when the alert opens and again for every repeat (a rule with "only after N times" fires then).
	 */
	public static function deliver( int $alert_id ): void {
		$a = self::get( $alert_id );
		if ( ! $a || 'open' !== $a['status'] ) {
			return;
		}
		$sent = (array) $a['delivery'];
		if ( isset( $sent['email']['reason'] ) && in_array( $sent['email']['reason'], array( 'no_matching_rule', 'quiet_hours' ), true ) ) {
			unset( $sent['email'] ); // Placeholder only: a later repeat or the end of quiet hours may deliver it.
		}
		if ( ! self::enabled() ) {
			if ( ! $sent ) {
				Db::update( 'alerts', array(
					'delivery_json' => wp_json_encode( array(
						'email' => array(
							'status' => 'skipped',
							'reason' => 'alerts_off',
						),
					) ),
				), array( 'id' => $alert_id ) );
			}
			return;
		}
		$until = Quiet::holds( $a );
		if ( null !== $until ) {
			if ( ! $sent && 'quiet_hours' !== ( ( (array) $a['delivery'] )['email']['reason'] ?? '' ) ) {
				Db::update( 'alerts', array(
					'delivery_json' => wp_json_encode( array(
						'email' => array(
							'status' => 'skipped',
							'reason' => 'quiet_hours',
							'until' => gmdate( 'Y-m-d\TH:i:s\Z', $until ),
						),
					) ),
				), array( 'id' => $alert_id ) );
				self::log_event( $alert_id, 'delivered', sprintf( /* translators: %s: time */ __( 'Held for quiet hours until %s UTC', 'inquiry-warden' ), gmdate( 'H:i', $until ) ) );
			}
			Quiet::defer( $alert_id, 'alert', $until );
			return;
		}
		$plan = Rules::plan( $a );
		$new  = array();
		foreach ( array_keys( $plan ) as $key ) {
			if ( isset( $sent[ $key ] ) ) {
				continue;
			}
			if ( 'email' === $key ) {
				$new['email'] = Channels\Email::send( $a );
			} else {
				$new += Channels\Registry::dispatch( $a, 'alert.opened', array( $key ) );
			}
		}
		if ( ! $sent && ! $new ) {
			$new['email'] = array(
				'status' => 'skipped',
				'reason' => 'no_matching_rule',
			);
		}
		if ( $new ) {
			Db::update( 'alerts', array( 'delivery_json' => wp_json_encode( $sent + $new ) ), array( 'id' => $alert_id ) );
			self::log_event( $alert_id, 'delivered', self::summarise( $new ) );
		}
	}
	/** Short, address-free summary of a delivery result map. @param array<string,mixed> $res */
	private static function summarise( array $res ): string {
		$parts = array();
		foreach ( $res as $key => $r ) {
			$label = 'email' === $key ? 'email' : ( $r['name'] ?? $key );
			$parts[] = $label . ': ' . ( $r['status'] ?? '?' ) . ( ! empty( $r['reason'] ) ? ' (' . $r['reason'] . ')' : '' );
		}
		return implode( '; ', $parts );
	}

	/** @return array<string,mixed>|null */
	public static function get( int $id ): ?array {
		$r = Db::row( 'SELECT * FROM {alerts} WHERE id = %d', array( $id ) );
		return $r ? self::present( $r ) : null;
	}

	/**
	 * @return array<string,mixed>
	 */
	/**
	 * @param array<string,mixed> $f optional filters: kind, severity, form_id, from, to (Y-m-d).
	 * @return array<string,mixed>
	 */
	public static function list( string $status = 'open', int $page = 1, int $per = 20, array $f = array() ): array {
		$query = Db::from( 'alerts' );
		if ( in_array( $status, array( 'open', 'resolved' ), true ) ) {
			$query->where_eq( 'status', $status );
		}
		foreach ( array( 'kind', 'severity' ) as $col ) {
			if ( ! empty( $f[ $col ] ) ) {
				$query->where_eq( $col, (string) $f[ $col ] );
			}
		}
		if ( ! empty( $f['form_id'] ) ) {
			$query->where_eq( 'form_id', (int) $f['form_id'] );
		}
		if ( ! empty( $f['from'] ) ) {
			$query->where( 'first_at >= %s', $f['from'] . ' 00:00:00' );
		}
		if ( ! empty( $f['to'] ) ) {
			$query->where( 'first_at <= %s', $f['to'] . ' 23:59:59' );
		}
		$per   = max( 1, min( 500, $per ) );
		$page  = max( 1, $page );
		$total = $query->count();
		$rows  = $query->order_by( 'last_at', 'DESC' )->order_by( 'id', 'DESC' )->limit( $per )->offset( ( $page - 1 ) * $per )->results();
		return array(
			'total' => $total,
			'items' => array_map( array( self::class, 'present' ), $rows ),
		);
	}

	public static function csv_url( string $status = 'all', array $f = array() ): string {
		return add_query_arg( array_merge( array(
			'action' => 'inqw_alerts_export',
			'status' => $status,
			'_wpnonce' => wp_create_nonce( 'inqw_alerts_export' ),
		), $f ), admin_url( 'admin-post.php' ) );
	}

	public function download(): void {
		if ( ! \InquiryWarden\Permissions\Caps::can( \InquiryWarden\Permissions\Caps::VIEW_MONITORING ) ) {
			wp_die( esc_html__( 'You are not allowed to download this.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( 'inqw_alerts_export' );
		$query  = Request::query();
		$g      = static fn( string $k ): string => $query->string( $k );
		$f      = array();
		if ( in_array( $g( 'kind' ), Rules::KINDS, true ) ) {
			$f['kind'] = $g( 'kind' ); }
		if ( in_array( $g( 'severity' ), array( 'info', 'warning', 'critical' ), true ) ) {
			$f['severity'] = $g( 'severity' ); }
		if ( (int) $g( 'form_id' ) > 0 ) {
			$f['form_id'] = (int) $g( 'form_id' ); }
		foreach ( array( 'from', 'to' ) as $k ) {
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $g( $k ) ) ) {
				$f[ $k ] = $g( $k ); }
		}
		$status = in_array( $g( 'status' ), array( 'open', 'resolved' ), true ) ? $g( 'status' ) : 'all';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="alerts-' . gmdate( 'Ymd' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo "\xEF\xBB\xBF" . self::to_csv( $status, $f ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV text, cells quoted and formula-protected.
		exit;
	}

	/** @return string CSV of the filtered alerts. @param array<string,mixed> $f */
	public static function to_csv( string $status, array $f ): string {
		$out = \InquiryWarden\Submissions\Export::csv_line( array( 'id', 'form', 'problem', 'severity', 'status', 'first_seen_utc', 'last_seen_utc', 'resolved_utc', 'times_seen', 'owner', 'acknowledged_by', 'escalation_level' ) );
		foreach ( self::list( $status, 1, 500, $f )['items'] as $a ) {
			$out .= \InquiryWarden\Submissions\Export::csv_line( array( $a['id'], $a['form_name'], $a['title'], $a['severity'], $a['status'], $a['first_at'], $a['last_at'], $a['resolved_at'], $a['occurrences'], $a['assigned_name'], $a['acknowledged_name'], $a['escalation_level'] ) );
		}
		return $out;
	}
	/** @param object $r */
	private static function present( $r ): array {
		$iso = static fn( $v ) => $v ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $v . ' UTC' ) ) : null;
		return array(
			'id'          => (int) $r->id,
			'form_id'     => (int) $r->form_id,
			'form_name'   => self::form_name( (int) $r->form_id ),
			'kind'        => (string) $r->kind,
			'severity'    => (string) $r->severity,
			'title'       => (string) $r->title,
			'message'     => (string) $r->message,
			'status'      => (string) $r->status,
			'occurrences' => (int) $r->occurrences,
			'first_at'    => $iso( $r->first_at ),
			'last_at'     => $iso( $r->last_at ),
			'resolved_at' => $iso( $r->resolved_at ),
			'delivery'    => $r->delivery_json ? (array) json_decode( $r->delivery_json, true ) : array(),
			'assigned_to' => null === $r->assigned_to ? null : (int) $r->assigned_to,
			'assigned_name' => $r->assigned_to ? (string) ( get_userdata( (int) $r->assigned_to )->display_name ?? '' ) : '',
			'assigned_at' => $iso( $r->assigned_at ),
			'acknowledged_by' => null === $r->acknowledged_by ? null : (int) $r->acknowledged_by,
			'acknowledged_name' => $r->acknowledged_by ? (string) ( get_userdata( (int) $r->acknowledged_by )->display_name ?? '' ) : '',
			'acknowledged_at' => $iso( $r->acknowledged_at ),
			'escalation_level' => (int) $r->escalation_level,
			'escalated_at' => $iso( $r->escalated_at ),
			'recovery'    => $r->recovery_json ? (array) json_decode( $r->recovery_json, true ) : array(),
			'duration_seconds' => $r->resolved_at ? max( 0, (int) strtotime( $r->resolved_at . ' UTC' ) - (int) strtotime( $r->first_at . ' UTC' ) ) : null,
		);
	}
}

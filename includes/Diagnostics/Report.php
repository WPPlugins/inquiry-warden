<?php
namespace InquiryWarden\Diagnostics;

use InquiryWarden\Database\Db;
use InquiryWarden\Permissions\Caps;
use InquiryWarden\Support\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Feature 55: one-file diagnostic report (Markdown or JSON). Never contains submission content, field values,
 * addresses, secrets, query strings or server paths.
 */
final class Report implements \InquiryWarden\Core\Bootable {

	private const MAX_FORMS  = 20;
	private const MAX_ALERTS = 20;
	private const MAX_LOGS   = 50;

	public static function init(): void {
		$handler = new self();
		add_action( 'admin_post_inqw_diag_export', array( $handler, 'download' ) );
	}

	/** Only the part of a URL that is safe to share: host and path, no query, fragment or credentials. */
	private static function safe_url( ?string $u ): string {
		$p = wp_parse_url( (string) $u );
		return $p && ! empty( $p['host'] ) ? $p['host'] . ( $p['path'] ?? '' ) : '';
	}

	private static function clean( string $s, int $max = 300 ): string {
		$s = \InquiryWarden\Email\ConfigCheck::mask_text( wp_strip_all_tags( $s ) );
		$s = (string) preg_replace( '/\s+/', ' ', $s );
		return mb_strlen( $s ) > $max ? mb_substr( $s, 0, $max ) . '…' : $s;
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function build( ?int $form_id = null ) {
		if ( null !== $form_id ) {
			$rows = (array) Db::results( 'SELECT id, name, builder, status FROM {forms} WHERE id = %d', array( $form_id ) );
			if ( ! $rows ) {
				return new \WP_Error( 'inqw_not_found', __( 'Form not found.', 'inquiry-warden' ), array( 'status' => 404 ) );
			}
		} else {
			$rows = (array) Db::results( "SELECT id, name, builder, status FROM {forms} WHERE status = 'active' ORDER BY id ASC LIMIT %d", array( self::MAX_FORMS ) );
		}
		$f = Facts::collect();
		$env = array(
			'plugin_version' => INQW_VERSION,
			'wordpress'      => get_bloginfo( 'version' ),
			'php'            => PHP_VERSION,
			'locale'         => get_locale(),
			'timezone'       => wp_timezone_string(),
			'multisite'      => is_multisite(),
			'https'          => $f['https'],
			'local_site'     => $f['local_site'],
			'permalinks_plain' => $f['permalinks_plain'],
			'wp_debug'       => $f['wp_debug'],
			'plugins'        => array_filter( array(
				'cache' => $f['cache_plugin'],
				'optimizer' => $f['optimizer_plugin'],
				'security' => $f['security_plugin'],
				'maintenance' => $f['maintenance_plugin'],
				'captcha' => $f['captcha_plugin'],
				'mail' => $f['smtp_plugin'],
			) ),
			'last_mail_test' => $f['last_mail_test'],
		);
		$forms = array();
		foreach ( $rows as $r ) {
			$forms[] = self::form_section( (int) $r->id, (string) $r->name, (string) $r->builder, (string) $r->status );
		}
		$site = null === $form_id ? self::guard( static fn() => HealthScore::for_site() ) : null;
		return array(
			'report'       => 'inquiry-warden-diagnostics',
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'scope'        => null === $form_id ? 'site' : 'form',
			'environment'  => $env,
			'site_health'  => $site,
			'forms'        => $forms,
			'problems_7d'  => self::guard( static fn() => InquiryWardenoggingviewer::category_summary( 7 ) ),
			'recent_logs'  => self::guard( static fn() => self::logs( $form_id ) ),
		);
	}

	/** @return mixed */
	private static function guard( callable $fn ) {
		try {
			return $fn();
		} catch ( \Throwable $e ) {
			return array( 'error' => 'unavailable' );
		}
	}

	/** @return array<string,mixed> */
	private static function form_section( int $id, string $name, string $builder, string $status ): array {
		$sec = array(
			'id' => $id,
			'name' => self::clean( $name, 120 ),
			'builder' => $builder,
			'status' => $status,
		);
		$sec['health'] = self::guard( static fn() => HealthScore::for_form( $id ) );
		$sec['latest_test'] = self::guard(
			static function () use ( $id ) {
				$rid = Db::var( "SELECT id FROM {test_runs} WHERE form_id = %d AND status IN ('passed','warning','failed') ORDER BY id DESC LIMIT 1", array( $id ) );
				if ( ! $rid ) {
					return null;
				}
				$run  = \InquiryWarden\Testing\Runner::get( (int) $rid );
				$bad  = array();
				foreach ( (array) $run['checks'] as $c ) {
					if ( empty( $c['error_category'] ) ) {
						continue;
					}
					$problem = array(
						'key' => $c['key'],
						'title' => $c['title'],
						'message' => $c['message'],
						'category' => $c['error_category'],
					);
					$bad[]   = array(
						'check'    => $c['key'],
						'title'    => self::clean( (string) $c['title'], 150 ),
						'status'   => $c['status'],
						'message'  => self::clean( (string) $c['message'] ),
						'page'     => self::safe_url( $c['location_url'] ),
						'category' => Categorizer::label( (string) $c['error_category'] ),
						'likely_causes' => array_map( static fn( $x ) => array(
							'cause' => $x['title'],
							'likelihood' => $x['likelihood'],
							'steps' => $x['steps'],
						), array_slice( RootCause::suggest( $problem ), 0, 3 ) ),
					);
				}
				return array(
					'id' => (int) $rid,
					'status' => $run['status'],
					'started_at' => $run['started_at'],
					'engine' => $run['engine'],
					'checks_total' => count( (array) $run['checks'] ),
					'problems' => $bad,
				);
			}
		);
		$sec['email'] = self::guard(
			static function () use ( $id ) {
				$a = \InquiryWarden\Email\FailureDetector::analyse( $id );
				return array(
					'status' => $a['status'],
					'failed_24h' => $a['failed_24h'],
					'missing_7d' => $a['missing_7d'],
				);
			}
		);
		$sec['open_alerts'] = self::guard(
			static function () use ( $id ) {
				$rows = (array) Db::results( "SELECT kind, severity, title, first_at, occurrences FROM {alerts} WHERE form_id = %d AND status = 'open' ORDER BY id DESC LIMIT %d", array( $id, self::MAX_ALERTS ) );
				return array_map( static fn( $r ) => array(
					'kind' => $r->kind,
					'severity' => $r->severity,
					'title' => self::clean( (string) $r->title, 150 ),
					'since' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->first_at . ' UTC' ) ),
					'times_seen' => (int) $r->occurrences,
				), $rows );
			}
		);
		return $sec;
	}

	/** @return array<int,array<string,mixed>> */
	private static function logs( ?int $form_id ): array {
		$query = Db::from( 'logs' )->select( 'level', 'category', 'source', 'message', 'created_at' )->where_in( 'level', array( 'warning', 'error', 'critical' ), 's' );
		if ( null !== $form_id ) {
			$query->where_eq( 'form_id', $form_id );
		}
		$rows = $query->order_by( 'id', 'DESC' )->limit( self::MAX_LOGS )->results();
		return array_map( static fn( $r ) => array(
			'time' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r->created_at . ' UTC' ) ),
			'level' => $r->level,
			'category' => Categorizer::label( (string) $r->category ),
			'source' => $r->source,
			'message' => self::clean( (string) $r->message ),
		), $rows );
	}

	private static function md( $v ): string {
		$s = self::clean( is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v ), 400 );
		return (string) preg_replace( '/([\\\\`*_{}\[\]<>#|~])/', '\\\\$1', $s );
	}

	/** @param array<string,mixed> $r */
	public static function to_markdown( array $r ): string {
		$o   = array();
		$o[] = '# ' . __( 'Inquiry Warden diagnostic report', 'inquiry-warden' );
		$o[] = '';
		$o[] = '*' . self::md( $r['generated_at'] ) . ' · ' . self::md( 'site' === $r['scope'] ? __( 'whole site', 'inquiry-warden' ) : __( 'one form', 'inquiry-warden' ) ) . '*';
		$o[] = '';
		$o[] = '## ' . __( 'Environment', 'inquiry-warden' );
		foreach ( $r['environment'] as $k => $v ) {
			$o[] = '- **' . self::md( $k ) . '**: ' . self::md( is_bool( $v ) ? ( $v ? 'yes' : 'no' ) : ( is_array( $v ) ? ( $v ? implode( ', ', array_map( static fn( $a, $b ) => "$a: $b", array_keys( $v ), $v ) ) : '-' ) : ( $v ?? '-' ) ) );
		}
		if ( is_array( $r['site_health'] ) && isset( $r['site_health']['score'] ) ) {
			$o[] = '';
			$o[] = '## ' . __( 'Site health score', 'inquiry-warden' );
			$o[] = self::md( (string) $r['site_health']['score'] ) . ' (' . self::md( (string) $r['site_health']['grade'] ) . ')';
		}
		foreach ( $r['forms'] as $f ) {
			$o[] = '';
			$o[] = '## ' . sprintf( /* translators: %s: form name */ __( 'Form: %s', 'inquiry-warden' ), self::md( $f['name'] ) );
			$h   = $f['health'];
			$o[] = '- **' . __( 'Health score', 'inquiry-warden' ) . '**: ' . ( is_array( $h ) && isset( $h['score'] ) && null !== $h['score'] ? self::md( $h['score'] . ' (' . $h['grade'] . ')' ) : __( 'not enough data', 'inquiry-warden' ) );
			if ( is_array( $h ) && ! empty( $h['reasons'] ) ) {
				foreach ( $h['reasons'] as $why ) {
					$o[] = '  - ' . self::md( $why );
				}
			}
			$e   = $f['email'];
			$o[] = '- **' . __( 'Email', 'inquiry-warden' ) . '**: ' . ( isset( $e['status'] ) ? self::md( $e['status'] . ' (failed 24h: ' . $e['failed_24h'] . ', missing 7d: ' . $e['missing_7d'] . ')' ) : '-' );
			$t   = $f['latest_test'];
			if ( is_array( $t ) && isset( $t['status'] ) ) {
				$o[] = '- **' . __( 'Latest test', 'inquiry-warden' ) . '**: ' . self::md( $t['status'] . ', ' . $t['started_at'] );
				foreach ( $t['problems'] as $p ) {
					$o[] = '  - **' . self::md( $p['title'] ) . '** (' . self::md( $p['category'] ) . ', ' . self::md( $p['page'] ) . '): ' . self::md( $p['message'] );
					foreach ( $p['likely_causes'] as $c ) {
						$o[] = '    - ' . self::md( $c['cause'] ) . ' [' . self::md( $c['likelihood'] ) . ']';
					}
				}
			} else {
				$o[] = '- **' . __( 'Latest test', 'inquiry-warden' ) . '**: ' . __( 'none yet', 'inquiry-warden' );
			}
			if ( is_array( $f['open_alerts'] ) && $f['open_alerts'] ) {
				$o[] = '- **' . __( 'Open alerts', 'inquiry-warden' ) . '**:';
				foreach ( $f['open_alerts'] as $a ) {
					$o[] = '  - ' . self::md( $a['severity'] . ': ' . $a['title'] . ' (since ' . $a['since'] . ')' );
				}
			}
		}
		$o[] = '';
		$o[] = '## ' . __( 'Problems in the last 7 days', 'inquiry-warden' );
		$sum = is_array( $r['problems_7d'] ) ? $r['problems_7d'] : array();
		if ( ! $sum || isset( $sum['error'] ) ) {
			$o[] = '-';
		}
		foreach ( $sum as $c ) {
			if ( isset( $c['label'] ) ) {
				$o[] = '- ' . self::md( $c['label'] . ': ' . $c['count'] );
			}
		}
		$o[] = '';
		$o[] = '## ' . __( 'Recent warnings and errors', 'inquiry-warden' );
		$lg  = is_array( $r['recent_logs'] ) ? $r['recent_logs'] : array();
		if ( ! $lg || isset( $lg['error'] ) ) {
			$o[] = '-';
		}
		foreach ( $lg as $l ) {
			if ( isset( $l['time'] ) ) {
				$o[] = '- ' . self::md( $l['time'] . ' · ' . $l['level'] . ' · ' . $l['category'] . ' · ' . $l['message'] );
			}
		}
		return implode( "\n", $o ) . "\n";
	}

	public static function url( string $format, ?int $form_id = null ): string {
		$a = array(
			'action' => 'inqw_diag_export',
			'format' => $format,
			'_wpnonce' => wp_create_nonce( 'inqw_diag_export' ),
		);
		if ( $form_id ) {
			$a['form_id'] = $form_id;
		}
		return add_query_arg( $a, admin_url( 'admin-post.php' ) );
	}

	public function download(): void {
		if ( ! Caps::can( Caps::VIEW_LOGS ) || ! Caps::can( Caps::VIEW_MONITORING ) ) {
			wp_die( esc_html__( 'You are not allowed to download this.', 'inquiry-warden' ), 403 );
		}
		check_admin_referer( 'inqw_diag_export' );
		$query = Request::query();
		$fmt   = $query->key( 'format', 'md' );
		if ( ! in_array( $fmt, array( 'md', 'json' ), true ) ) {
			wp_die( esc_html__( 'Unknown format.', 'inquiry-warden' ), 400 );
		}
		$fid = $query->integer( 'form_id' );
		$rep = self::build( $fid > 0 ? $fid : null );
		if ( is_wp_error( $rep ) ) {
			wp_die( esc_html( $rep->get_error_message() ), 404 );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="inquiry-warden-diagnostics-' . gmdate( 'Ymd-His' ) . '.' . $fmt . '"' );
		if ( 'json' === $fmt ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode( $rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		} else {
			header( 'Content-Type: text/markdown; charset=utf-8' );
			echo self::to_markdown( $rep ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markdown download, text escaped by md().
		}
		exit;
	}
}

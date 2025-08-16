<?php
/**
 * Plugin Name: ElevenLabs Conversation Notifier
 * Description: Receive email alerts when an ElevenLabs Agent conversation ends. Secure with HMAC (if a shared secret is set) or a URL token (when not). Includes formatted summary emails, webhook logging, and rate limiting.
 * Plugin URI: https://wordpress.org/plugins/
 * Author: Fahad Aslam
 * Author URI: https://wpventra.com
 * Version: 0.7.1
 * Requires at least: 6.2
 * Tested up to: 6.8
 * Requires PHP: 7.4
 * Text Domain: elevenlabs-conversation-notifier
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class EL_Conversation_Notifier {
	const OPT_KEY       = 'el_notifier_opts';
	const REST_NS_MAIN  = 'elevenlabs-notifier/v1';
	const REST_NS_ALIAS = 'elevenlabs/v1';
	const REST_ROUTE    = '/post-call';
	const LOG_OPT_KEY   = 'el_notifier_logs';

	public function __construct() {
		add_action( 'admin_menu',        [ $this, 'add_settings_page' ] );
		add_action( 'admin_init',        [ $this, 'register_settings' ] );
		add_action( 'rest_api_init',     [ $this, 'register_rest' ] );
		add_action( 'plugins_loaded',    [ $this, 'maybe_generate_secret' ] );
		add_action( 'admin_post_el_send_test_email', [ $this, 'handle_test_email' ] );
		add_action( 'admin_post_el_rotate_token',    [ $this, 'handle_rotate_token' ] );
	}

	/**
	 * Ensure option structure exists; generate an inbound token if missing.
	 */
	public function maybe_generate_secret() {
		$opts = get_option( self::OPT_KEY, [] );
		if ( ! isset( $opts['shared_secret'] ) ) {
			$opts['shared_secret'] = '';
		}
		if ( empty( $opts['inbound_token'] ) ) {
			// 24-char URL-safe token for bearer-style verification
			$opts['inbound_token'] = wp_generate_password( 24, false, false );
		}
		update_option( self::OPT_KEY, $opts );
	}

	public function add_settings_page() {
		add_options_page(
			__( 'ElevenLabs Notifier', 'elevenlabs-conversation-notifier' ),
			__( 'ElevenLabs Notifier', 'elevenlabs-conversation-notifier' ),
			'manage_options',
			'el-conversation-notifier',
			[ $this, 'render_settings_page' ]
		);
	}

	public function register_settings() {
		register_setting( 'el_notifier', self::OPT_KEY, [ $this, 'sanitize_opts' ] );

		// Main settings
		add_settings_section(
			'el_main',
			__( 'Notification Settings', 'elevenlabs-conversation-notifier' ),
			function () {
				echo '<p>' . esc_html__( 'Configure the recipient, subject template, and security options. ElevenLabs does not provide a shared secret; use the URL token below for verification unless another provider supports HMAC.', 'elevenlabs-conversation-notifier' ) . '</p>';
			},
			'el_notifier'
		);

		add_settings_field(
			'recipient_email',
			__( 'Recipient Email', 'elevenlabs-conversation-notifier' ),
			function () {
				$opts = get_option( self::OPT_KEY, [] );
				printf(
					'<input type="email" class="regular-text" name="%1$s[recipient_email]" value="%2$s" placeholder="you@example.com" />',
					esc_attr( self::OPT_KEY ),
					isset( $opts['recipient_email'] ) ? esc_attr( $opts['recipient_email'] ) : esc_attr( get_option( 'admin_email' ) )
				);
			},
			'el_notifier',
			'el_main'
		);

		add_settings_field(
			'subject_tpl',
			__( 'Subject Template', 'elevenlabs-conversation-notifier' ),
			function () {
				$opts  = get_option( self::OPT_KEY, [] );
				$value = $opts['subject_tpl'] ?? 'ElevenLabs conversation ended — {{conversation_id}}';
				printf(
					'<input type="text" class="regular-text" name="%1$s[subject_tpl]" value="%2$s" />',
					esc_attr( self::OPT_KEY ),
					esc_attr( $value )
				);
				echo '<p class="description">' . wp_kses_post( __( 'Available tags: <code>{{conversation_id}}</code> <code>{{agent_name}}</code> <code>{{ended_at}}</code> <code>{{user_name}}</code> <code>{{user_email}}</code>', 'elevenlabs-conversation-notifier' ) ) . '</p>';
			},
			'el_notifier',
			'el_main'
		);

		add_settings_field(
			'send_raw',
			__( 'Include Raw Payload', 'elevenlabs-conversation-notifier' ),
			function () {
				$opts = get_option( self::OPT_KEY, [] );
				?>
				<label>
					<input type="checkbox"
						name="<?php echo esc_attr( self::OPT_KEY ); ?>[send_raw]"
						value="1"
						<?php checked( ! empty( $opts['send_raw'] ) ); ?> />
					<?php echo esc_html__( 'Append the JSON payload to the email.', 'elevenlabs-conversation-notifier' ); ?>
				</label>
				<?php
			},
			'el_notifier',
			'el_main'
		);

		add_settings_field(
			'inbound_token',
			__( 'Inbound Token (URL secret)', 'elevenlabs-conversation-notifier' ),
			function () {
				$opts  = get_option( self::OPT_KEY, [] );
				$value = $opts['inbound_token'] ?? '';
				?>
				<input type="text" class="regular-text" name="<?php echo esc_attr( self::OPT_KEY ); ?>[inbound_token]" value="<?php echo esc_attr( $value ); ?>" />
				<p class="description">
					<?php echo esc_html__( 'Bearer-style token appended to your webhook URL and/or sent via X-EL-Token header. Rotate if it ever leaks.', 'elevenlabs-conversation-notifier' ); ?>
				</p>
				<?php
			},
			'el_notifier',
			'el_main'
		);

		// Webhook setup section
		add_settings_section(
			'el_webhook',
			__( 'Webhook Setup', 'elevenlabs-conversation-notifier' ),
			function () {
				$opts      = get_option( self::OPT_KEY, [] );
				$secret    = $opts['shared_secret'] ?? '';
				$endpoint1 = rest_url( self::REST_NS_ALIAS . self::REST_ROUTE );
				$endpoint2 = rest_url( self::REST_NS_MAIN  . self::REST_ROUTE );

				// Append token to URL if no HMAC secret is in use
				$token_qs = '';
				if ( empty( $secret ) ) {
					$tok = $opts['inbound_token'] ?? '';
					if ( $tok ) {
						$token_qs = ( strpos( $endpoint1, '?' ) === false ? '?el_token=' : '&el_token=' ) . rawurlencode( $tok );
					}
				}

				echo '<p>' . esc_html__( 'Point your ElevenLabs Agent → Webhooks to ONE of these URLs:', 'elevenlabs-conversation-notifier' ) . '</p>';
				printf(
					'<p><code>%1$s%3$s</code><br/><code>%2$s%3$s</code></p>',
					esc_html( $endpoint1 ),
					esc_html( $endpoint2 ),
					esc_html( $token_qs )
				);

				echo '<p style="margin-top:8px;">' . esc_html__( 'Security:', 'elevenlabs-conversation-notifier' ) . ' ';
				echo '<br/>' . esc_html__( '• If you set a Shared Secret (with a provider that supports it), HMAC verification will be enforced.', 'elevenlabs-conversation-notifier' );
				echo '<br/>' . esc_html__( '• If Shared Secret is blank (e.g., ElevenLabs), a bearer URL token is required and verified.', 'elevenlabs-conversation-notifier' );
				echo '<br/>' . esc_html__( '• Basic IP rate limiting applies (20 requests / 5 minutes / IP).', 'elevenlabs-conversation-notifier' ) . '</p>';
			},
			'el_notifier'
		);
	}

	public function sanitize_opts( $input ) {
		$out = get_option( self::OPT_KEY, [] );

		$out['recipient_email'] = isset( $input['recipient_email'] ) && is_email( $input['recipient_email'] )
			? sanitize_email( $input['recipient_email'] )
			: ( $out['recipient_email'] ?? get_option( 'admin_email' ) );

		$out['subject_tpl'] = isset( $input['subject_tpl'] )
			? sanitize_text_field( $input['subject_tpl'] )
			: ( $out['subject_tpl'] ?? 'ElevenLabs conversation ended — {{conversation_id}}' );

		$out['send_raw'] = ! empty( $input['send_raw'] ) ? 1 : 0;

		// Optional shared secret for providers that support HMAC
		$out['shared_secret'] = isset( $input['shared_secret'] ) ? sanitize_text_field( $input['shared_secret'] ) : ( $out['shared_secret'] ?? '' );

		// Inbound token for bearer-style verification
		$out['inbound_token'] = isset( $input['inbound_token'] )
			? sanitize_text_field( $input['inbound_token'] )
			: ( $out['inbound_token'] ?? '' );

		return $out;
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$logs    = get_option( self::LOG_OPT_KEY, [] );

		// Test email notice (nonce-guarded)
		$el_test = '';
		if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'el_test_result' ) ) {
			$el_test = isset( $_GET['el_test'] ) ? sanitize_key( wp_unslash( $_GET['el_test'] ) ) : '';
		}

		// Rotate token notice (nonce-guarded)
		$el_rotated = false;
		if ( isset( $_GET['_wpnonce_rot'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce_rot'] ) ), 'el_rotated_notice' ) ) {
			$el_rotated = isset( $_GET['el_rotated'] ) ? ( '1' === sanitize_key( wp_unslash( $_GET['el_rotated'] ) ) ) : false;
		}

		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'ElevenLabs Conversation Notifier', 'elevenlabs-conversation-notifier' ); ?></h1>

			<?php if ( $el_test ) : ?>
				<?php $notice_class = ( $el_test === 'ok' ) ? 'success' : 'error'; ?>
				<div class="notice notice-<?php echo esc_attr( $notice_class ); ?> is-dismissible">
					<p><?php echo ( $el_test === 'ok' ) ? esc_html__( 'Test email sent successfully.', 'elevenlabs-conversation-notifier' ) : esc_html__( 'Failed to send test email.', 'elevenlabs-conversation-notifier' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $el_rotated ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html__( 'Inbound URL token rotated successfully.', 'elevenlabs-conversation-notifier' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php
					settings_fields( 'el_notifier' );
					do_settings_sections( 'el_notifier' );
					submit_button( __( 'Save Settings', 'elevenlabs-conversation-notifier' ) );
				?>
			</form>

			<hr />

			<h2><?php echo esc_html__( 'Rotate URL Token', 'elevenlabs-conversation-notifier' ); ?></h2>
			<p><?php echo esc_html__( 'Regenerate the inbound token. Update your webhook URL/header anywhere it’s used.', 'elevenlabs-conversation-notifier' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'el_rotate_token' ); ?>
				<input type="hidden" name="action" value="el_rotate_token" />
				<?php submit_button( __( 'Rotate Token', 'elevenlabs-conversation-notifier' ), 'secondary', 'submit', false ); ?>
			</form>

			<hr />

			<h2><?php echo esc_html__( 'Webhook Logs (Last 50)', 'elevenlabs-conversation-notifier' ); ?></h2>
			<?php if ( empty( $logs ) ) : ?>
				<p><?php echo esc_html__( 'No webhook calls logged yet.', 'elevenlabs-conversation-notifier' ); ?></p>
			<?php else : ?>
				<table class="widefat fixed striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Time', 'elevenlabs-conversation-notifier' ); ?></th>
							<th><?php echo esc_html__( 'Status', 'elevenlabs-conversation-notifier' ); ?></th>
							<th><?php echo esc_html__( 'Payload', 'elevenlabs-conversation-notifier' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( array_reverse( $logs ) as $log ) : ?>
							<tr>
								<td><?php echo esc_html( $log['time'] ); ?></td>
								<td><?php echo esc_html( $log['status'] ); ?></td>
								<td><textarea readonly rows="4" style="width:100%;"><?php echo esc_textarea( wp_json_encode( $log['payload'], JSON_PRETTY_PRINT ) ); ?></textarea></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	public function register_rest() {
		$cb = [ $this, 'handle_webhook' ];
		register_rest_route( self::REST_NS_ALIAS, self::REST_ROUTE, [ 'methods' => 'POST', 'callback' => $cb, 'permission_callback' => '__return_true' ] );
		register_rest_route( self::REST_NS_MAIN,  self::REST_ROUTE, [ 'methods' => 'POST', 'callback' => $cb, 'permission_callback' => '__return_true' ] );
	}

	/**
	 * Persist a short rolling buffer of webhook events.
	 */
	private function log_webhook_event( $status, $payload ) {
		$logs = get_option( self::LOG_OPT_KEY, [] );
		$logs[] = [
			'time'    => current_time( 'mysql' ),
			'status'  => $status ? 'success' : 'fail',
			'payload' => $payload,
		];
		if ( count( $logs ) > 50 ) {
			$logs = array_slice( $logs, -50 );
		}
		update_option( self::LOG_OPT_KEY, $logs );
	}

	public function handle_webhook( WP_REST_Request $request ) {
		$raw    = $request->get_body();
		$opts   = get_option( self::OPT_KEY, [] );
		$secret = $opts['shared_secret'] ?? '';

		// --- HMAC verification (only if a shared secret is configured) ---
		if ( ! empty( $secret ) ) {
			$header          = $request->get_header( 'elevenlabs-signature' );
			$expected_plain  = hash_hmac( 'sha256', $raw, $secret );
			$expected_sha256 = 'sha256=' . $expected_plain;
			$valid           = hash_equals( $expected_plain, (string) $header ) || hash_equals( $expected_sha256, (string) $header );

			if ( ! $valid ) {
				$this->log_webhook_event( false, [ 'error' => 'invalid_signature', 'raw' => $raw ] );
				return new WP_REST_Response( [ 'ok' => false, 'error' => 'invalid_signature' ], 401 );
			}
		}

		// --- Token verification when HMAC is not in use ---
		if ( empty( $secret ) ) {
			$expected = $opts['inbound_token'] ?? '';

			$got = $request->get_param( 'el_token' );
			$got = is_string( $got ) ? sanitize_text_field( wp_unslash( $got ) ) : '';

			if ( ! $got ) {
				$got = (string) $request->get_header( 'x-el-token' );
				$got = sanitize_text_field( $got );
			}

			if ( ! $expected || ! hash_equals( (string) $expected, (string) $got ) ) {
				$this->log_webhook_event( false, [ 'error' => 'missing_or_bad_token' ] );
				return new WP_REST_Response( [ 'ok' => false, 'error' => 'missing_or_bad_token' ], 403 );
			}
		}

		// --- Simple IP rate limit: 20 hits per 5 minutes per IP ---
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0.0.0.0';
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ip = '0.0.0.0';
		}
		$key    = 'el_notifier_rl_' . md5( $ip );
		$window = 5 * MINUTE_IN_SECONDS;
		$limit  = 20;
		$hits   = (int) get_transient( $key );
		$hits++;
		if ( $hits === 1 ) {
			set_transient( $key, 1, $window );
		} else {
			set_transient( $key, $hits, $window );
		}
		if ( $hits > $limit ) {
			$this->log_webhook_event( false, [ 'error' => 'rate_limited', 'ip' => $ip, 'hits' => $hits ] );
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'rate_limited' ], 429 );
		}

		// --- Parse payload & build email ---
		$payload = json_decode( $raw, true ) ?: [];
		$data    = $payload['data'] ?? [];

		$status      = $data['status'] ?? 'unknown';
		$agent_id    = $data['agent_id'] ?? '';
		$conv_id     = $data['conversation_id'] ?? '';
		$duration    = $data['metadata']['call_duration_secs'] ?? '';
		$ended_at    = $data['conversation_initiation_client_data']['dynamic_variables']['system__time'] ?? current_time( 'mysql' );
		$summary     = $data['analysis']['transcript_summary'] ?? '';
		$title       = $data['analysis']['call_summary_title'] ?? '';
		$term_reason = $data['metadata']['termination_reason'] ?? '';
		$error       = $data['metadata']['error']['reason'] ?? '';
		$transcript  = $data['transcript'] ?? [];

		$lines = [];
		$lines[] = "ElevenLabs Agent Conversation Summary";
		$lines[] = "";
		$lines[] = "Status: $status";
		$lines[] = "Agent ID: $agent_id";
		$lines[] = "Ended: $ended_at";
		$lines[] = "Duration: " . ( $duration !== '' ? "{$duration} seconds" : 'n/a' );
		if ( $summary )     $lines[] = "Summary: $summary";
		if ( $title )       $lines[] = "Title: $title";
		if ( $term_reason ) $lines[] = "Termination Reason: $term_reason";
		if ( $error )       $lines[] = "Error: $error";
		$lines[] = "";
		$lines[] = "Conversation ID: " . ( $conv_id ?: 'n/a' );
		$lines[] = "";

		if ( ! empty( $transcript ) ) {
			$lines[] = "---";
			$lines[] = "Transcript:";
			foreach ( $transcript as $t ) {
				$role = ucfirst( $t['role'] ?? 'unknown' );
				$msg  = $t['message'] ?? '';
				if ( $msg !== '' ) {
					$lines[] = "$role: $msg";
				}
			}
		}

		if ( ! empty( $opts['send_raw'] ) ) {
			$lines[] = "";
			$lines[] = "Raw payload:";
			$lines[] = wp_json_encode( $payload, JSON_PRETTY_PRINT );
		}

		$to           = $opts['recipient_email'] ?? get_option( 'admin_email' );
		$email_body   = implode( "\n", $lines );
		$email_subject= 'ElevenLabs Conversation — ' . ( $title ?: ( $conv_id ?: 'Update' ) );
		$headers      = [ 'Content-Type: text/plain; charset=UTF-8' ];

		// Filters to allow a Pro add-on to modify delivery (HTML, attachments, etc.)
		$email_subject = apply_filters( 'el_notifier_email_subject', $email_subject, $payload );
		$email_body    = apply_filters( 'el_notifier_email_body_text', $email_body, $payload );
		$is_html       = apply_filters( 'el_notifier_email_is_html', false, $payload );
		if ( $is_html ) {
			$headers = [ 'Content-Type: text/html; charset=UTF-8' ];
		}
		$headers     = apply_filters( 'el_notifier_email_headers', $headers, $payload );
		$attachments = apply_filters( 'el_notifier_email_attachments', [], $payload );

		$sent = wp_mail( $to, $email_subject, $email_body, $headers, $attachments );

		$this->log_webhook_event( $sent, $payload );

		return new WP_REST_Response( [ 'ok' => (bool) $sent, 'delivered_to' => $to ], $sent ? 200 : 500 );
	}

	private function compile_subject( $tpl, array $ctx ) {
		return strtr( $tpl, [
			'{{conversation_id}}' => $ctx['conversation_id'] ?? '',
			'{{agent_name}}'      => $ctx['agent_name'] ?? '',
			'{{ended_at}}'        => $ctx['ended_at'] ?? '',
			'{{user_name}}'       => $ctx['user_name'] ?? '',
			'{{user_email}}'      => $ctx['user_email'] ?? '',
		] );
	}

	public function handle_test_email() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'elevenlabs-conversation-notifier' ) );
		}
		check_admin_referer( 'el_send_test_email' );

		$opts        = get_option( self::OPT_KEY, [] );
		// Sanitize the POSTed value first to satisfy PHPCS, then validate with is_email().
		$email_input = isset( $_POST['test_email_to'] ) ? sanitize_email( wp_unslash( $_POST['test_email_to'] ) ) : '';
		$to          = is_email( $email_input )
			? $email_input
			: ( $opts['recipient_email'] ?? get_option( 'admin_email' ) );

		$ctx = [
			'conversation_id' => 'TEST-' . substr( wp_generate_password( 8, false ), 0, 8 ),
			'agent_name'      => 'Test Agent',
			'ended_at'        => current_time( 'mysql' ),
			'user_name'       => 'Test User',
			'user_email'      => $to,
		];

		$subject = $this->compile_subject( $opts['subject_tpl'] ?? 'ElevenLabs conversation ended — {{conversation_id}}', $ctx );

		$lines = [
			"This is a test email from ElevenLabs Conversation Notifier.",
			"Agent: {$ctx['agent_name']}",
			"Ended: {$ctx['ended_at']}",
			"User: {$ctx['user_name']} <{$ctx['user_email']}>",
			"",
			"Conversation ID: {$ctx['conversation_id']}",
		];

		if ( ! empty( $opts['send_raw'] ) ) {
			$lines[] = '';
			$lines[] = 'Raw payload:';
			$lines[] = wp_json_encode( [ 'id' => $ctx['conversation_id'] ], JSON_PRETTY_PRINT );
		}

		$sent = wp_mail( $to, $subject, implode( "\n", $lines ), [ 'Content-Type: text/plain; charset=UTF-8' ] );

		$nonce = wp_create_nonce( 'el_test_result' );
		wp_safe_redirect( add_query_arg(
			[
				'page'     => 'el-conversation-notifier',
				'el_test'  => $sent ? 'ok' : 'fail',
				'_wpnonce' => $nonce,
			],
			admin_url( 'options-general.php' )
		) );
		exit;
	}

	public function handle_rotate_token() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized', 'elevenlabs-conversation-notifier' ) );
		}
		check_admin_referer( 'el_rotate_token' );

		$opts = get_option( self::OPT_KEY, [] );
		$opts['inbound_token'] = wp_generate_password( 24, false, false );
		update_option( self::OPT_KEY, $opts );

		$nonce = wp_create_nonce( 'el_rotated_notice' );
		wp_safe_redirect( add_query_arg(
			[
				'page'         => 'el-conversation-notifier',
				'el_rotated'   => '1',
				'_wpnonce_rot' => $nonce,
			],
			admin_url( 'options-general.php' )
		) );
		exit;
	}
}

new EL_Conversation_Notifier();

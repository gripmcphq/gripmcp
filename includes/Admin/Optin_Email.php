<?php
/**
 * The email field on Freemius's opt-in screen.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the person opting in choose the email that updates go to.
 *
 * Freemius fills its opt-in form with the signed-in WordPress account's
 * email. On a site where the owner shares a login, or made an account for
 * someone else, that may not be the person reading the screen. This adds a
 * field, filled in with that same email, and copies what is typed into
 * Freemius's own `user_email` input when Allow & Continue is pressed.
 *
 * It uses only the SDK's documented filters and actions; nothing in
 * vendor/freemius/ is changed. Consent is unchanged: nothing is sent before
 * the button, and Skip still sends nothing. GripMCP stores nothing itself.
 *
 * The field shows only where Freemius posts the form's email: a single site's
 * opt-in. Where it posts none (an opt-in with the email of a Freemius account
 * this site already has), the screen says which email that is and where to
 * change it. A licence activation or a network-wide opt-in, which take the
 * email elsewhere, are left as they are. Without the script the field stays
 * hidden and the opt-in works as Freemius's does. If a later SDK renames the
 * input, the script finds nothing to copy into and leaves the form alone.
 */
final class Optin_Email {

	/**
	 * Attach to Freemius. Without the SDK there is no opt-in screen.
	 */
	public static function register(): void {
		if ( ! function_exists( 'gripmcp_fs' ) ) {
			return;
		}

		$fs = gripmcp_fs();

		if ( ! is_object( $fs ) || ! method_exists( $fs, 'add_filter' ) || ! method_exists( $fs, 'add_action' ) ) {
			return;
		}

		$fs->add_filter( 'connect_message', array( self::class, 'message' ) );
		$fs->add_filter( 'pending_activation_message', array( self::class, 'pending_message' ) );
		$fs->add_action( 'connect/after_message', array( self::class, 'field' ) );
	}

	/**
	 * Freemius's connect_message filter: what opting in means, in plain words.
	 * Freemius prints the value as HTML, so it is escaped here.
	 *
	 * @param mixed $message Freemius's message.
	 */
	public static function message( $message ): string {
		return esc_html__( 'Get emails about GripMCP security and feature updates, tips, and occasional offers. Opting in also shares basic info about your site, so we can keep GripMCP compatible with it.', 'gripmcp' );
	}

	/**
	 * Freemius's pending_activation_message filter. Freemius names the
	 * WordPress account's email here, which is not the one the confirmation
	 * went to when the person typed another, so this names none.
	 *
	 * @param mixed $message Freemius's message.
	 */
	public static function pending_message( $message ): string {
		return esc_html__( 'Thanks! A confirmation email for GripMCP was sent to the email address used to opt in. Click the button in that email to complete the opt-in.', 'gripmcp' );
	}

	/**
	 * Freemius's connect/after_message action: the field, under the message.
	 * Both versions are printed hidden; the script shows the one that fits the
	 * form Freemius printed below.
	 *
	 * @param mixed $state Freemius's $activation_state array.
	 */
	public static function field( $state = array() ): void {
		$state = is_array( $state ) ? $state : array();

		if ( ! empty( $state['is_license_activation'] ) || ! empty( $state['is_pending_activation'] ) || ! empty( $state['is_network_level_activation'] ) ) {
			return;
		}

		$user  = wp_get_current_user();
		$email = $user instanceof \WP_User ? (string) $user->user_email : '';

		wp_enqueue_style( 'gripmcp-optin-email', GRIPMCP_URL . 'assets/css/optin-email.css', array(), \GripMCP\Transport\Page_Assets::version( 'assets/css/optin-email.css' ) );
		wp_enqueue_script( 'gripmcp-optin-email', GRIPMCP_URL . 'assets/js/optin-email.js', array(), \GripMCP\Transport\Page_Assets::version( 'assets/js/optin-email.js' ), true );
		wp_localize_script(
			'gripmcp-optin-email',
			'gripmcpOptinEmail',
			array(
				'invalid' => __( 'Enter a valid email address, such as name@example.com.', 'gripmcp' ),
			)
		);
		?>
		<div class="gripmcp-optin-email" id="gripmcp-optin-email" hidden>
			<label for="gripmcp-optin-email-input"><?php esc_html_e( 'Send GripMCP updates to', 'gripmcp' ); ?></label>
			<input type="email" id="gripmcp-optin-email-input" value="<?php echo esc_attr( $email ); ?>" maxlength="100" autocomplete="email" spellcheck="false" aria-describedby="gripmcp-optin-email-hint" />
			<p class="gripmcp-optin-email-hint" id="gripmcp-optin-email-hint"><?php esc_html_e( 'Filled in from this WordPress account. If this isn\'t your email, enter your own.', 'gripmcp' ); ?></p>
			<p class="gripmcp-optin-email-error" id="gripmcp-optin-email-error" role="alert" hidden></p>
		</div>
		<div class="gripmcp-optin-email" id="gripmcp-optin-email-existing" hidden>
			<p class="gripmcp-optin-email-hint">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: an email address. */
						__( 'Updates will go to %s, the email this site already uses with Freemius. To use another, opt in and then choose Edit email on GripMCP\'s Account page.', 'gripmcp' ),
						$email
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}

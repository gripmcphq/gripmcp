<?php
/**
 * GripMCP's look on Freemius's Account, Contact Us and Pricing screens.
 *
 * Freemius renders these pages from its own templates. Its templates/account.php
 * and templates/contact.php filters hand over the finished HTML, which this
 * class wraps in GripMCP's header (and, on Contact Us, a column on support for
 * this plan); assets/css/freemius-screens.css restyles what Freemius draws.
 * On Pricing (templates/pricing.php) it only adds a short intro above the plans.
 * Nothing in vendor/freemius/ is changed, so SDK updates keep the look. The
 * contact form itself is Freemius's page in a frame from their domain, which
 * no stylesheet here can reach; only the card around it is GripMCP's.
 *
 * @package GripMCP
 */

declare( strict_types=1 );

namespace GripMCP\Admin;

use GripMCP\Licensing\Plans;
use GripMCP\Transport\Page_Assets;

defined( 'ABSPATH' ) || exit;

final class Freemius_Screens {

	/** Freemius's page slugs under the GripMCP menu. */
	private const ACCOUNT_PAGE = 'gripmcp-account';
	private const CONTACT_PAGE = 'gripmcp-contact';
	private const PRICING_PAGE = 'gripmcp-pricing';

	/**
	 * Attach to Freemius and to wp-admin. Without the SDK (a development copy,
	 * or a site that never loaded it) there are no such pages, and nothing is
	 * added.
	 */
	public static function register(): void {
		if ( ! function_exists( 'gripmcp_fs' ) ) {
			return;
		}

		$fs = gripmcp_fs();

		if ( ! is_object( $fs ) || ! method_exists( $fs, 'add_filter' ) ) {
			return;
		}

		$fs->add_filter( 'templates/account.php', array( self::class, 'wrap_account' ) );
		$fs->add_filter( 'templates/contact.php', array( self::class, 'wrap_contact' ) );
		$fs->add_filter( 'templates/pricing.php', array( self::class, 'wrap_pricing' ) );

		// Freemius's own tab bar would name the page a second time under
		// GripMCP's header. Its other tabs (Upgrade, Free Trial) only repeat
		// the Change Plan button and the Pricing menu item.
		$fs->add_filter( 'hide_account_tabs', '__return_true' );

		// Freemius's own notices (a licence activated, a connection problem,
		// a plan change) appear where GripMCP's do, not across wp-admin.
		$fs->add_filter( 'show_admin_notice', array( self::class, 'show_notice' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_action( 'admin_init', array( self::class, 'pricing_site_count' ) );
	}

	/**
	 * Freemius's show_admin_notice filter: its notices for GripMCP appear on
	 * the Plugins screen and on GripMCP's own screens only, like GripMCP's
	 * own notices (WordPress.org guideline 11). A sticky one stays until it
	 * is dismissed, so it shows the next time one of those screens opens.
	 *
	 * @param mixed $show Whether Freemius would show the notice.
	 * @return mixed
	 */
	public static function show_notice( $show ) {
		if ( true !== $show ) {
			return $show;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = null !== $screen ? (string) $screen->id : '';

		return in_array( $id, array( 'plugins', 'plugins-network' ), true ) || false !== strpos( $id, 'gripmcp' );
	}

	/**
	 * Open Pricing at the licence's site count. Freemius's pricing app marks
	 * the site's own plan "Your Plan" only when the page's `licenses` matches
	 * the licence's quota, and takes 1 when the URL has none. GripMCP's plans
	 * are 5, 25 and 50 sites, so without this a licensed site sees Downgrade
	 * on its own plan. The pricing template passes $_GET through to
	 * the app, so one redirect covers every link to the page.
	 */
	public static function pricing_site_count(): void {
		// Only a page view: a form sent to the page keeps its data.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing on an admin page.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( 'GET' !== $method || self::PRICING_PAGE !== $page || isset( $_GET['licenses'] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$fs = gripmcp_fs();

		if ( ! is_object( $fs ) || ! method_exists( $fs, '_get_license' ) ) {
			return;
		}

		// An internal Freemius method: if it changes or fails, Pricing opens
		// as Freemius would open it.
		try {
			$license = $fs->_get_license();
		} catch ( \Throwable $e ) {
			return;
		}

		$quota = is_object( $license ) && isset( $license->quota ) ? (int) $license->quota : 0;

		// No licence (Explorer) or an unlimited one: Freemius's default fits.
		if ( $quota < 1 ) {
			return;
		}

		wp_safe_redirect( add_query_arg( 'licenses', $quota ) );
		exit;
	}

	/**
	 * The plan of a paid licence this site holds while the copy running is
	 * the free one, or '' otherwise. That is a buyer between paying from
	 * inside the free plugin and installing the paid version, when Freemius
	 * shows the licence's plan and GripMCP, which has no paid tools in this
	 * copy, runs as Explorer. Only screen text reads it; it turns nothing
	 * on. A plan name GripMCP does not know counts as none.
	 */
	public static function free_copy_licence(): string {
		if ( Plans::is_paid_version() || ! function_exists( 'gripmcp_fs' ) ) {
			return '';
		}

		$fs = gripmcp_fs();

		if ( ! is_object( $fs ) || ! method_exists( $fs, 'is_premium' ) || ! method_exists( $fs, 'is_paying' ) || ! method_exists( $fs, 'get_plan_name' ) ) {
			return '';
		}

		try {
			if ( $fs->is_premium() || ! $fs->is_paying() ) {
				return '';
			}
			$plan = (string) $fs->get_plan_name();
		} catch ( \Throwable $e ) {
			return '';
		}

		return in_array( $plan, array( Plans::CREATOR, Plans::OPERATOR, Plans::FLEET ), true ) ? $plan : '';
	}

	/**
	 * The line for a site whose licence the free copy cannot use: what it
	 * runs as, and where the paid version comes from. On the Account page
	 * Freemius's download button is just below it; elsewhere it links there.
	 *
	 * @param string $licence    The licence's plan.
	 * @param bool   $on_account Whether this is the Account page.
	 */
	public static function free_copy_notice( string $licence, bool $on_account ): void {
		$label = Plans::label( $licence );
		$url   = $on_account ? '' : Plans::account_url();
		?>
		<p class="gripmcp-inline-warning gripmcp-free-copy-notice">
			<span class="dashicons dashicons-info" aria-hidden="true"></span>
			<span>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: plan name, e.g. "Fleet". */
						__( 'This site has a GripMCP %s licence, but the copy installed is the free one, so it works as Explorer. Install the paid version to use your plan.', 'gripmcp' ),
						$label
					)
				);
				?>
				<?php if ( $on_account ) : ?>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: plan name, e.g. "Fleet". */
							__( 'Download the %s version below.', 'gripmcp' ),
							$label
						)
					);
					?>
				<?php elseif ( '' !== $url ) : ?>
					<a href="<?php echo esc_url( $url ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: plan name, e.g. "Fleet". */
								__( 'Download the %s version on your Account page', 'gripmcp' ),
								$label
							)
						);
						?>
					</a>
				<?php endif; ?>
			</span>
		</p>
		<?php
	}

	/**
	 * GripMCP's admin styles plus the Freemius overrides, on these two pages
	 * only. The hook ends in the page slug whatever the menu's translated
	 * title makes of its start.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_assets( string $hook ): void {
		if ( self::ends_with( $hook, '_page_' . self::PRICING_PAGE ) ) {
			// The intro above the plans only; the plans are Freemius's app,
			// styled by assets/css/freemius-pricing.css.
			wp_enqueue_style( 'gripmcp-admin', GRIPMCP_URL . 'assets/css/admin.css', array(), Page_Assets::version( 'assets/css/admin.css' ) );
			wp_enqueue_style( 'gripmcp-freemius-screens', GRIPMCP_URL . 'assets/css/freemius-screens.css', array( 'gripmcp-admin' ), Page_Assets::version( 'assets/css/freemius-screens.css' ) );
			return;
		}

		if ( ! self::ends_with( $hook, '_page_' . self::ACCOUNT_PAGE ) && ! self::ends_with( $hook, '_page_' . self::CONTACT_PAGE ) ) {
			return;
		}

		wp_enqueue_style( 'gripmcp-admin', GRIPMCP_URL . 'assets/css/admin.css', array(), Page_Assets::version( 'assets/css/admin.css' ) );
		wp_enqueue_style( 'gripmcp-freemius-screens', GRIPMCP_URL . 'assets/css/freemius-screens.css', array( 'gripmcp-admin' ), Page_Assets::version( 'assets/css/freemius-screens.css' ) );
		wp_enqueue_script( 'gripmcp-freemius-screens', GRIPMCP_URL . 'assets/js/freemius-screens.js', array(), Page_Assets::version( 'assets/js/freemius-screens.js' ), true );
		wp_localize_script(
			'gripmcp-freemius-screens',
			'gripmcpFreemiusScreens',
			array(
				'show' => __( 'Show technical details', 'gripmcp' ),
				'hide' => __( 'Hide technical details', 'gripmcp' ),
			)
		);
	}

	/**
	 * The Account page: GripMCP's header over Freemius's account details,
	 * sites, billing and payments.
	 *
	 * @param string $html Freemius's rendered account page.
	 */
	public static function wrap_account( $html ): string {
		ob_start();
		?>
		<div class="gripmcp-wrap gripmcp-fs-screen gripmcp-fs-account">
			<?php
			self::header(
				__( 'Account', 'gripmcp' ),
				__( 'Your GripMCP plan, licence, sites and invoices.', 'gripmcp' )
			);

			$gripmcp_licence = self::free_copy_licence();
			if ( '' !== $gripmcp_licence ) {
				self::free_copy_notice( $gripmcp_licence, true );
			}
			?>
		<?php
		// Freemius's page goes in as the SDK rendered it, and the SDK prints
		// the whole: it holds forms and scripts that wp_kses() would strip.
		return (string) ob_get_clean() . self::without_install_keys( (string) $html ) . '</div>';
	}

	/**
	 * Drop the install's Public Key and Secret Key rows from Freemius's page.
	 *
	 * The SDK signs its own requests with them and never needs the owner to
	 * copy them; support finds an install by its Site ID, email or address.
	 * Removing the rows here, not hiding them with CSS, keeps the unmasked
	 * secret (Freemius prints it in a hidden input for its Show button) out
	 * of the page. Both places the SDK prints them are covered: the account
	 * details table (rows classed fs-field-site_public_key / _secret_key) and
	 * each site's table in the network Sites list (rows between its
	 * "<!-- Public Key -->" and "<!--/ Public Key -->" comments). The row
	 * count drops by two, so Freemius's alternate striping keeps its rhythm.
	 * If the SDK's markup changes, nothing matches and the page is unchanged.
	 *
	 * @param string $html Freemius's rendered account page.
	 */
	private static function without_install_keys( string $html ): string {
		$stripped = preg_replace(
			array(
				'#<tr class="fs-field-site_(?:public|secret)_key(?: alternate)?">.*?</tr>#s',
				'#<!-- (Public|Secret) Key -->.*?<!--/ \1 Key -->#s',
			),
			'',
			$html
		);

		return is_string( $stripped ) ? $stripped : $html;
	}

	/**
	 * The Contact Us page: GripMCP's header, Freemius's form in a card, and
	 * beside it what support this plan includes and what helps an answer.
	 *
	 * @param string $html Freemius's rendered contact page.
	 */
	public static function wrap_contact( $html ): string {
		$plan = Plans::current();
		// Report a problem is the first card on the settings screen's Activity
		// tab, which ?tab= opens.
		$report_url = admin_url( 'admin.php?page=gripmcp&tab=activity#gripmcp-support' );

		ob_start();
		?>
		<div class="gripmcp-wrap gripmcp-fs-screen gripmcp-fs-contact">
			<?php
			self::header(
				__( 'Contact us', 'gripmcp' ),
				__( 'Questions, problems and billing. A person on the GripMCP team reads every message.', 'gripmcp' )
			);
			?>
			<div class="gripmcp-fs-contact-grid">
				<div class="gripmcp-fs-contact-form">
		<?php
		// Freemius's form goes in as the SDK rendered it (see wrap_account()).
		$before = (string) ob_get_clean();
		ob_start();
		?>
				</div>
				<aside class="gripmcp-fs-contact-aside">
					<div class="gripmcp-card gripmcp-card-pad">
						<p class="gripmcp-eyebrow"><?php esc_html_e( 'Support on your plan', 'gripmcp' ); ?></p>
						<p class="gripmcp-fs-aside-lead">
							<span class="gripmcp-chip"><?php echo esc_html( Plans::label( $plan ) ); ?></span>
						</p>
						<p class="gripmcp-fs-aside-text"><?php echo esc_html( self::support_line( $plan ) ); ?></p>
						<?php if ( Plans::EXPLORER === $plan && Support_Report::uses_forum() ) : ?>
							<p class="gripmcp-fs-aside-text"><a href="<?php echo esc_url( Support_Report::FORUM_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the support forum', 'gripmcp' ); ?></a></p>
						<?php endif; ?>
						<p class="gripmcp-fs-aside-text gripmcp-fs-aside-muted"><?php esc_html_e( 'We reply to the email address you enter in the form.', 'gripmcp' ); ?></p>
					</div>
					<div class="gripmcp-card gripmcp-card-pad">
						<p class="gripmcp-eyebrow"><?php esc_html_e( 'Reporting a problem?', 'gripmcp' ); ?></p>
						<ul class="gripmcp-fs-aside-list">
							<li><?php esc_html_e( 'What you asked your assistant to do', 'gripmcp' ); ?></li>
							<li><?php esc_html_e( 'What happened instead, with any message it showed', 'gripmcp' ); ?></li>
							<li><?php esc_html_e( 'Which app you use: Claude, ChatGPT, Cursor or another', 'gripmcp' ); ?></li>
						</ul>
						<p class="gripmcp-fs-aside-text">
							<?php esc_html_e( 'Report a problem, on the Activity tab, writes up your versions, settings and recent errors for you to paste in.', 'gripmcp' ); ?>
						</p>
						<a class="gripmcp-button-quiet gripmcp-fs-aside-button" href="<?php echo esc_url( $report_url ); ?>"><?php esc_html_e( 'Open Report a problem', 'gripmcp' ); ?></a>
					</div>
				</aside>
			</div>
		</div>
		<?php
		return $before . (string) $html . (string) ob_get_clean();
	}

	/**
	 * The Pricing page: above Freemius's plan cards, what GripMCP does and,
	 * in a line each, what the plans add (the paid version describes every
	 * plan; the plugin from WordPress.org describes Explorer only). The cards
	 * list features; this is the part a visitor needs first. Checkout, which
	 * Freemius renders from another template, is left alone.
	 *
	 * @param string $html Freemius's rendered pricing page.
	 */
	public static function wrap_pricing( $html ): string {
		$current = Plans::current();
		// A licence the free copy cannot use: Freemius's plans below mark
		// its plan as the site's, so this list does too, and says which one
		// runs.
		$licence = self::free_copy_licence();
		$yours   = '' !== $licence ? $licence : $current;

		// The plugin from WordPress.org has a line for Explorer only, so it
		// shows the plans it can name (the site's own, and a licence's) and
		// leaves the rest to Freemius's cards below rather than show empty
		// boxes. The paid version has a line for every plan.
		$plans = array();
		foreach ( array( Plans::EXPLORER, Plans::CREATOR, Plans::OPERATOR, Plans::FLEET ) as $gripmcp_plan ) {
			$gripmcp_line = self::plan_line( $gripmcp_plan );
			if ( '' !== $gripmcp_line || $gripmcp_plan === $current || $gripmcp_plan === $licence ) {
				$plans[ $gripmcp_plan ] = $gripmcp_line;
			}
		}

		ob_start();
		?>
		<div class="gripmcp-wrap gripmcp-fs-pricing-intro">
			<div class="gripmcp-card gripmcp-card-pad">
				<p class="gripmcp-eyebrow"><?php esc_html_e( 'What GripMCP does', 'gripmcp' ); ?></p>
				<p class="gripmcp-fs-pricing-lead"><?php esc_html_e( 'GripMCP lets Claude, ChatGPT, Cursor and other AI assistants work on this WordPress site for you. Ask in plain words, and your assistant writes and edits content, manages media, reads settings and checks the site\'s health. Risky changes can wait for your approval in WordPress.', 'gripmcp' ); ?></p>
				<?php
				if ( '' !== $licence ) {
					self::free_copy_notice( $licence, false );
				}
				?>
				<ul class="gripmcp-fs-pricing-plans<?php echo count( $plans ) < 4 ? ' is-short' : ''; ?>">
					<?php foreach ( $plans as $gripmcp_plan => $gripmcp_line ) : ?>
						<li class="<?php echo $gripmcp_plan === $yours ? 'is-current' : ''; ?>">
							<p class="gripmcp-fs-pricing-plan">
								<?php echo esc_html( Plans::label( $gripmcp_plan ) ); ?>
								<?php if ( Plans::EXPLORER === $gripmcp_plan ) : ?>
									<span class="gripmcp-fs-pricing-free"><?php esc_html_e( 'Free', 'gripmcp' ); ?></span>
								<?php endif; ?>
								<?php if ( '' !== $licence && $gripmcp_plan === $licence ) : ?>
									<span class="gripmcp-chip gripmcp-chip-ok"><?php esc_html_e( 'Your licence', 'gripmcp' ); ?></span>
								<?php elseif ( '' !== $licence && $gripmcp_plan === $current ) : ?>
									<span class="gripmcp-chip"><?php esc_html_e( 'Running now', 'gripmcp' ); ?></span>
								<?php elseif ( $gripmcp_plan === $current ) : ?>
									<span class="gripmcp-chip gripmcp-chip-ok"><?php esc_html_e( 'Your plan', 'gripmcp' ); ?></span>
								<?php endif; ?>
							</p>
							<?php if ( '' !== $gripmcp_line ) : ?>
								<p class="gripmcp-sub"><?php echo esc_html( $gripmcp_line ); ?></p>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
		// Freemius's plan cards go in as the SDK rendered them (see wrap_account()).
		return (string) ob_get_clean() . (string) $html;
	}

	/**
	 * What a plan includes (Explorer) or adds over the one below, in a line,
	 * or ''. Plans::highlights() has the same in more detail.
	 *
	 * @param string $plan Plan id.
	 */
	private static function plan_line( string $plan ): string {
		$line = in_array( $plan, array( Plans::CREATOR, Plans::OPERATOR, Plans::FLEET ), true )
			? ''
			: __( 'Posts, pages, media, menus, comments, reading WordPress\'s settings and site health.', 'gripmcp' );

		/**
		 * Filter the line under a plan's name on the Upgrade page. The plugin
		 * from WordPress.org describes only Explorer, and leaves the paid plans
		 * to the plan cards below; the paid version describes each.
		 *
		 * @param string $line Line, or '' for none.
		 * @param string $plan Plan id.
		 */
		return (string) apply_filters( 'gripmcp/plan_line', $line, $plan );
	}

	/**
	 * GripMCP's header, as on the settings screen: the mark, the page's name
	 * with the plan, a line on what the page is for, and the way back.
	 *
	 * @param string $title Page name.
	 * @param string $tag   One line on what the page holds.
	 */
	private static function header( string $title, string $tag ): void {
		$settings_url = admin_url( 'admin.php?page=gripmcp' );
		?>
		<h1 class="screen-reader-text"><?php echo esc_html( $title ); ?></h1>
		<div class="gripmcp-header">
			<div class="gripmcp-header-rail"></div>
			<div class="gripmcp-header-body">
				<img class="gripmcp-header-mark" src="<?php echo esc_url( GRIPMCP_URL . 'assets/img/gripmcp-icon.svg' ); ?>" alt="" width="34" height="34" />
				<div>
					<p class="gripmcp-header-name">
						<?php echo esc_html( $title ); ?>
						<span class="gripmcp-chip"><?php echo esc_html( Plans::label( Plans::current() ) ); ?></span>
					</p>
					<p class="gripmcp-header-tag"><?php echo esc_html( $tag ); ?></p>
				</div>
				<span class="gripmcp-header-spacer"></span>
				<a class="gripmcp-button-quiet" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'GripMCP settings', 'gripmcp' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * The support a plan comes with, in one line.
	 *
	 * @param string $plan Plan id.
	 */
	private static function support_line( string $plan ): string {
		switch ( $plan ) {
			case Plans::CREATOR:
				return __( 'Email support. We answer within 48 hours.', 'gripmcp' );
			case Plans::OPERATOR:
				return __( 'Priority email support. We answer within 24 hours.', 'gripmcp' );
			case Plans::FLEET:
				return __( 'Priority support.', 'gripmcp' );
			default:
				// The forum is for the free plugin from WordPress.org; this
				// version without a licence is answered here.
				return Support_Report::uses_forum()
					? __( 'Explorer is supported on the community forum on WordPress.org. Billing and licence questions are welcome here.', 'gripmcp' )
					: __( 'Write to us with this form and we answer by email. Billing and licence questions are welcome too.', 'gripmcp' );
		}
	}

	/**
	 * Whether a string ends with another (str_ends_with() is PHP 8).
	 *
	 * @param string $haystack String to look in.
	 * @param string $needle   Ending to look for.
	 */
	private static function ends_with( string $haystack, string $needle ): bool {
		return '' !== $needle && substr( $haystack, -strlen( $needle ) ) === $needle;
	}
}

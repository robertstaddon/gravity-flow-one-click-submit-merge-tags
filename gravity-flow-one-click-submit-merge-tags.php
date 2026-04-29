<?php
/**
 * Plugin Name:       Gravity Flow One-Click Submit Merge Tags
 * Plugin URI:        https://github.com/abundantdesigns/gravity-flow-one-click-submit-merge-tags
 * Description:       Adds {workflow_submit_url} and {workflow_submit_link} merge tags so Gravity Flow User Input steps can be completed by an assignee with a single click from an email or notification.
 * Version:           1.0.0
 * Requires at least: 5.0
 * Requires PHP:      7.4
 * Author:            Abundant Designs
 * Author URI:        https://www.abundantdesigns.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gravity-flow-one-click-submit-merge-tags
 *
 * @package AbundantDesigns\GravityFlowOneClickSubmit
 */

declare(strict_types=1);

namespace AbundantDesigns\GravityFlowOneClickSubmit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main plugin class.
 *
 * Registers the custom merge tags, replacement logic, the secure
 * one-click submission endpoint, and the success banner.
 */
final class Plugin {

	/**
	 * Plugin version.
	 */
	public const VERSION = '1.0.0';

	/**
	 * Bootstraps the plugin by registering its WordPress hooks.
	 */
	public static function init(): void {
		add_filter( 'gform_custom_merge_tags', [ __CLASS__, 'register_merge_tags' ], 10, 4 );
		add_filter( 'gform_replace_merge_tags', [ __CLASS__, 'replace_merge_tags' ], 10, 7 );
		add_action( 'template_redirect', [ __CLASS__, 'handle_one_click_submission' ] );
		add_action( 'wp_footer', [ __CLASS__, 'render_success_banner' ] );
	}

	/**
	 * Adds the plugin's custom merge tags to the Gravity Forms merge tag dropdown.
	 *
	 * @param array $merge_tags Existing merge tags.
	 * @return array
	 */
	public static function register_merge_tags( $merge_tags ): array {
		$merge_tags[] = [
			'label' => __( 'One-Click Submit URL (User Input)', 'gravity-flow-one-click-submit-merge-tags' ),
			'tag'   => '{workflow_submit_url}',
		];
		$merge_tags[] = [
			'label' => __( 'One-Click Submit Link (User Input)', 'gravity-flow-one-click-submit-merge-tags' ),
			'tag'   => '{workflow_submit_link}',
		];

		return $merge_tags;
	}

	/**
	 * Replaces {workflow_submit_url} / {workflow_submit_link} merge tags with
	 * a signed one-click submission URL or HTML link.
	 *
	 * Supported tag options:
	 *   {workflow_submit_url:page_id=42}
	 *   {workflow_submit_link:page_id=42 text="Approve Now"}
	 *
	 * @param string $text       The text containing the merge tags.
	 * @param array  $form       The current form.
	 * @param array  $entry      The current entry.
	 * @param bool   $url_encode Whether the merge-tag value should be URL-encoded.
	 * @return string
	 */
	public static function replace_merge_tags( $text, $form, $entry, $url_encode ): string {
		if ( strpos( (string) $text, '{workflow_submit_' ) === false ) {
			return (string) $text;
		}

		if ( empty( $entry ) || empty( $entry['id'] ) ) {
			return (string) preg_replace( '/{workflow_submit_(url|link)(?::[^}]*)?}/', '', (string) $text );
		}

		preg_match_all( '/{workflow_submit_(url|link)(?::([^}]*))?}/', (string) $text, $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			$full_tag       = $match[0];
			$type           = $match[1];
			$options_string = isset( $match[2] ) ? $match[2] : '';

			$attributes = shortcode_atts(
				[
					'page_id' => 0,
					'text'    => __( 'Submit Entry', 'gravity-flow-one-click-submit-merge-tags' ),
				],
				shortcode_parse_atts( $options_string ) ?: []
			);

			$url = self::build_submit_url( $entry, absint( $attributes['page_id'] ) );

			if ( empty( $url ) ) {
				$text = str_replace( $full_tag, '', $text );
				continue;
			}

			if ( 'link' === $type ) {
				$replacement = sprintf(
					'<a href="%s">%s</a>',
					esc_url( $url ),
					esc_html( $attributes['text'] )
				);
			} else {
				$replacement = $url_encode ? rawurlencode( $url ) : $url;
			}

			$text = str_replace( $full_tag, $replacement, $text );
		}

		return (string) $text;
	}

	/**
	 * Builds a signed one-click submission URL for the entry's current step.
	 *
	 * Returns an empty string if Gravity Flow is unavailable or the entry is
	 * not currently on a User Input step.
	 *
	 * @param array $entry   Gravity Forms entry array.
	 * @param int   $page_id Optional page to land on after submission.
	 * @return string
	 */
	public static function build_submit_url( array $entry, int $page_id = 0 ): string {
		if ( ! class_exists( '\Gravity_Flow_API' ) ) {
			return '';
		}

		$api  = new \Gravity_Flow_API( $entry['form_id'] );
		$step = $api->get_current_step( $entry );

		if ( ! $step || 'user_input' !== $step->get_type() ) {
			return '';
		}

		$entry_id = absint( $entry['id'] );
		$step_id  = (int) $step->get_id();
		$user_id  = absint( $entry['created_by'] );
		$base_url = ( $page_id > 0 && get_permalink( $page_id ) ) ? get_permalink( $page_id ) : home_url( '/' );

		return add_query_arg(
			[
				'gflow_submit' => $entry_id,
				'gflow_step'   => $step_id,
				'gflow_uid'    => $user_id,
				'gflow_page'   => $page_id,
				'gflow_token'  => self::hmac( $entry_id, $step_id, $user_id ),
			],
			$base_url
		);
	}

	/**
	 * Computes the HMAC token used to validate one-click submission URLs.
	 *
	 * The token is bound to the entry, the workflow step, and the user.
	 * Using wp_salt( 'auth' ) ensures the token is invalidated if WordPress
	 * salts are rotated.
	 *
	 * @param int $entry_id Entry ID.
	 * @param int $step_id  Workflow step ID.
	 * @param int $user_id  Assignee user ID.
	 * @return string
	 */
	public static function hmac( int $entry_id, int $step_id, int $user_id ): string {
		return hash_hmac( 'sha256', "{$entry_id}|{$step_id}|{$user_id}", wp_salt( 'auth' ) );
	}

	/**
	 * Handles the front-end one-click submission request.
	 *
	 * Validates the HMAC token, verifies the assignee, completes the user's
	 * portion of the step, and hands off to Gravity Flow to advance the
	 * workflow.
	 */
	public static function handle_one_click_submission(): void {
		if ( ! isset( $_GET['gflow_submit'], $_GET['gflow_step'], $_GET['gflow_uid'], $_GET['gflow_token'] ) ) {
			return;
		}

		$entry_id = absint( $_GET['gflow_submit'] );
		$step_id  = absint( $_GET['gflow_step'] );
		$user_id  = absint( $_GET['gflow_uid'] );
		$page_id  = isset( $_GET['gflow_page'] ) ? absint( $_GET['gflow_page'] ) : 0;
		$token    = sanitize_text_field( wp_unslash( $_GET['gflow_token'] ) );

		if ( ! hash_equals( self::hmac( $entry_id, $step_id, $user_id ), $token ) ) {
			wp_die(
				esc_html__( 'This link is invalid or has expired.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Invalid Link', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 403 ]
			);
		}

		if ( ! class_exists( '\Gravity_Flow_API' ) || ! class_exists( '\GFAPI' ) ) {
			wp_die(
				esc_html__( 'Required plugins are not active.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Error', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 500 ]
			);
		}

		$entry = \GFAPI::get_entry( $entry_id );
		if ( is_wp_error( $entry ) ) {
			wp_die(
				esc_html__( 'Entry not found.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Not Found', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 404 ]
			);
		}

		$api  = new \Gravity_Flow_API( $entry['form_id'] );
		$step = $api->get_current_step( $entry );

		if ( ! $step || (int) $step->get_id() !== $step_id ) {
			wp_die(
				esc_html__( 'This entry is no longer on this workflow step.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Step Changed', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 410 ]
			);
		}

		if ( 'user_input' !== $step->get_type() ) {
			wp_die(
				esc_html__( 'This step does not accept one-click submissions.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Invalid Step', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 400 ]
			);
		}

		$assignee = $step->get_assignee( 'user_id|' . $user_id );
		if ( ! $assignee ) {
			foreach ( $step->get_assignees() as $candidate ) {
				if ( (int) $candidate->get_id() === $user_id ) {
					$assignee = $candidate;
					break;
				}
			}
		}

		if ( ! $assignee ) {
			wp_die(
				esc_html__( 'You are not an assignee on this step.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Not Authorized', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 403 ]
			);
		}

		if ( 'complete' === $assignee->get_status() ) {
			wp_die(
				esc_html__( 'This step has already been submitted.', 'gravity-flow-one-click-submit-merge-tags' ),
				esc_html__( 'Already Submitted', 'gravity-flow-one-click-submit-merge-tags' ),
				[ 'response' => 410 ]
			);
		}

		if ( 'complete' === $step->get_status() ) {
			$step->update_step_status( 'pending' );
		}

		$step->update_user_status( $user_id, 'complete' );

		$user_data    = get_userdata( $user_id );
		$user_display = $user_data ? $user_data->display_name : sprintf( /* translators: %d: user ID */ __( 'User %d', 'gravity-flow-one-click-submit-merge-tags' ), $user_id );

		$step->add_note(
			sprintf(
				/* translators: 1: step name, 2: user display name */
				__( '%1$s: %2$s — submitted via one-click link.', 'gravity-flow-one-click-submit-merge-tags' ),
				$step->get_name(),
				$user_display
			),
			true
		);

		// Hand off to Gravity Flow's workflow processor — it handles end() and
		// the step transition internally. Calling end() ourselves would purge
		// assignee meta before process_workflow could evaluate the step.
		$form = \GFAPI::get_form( $entry['form_id'] );
		gravity_flow()->process_workflow( $form, $entry_id );

		$redirect_base = ( $page_id > 0 && get_permalink( $page_id ) ) ? get_permalink( $page_id ) : home_url( '/' );

		/**
		 * Filters the URL the user is redirected to after a successful
		 * one-click submission.
		 *
		 * @param string $redirect_url The default redirect URL.
		 * @param array  $entry        The Gravity Forms entry.
		 * @param object $step         The Gravity Flow step.
		 * @param int    $page_id      The optional landing page ID.
		 */
		$redirect_url = apply_filters(
			'gflow_submit_redirect_url',
			add_query_arg( 'gflow_submitted', '1', $redirect_base ),
			$entry,
			$step,
			$page_id
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Renders a transient success banner after a one-click submission redirect.
	 */
	public static function render_success_banner(): void {
		if ( ! isset( $_GET['gflow_submitted'] ) || '1' !== $_GET['gflow_submitted'] ) {
			return;
		}
		?>
		<div id="gflow-submit-banner" style="
			position:fixed; top:32px; left:50%; transform:translateX(-50%); z-index:999999;
			background:#46b450; color:#fff; padding:14px 28px; border-radius:6px;
			font:600 15px/1.4 -apple-system,BlinkMacSystemFont,sans-serif;
			box-shadow:0 4px 12px rgba(0,0,0,.15); cursor:pointer;
		">
			<?php esc_html_e( 'Entry submitted successfully — the workflow will now continue.', 'gravity-flow-one-click-submit-merge-tags' ); ?>
		</div>
		<script>
		(function(){
			var b = document.getElementById('gflow-submit-banner');
			if (!b) return;
			b.addEventListener('click', function(){ b.remove(); });
			setTimeout(function(){ if (b) b.style.opacity='0'; }, 4500);
			setTimeout(function(){ if (b) b.remove(); }, 5000);
		})();
		</script>
		<?php
	}
}

Plugin::init();

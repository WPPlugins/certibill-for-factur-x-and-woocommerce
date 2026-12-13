<?php
/**
 * WooCommerce Orders Table Column & Order Detail Meta Box (HPOS + Legacy Compatible).
 *
 * Displays EN 16931 compliance badges (Green / Orange / Red with error tooltips),
 * Factur-X document number, quick PDF/XML downloads, and manual Generate / Audit /
 * Resend Webhook actions on both the Orders list and the Order edit screen.
 *
 * @package CertiBill
 */

namespace CertiBill\Admin;

use CertiBill\Automation\WebhookDispatcher;
use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use CertiBill\Generator\ComplianceValidator;
use WC_Order;
use WC_Order_Refund;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the Factur-X compliance column to WooCommerce Orders and the Order detail metabox.
 */
final class OrderColumn {

	/**
	 * Column key in WooCommerce Orders table.
	 */
	public const COLUMN_KEY = 'certibill_facturx';

	/**
	 * Admin-post action for single order operations (audit, generate, regenerate, resend_webhook).
	 */
	public const ORDER_ACTION = 'certibill_order_action';

	/**
	 * Plugin orchestrator.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * HPOS order meta helper.
	 *
	 * @var OrderMeta
	 */
	private OrderMeta $order_meta;

	/**
	 * Compliance validator.
	 *
	 * @var ComplianceValidator
	 */
	private ComplianceValidator $validator;

	/**
	 * Webhook dispatcher.
	 *
	 * @var WebhookDispatcher
	 */
	private WebhookDispatcher $webhooks;

	/**
	 * Constructor.
	 *
	 * @param Plugin              $plugin     Plugin orchestrator.
	 * @param OrderMeta           $order_meta Order meta service.
	 * @param ComplianceValidator $validator  Compliance validator.
	 * @param WebhookDispatcher   $webhooks   Webhook dispatcher.
	 */
	public function __construct(
		Plugin $plugin,
		OrderMeta $order_meta,
		ComplianceValidator $validator,
		WebhookDispatcher $webhooks
	) {
		$this->plugin     = $plugin;
		$this->order_meta = $order_meta;
		$this->validator  = $validator;
		$this->webhooks   = $webhooks;
	}

	/**
	 * Registers HPOS and Legacy order table column hooks, order metabox, and action handler.
	 */
	public function register(): void {
		// HPOS WooCommerce Orders list table hooks.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'register_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_column_hpos' ), 20, 2 );

		// Legacy CPT shop_order list table hooks (still HPOS-safe via wc_get_order()).
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'register_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_legacy' ), 20, 2 );

		// Order detail screen Meta Box (supports both HPOS & Legacy screen IDs).
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );

		// Single-order quick action handler.
		add_action( 'admin_post_' . self::ORDER_ACTION, array( $this, 'handle_order_action' ) );

		// Action feedback admin notice.
		add_action( 'admin_notices', array( $this, 'render_action_notice' ) );
	}

	/**
	 * Inserts the Factur-X column right after order_total.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function register_column( array $columns ): array {
		$new_columns = array();
		$inserted    = false;

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;
			if ( 'order_total' === $key ) {
				$new_columns[ self::COLUMN_KEY ] = __( 'Factur-X / EN 16931', 'certibill-for-factur-x-and-woocommerce' );
				$inserted                        = true;
			}
		}

		if ( ! $inserted ) {
			$new_columns[ self::COLUMN_KEY ] = __( 'Factur-X / EN 16931', 'certibill-for-factur-x-and-woocommerce' );
		}

		return $new_columns;
	}

	/**
	 * Renders the column cell in HPOS Orders list.
	 *
	 * @param string   $column Column slug.
	 * @param WC_Order $order  Order object provided directly by HPOS.
	 */
	public function render_column_hpos( string $column, $order ): void {
		if ( self::COLUMN_KEY !== $column || ! $order instanceof WC_Order ) {
			return;
		}
		$this->render_column_content( $order );
	}

	/**
	 * Renders the column cell in Legacy shop_order list (uses wc_get_order(), never get_post_meta).
	 *
	 * @param string $column  Column slug.
	 * @param int    $post_id Order ID.
	 */
	public function render_column_legacy( string $column, int $post_id ): void {
		if ( self::COLUMN_KEY !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order instanceof WC_Order ) {
			$this->render_column_content( $order );
		}
	}

	/**
	 * Outputs compliance badge with error tooltip, document number, and quick PDF/XML links.
	 *
	 * @param WC_Order $order WooCommerce order.
	 */
	private function render_column_content( WC_Order $order ): void {
		$doc_number = $this->order_meta->get_document_number( $order );
		$has_doc    = $this->order_meta->has_document( $order );
		$compliance = $this->order_meta->get_compliance_result( $order );

		// Perform lightweight on-the-fly compliance check if order has never been audited yet.
		if ( OrderMeta::STATUS_PENDING === $compliance['status'] ) {
			$compliance = $this->validator->validate( $order );
		}

		echo '<div class="certibill-order-cell">';

		$this->render_compliance_badge( $compliance );

		if ( $has_doc ) {
			$pdf_url = $this->plugin->get_download_url( $order->get_id(), 'pdf' );
			$xml_url = $this->plugin->get_download_url( $order->get_id(), 'xml' );
			echo '<div class="certibill-order-cell__doc">';
			echo '<strong>' . esc_html( $doc_number ) . '</strong> ';
			echo '<a href="' . esc_url( $pdf_url ) . '" class="certibill-dl-link" title="' . esc_attr__( 'Download Factur-X PDF/A-3', 'certibill-for-factur-x-and-woocommerce' ) . '">PDF</a>';
			echo ' · ';
			echo '<a href="' . esc_url( $xml_url ) . '" class="certibill-dl-link" title="' . esc_attr__( 'Download Factur-X CII XML', 'certibill-for-factur-x-and-woocommerce' ) . '">XML</a>';
			echo '</div>';
		} else {
			$gen_url = $this->build_order_action_url( $order->get_id(), 'generate' );
			echo '<div class="certibill-order-cell__doc">';
			echo '<a href="' . esc_url( $gen_url ) . '" class="button button-small">' . esc_html__( 'Generate Factur-X', 'certibill-for-factur-x-and-woocommerce' ) . '</a>';
			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * Renders a Green / Orange / Red compliance badge with hover/focus tooltip detailing issues.
	 *
	 * @param array{status: string, errors: array<int, array<string, string>>, warnings: array<int, array<string, string>>} $compliance Compliance data.
	 */
	private function render_compliance_badge( array $compliance ): void {
		$status   = $compliance['status'];
		$errors   = $compliance['errors'] ?? array();
		$warnings = $compliance['warnings'] ?? array();

		if ( OrderMeta::STATUS_COMPLIANT === $status ) {
			echo '<span class="certibill-badge certibill-badge--compliant">' . esc_html__( 'EN 16931 Compliant', 'certibill-for-factur-x-and-woocommerce' ) . '</span>';
			return;
		}

		if ( OrderMeta::STATUS_WARNING === $status ) {
			$lines   = array_map(
				static fn( array $w ): string => '[' . ( $w['code'] ?? 'WARN' ) . '] ' . ( $w['message'] ?? '' ),
				$warnings
			);
			$tooltip = implode( "\n", $lines );
			printf(
				'<span class="certibill-badge certibill-badge--warning certibill-has-tooltip" tabindex="0" data-tooltip="%1$s" title="%1$s">%2$s (%3$d)</span>',
				esc_attr( $tooltip ),
				esc_html__( 'Warnings', 'certibill-for-factur-x-and-woocommerce' ),
				count( $warnings )
			);
			return;
		}

		$lines   = array_map(
			static fn( array $e ): string => '[' . ( $e['code'] ?? 'ERR' ) . '] ' . ( $e['message'] ?? '' ),
			$errors
		);
		$tooltip = implode( "\n", $lines );
		printf(
			'<span class="certibill-badge certibill-badge--error certibill-has-tooltip" tabindex="0" data-tooltip="%1$s" title="%1$s">%2$s (%3$d)</span>',
			esc_attr( $tooltip ),
			esc_html__( 'Missing Data', 'certibill-for-factur-x-and-woocommerce' ),
			count( $errors )
		);
	}

	/**
	 * Registers the CertiBill meta box on the WooCommerce Order Edit screen (HPOS + Legacy).
	 */
	public function register_meta_box(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos_screen = wc_get_page_screen_id( 'shop-order' );
			if ( is_string( $hpos_screen ) && '' !== $hpos_screen ) {
				$screens[] = $hpos_screen;
			}
		}

		add_meta_box(
			'certibill_order_box',
			__( 'CertiBill — EN 16931 & Documents', 'certibill-for-factur-x-and-woocommerce' ),
			array( $this, 'render_meta_box' ),
			array_unique( $screens ),
			'side',
			'high'
		);
	}

	/**
	 * Renders the CertiBill Order Detail meta box.
	 *
	 * @param \WP_Post|WC_Order $post_or_order Order object (HPOS) or WP_Post (legacy).
	 */
	public function render_meta_box( mixed $post_or_order ): void {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$compliance = $this->validator->validate( $order );
		$has_doc    = $this->order_meta->has_document( $order );
		$doc_number = $this->order_meta->get_document_number( $order );
		$profile    = $this->order_meta->get_profile( $order );
		$xml_hash   = $this->order_meta->get_xml_hash( $order );
		$wh_status  = $this->order_meta->get_string( $order, OrderMeta::META_WEBHOOK_STATUS );
		$wh_error   = $this->order_meta->get_string( $order, OrderMeta::META_WEBHOOK_ERROR );
		?>
		<div class="certibill-metabox">
			<div class="certibill-metabox__row">
				<strong><?php esc_html_e( 'Compliance:', 'certibill-for-factur-x-and-woocommerce' ); ?></strong>
				<?php $this->render_compliance_badge( $compliance ); ?>
			</div>

			<?php if ( ! empty( $compliance['errors'] ) ) : ?>
				<ul class="certibill-issue-list certibill-issue-list--error">
					<?php foreach ( $compliance['errors'] as $err ) : ?>
						<li><strong><?php echo esc_html( (string) $err['code'] ); ?>:</strong> <?php echo esc_html( (string) $err['message'] ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( ! empty( $compliance['warnings'] ) ) : ?>
				<ul class="certibill-issue-list certibill-issue-list--warning">
					<?php foreach ( $compliance['warnings'] as $warn ) : ?>
						<li><strong><?php echo esc_html( (string) $warn['code'] ); ?>:</strong> <?php echo esc_html( (string) $warn['message'] ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( $has_doc ) : ?>
				<div class="certibill-metabox__doc">
					<p style="margin:6px 0 4px;">
						<strong><?php echo esc_html( $doc_number ); ?></strong>
						<span class="certibill-muted">(<?php echo esc_html( $profile ?: 'EN16931' ); ?>)</span>
					</p>
					<?php if ( '' !== $xml_hash ) : ?>
						<p class="certibill-muted" style="margin:0 0 8px;font-size:11px;word-break:break-all;">
							SHA-256: <code><?php echo esc_html( substr( $xml_hash, 0, 16 ) . '…' ); ?></code>
						</p>
					<?php endif; ?>
					<p class="certibill-metabox__btns">
						<a href="<?php echo esc_url( $this->plugin->get_download_url( $order->get_id(), 'pdf' ) ); ?>" class="button button-primary button-small"><?php esc_html_e( 'Download PDF/A-3', 'certibill-for-factur-x-and-woocommerce' ); ?></a>
						<a href="<?php echo esc_url( $this->plugin->get_download_url( $order->get_id(), 'xml' ) ); ?>" class="button button-secondary button-small"><?php esc_html_e( 'Download XML', 'certibill-for-factur-x-and-woocommerce' ); ?></a>
					</p>
				</div>
			<?php endif; ?>

			<p class="certibill-metabox__btns" style="margin-top:10px;">
				<a href="<?php echo esc_url( $this->build_order_action_url( $order->get_id(), $has_doc ? 'regenerate' : 'generate' ) ); ?>" class="button button-secondary button-small">
					<?php echo esc_html( $has_doc ? __( 'Regenerate Files', 'certibill-for-factur-x-and-woocommerce' ) : __( 'Generate Factur-X', 'certibill-for-factur-x-and-woocommerce' ) ); ?>
				</a>
				<a href="<?php echo esc_url( $this->build_order_action_url( $order->get_id(), 'audit' ) ); ?>" class="button button-small">
					<?php esc_html_e( 'Re-audit', 'certibill-for-factur-x-and-woocommerce' ); ?>
				</a>
				<?php if ( $has_doc && '' !== (string) $this->plugin->get_setting( 'webhook_url', '' ) ) : ?>
					<a href="<?php echo esc_url( $this->build_order_action_url( $order->get_id(), 'resend_webhook' ) ); ?>" class="button button-small">
						<?php esc_html_e( 'Send Webhook', 'certibill-for-factur-x-and-woocommerce' ); ?>
					</a>
				<?php endif; ?>
			</p>

			<?php if ( '' !== $wh_status ) : ?>
				<p class="certibill-muted" style="font-size:11px;margin-top:8px;">
					<?php
					printf(
						/* translators: %s: webhook delivery status. */
						esc_html__( 'Last webhook: %s', 'certibill-for-factur-x-and-woocommerce' ),
						esc_html( strtoupper( $wh_status ) )
					);
					if ( '' !== $wh_error ) {
						echo ' — ' . esc_html( $wh_error );
					}
					?>
				</p>
			<?php endif; ?>

			<?php
			$refunds = $order->get_refunds();
			if ( ! empty( $refunds ) ) :
				?>
				<div class="certibill-metabox__refunds">
					<h4 style="margin:10px 0 6px;"><?php esc_html_e( 'Credit Notes (381)', 'certibill-for-factur-x-and-woocommerce' ); ?></h4>
					<?php foreach ( $refunds as $refund ) : ?>
						<?php
						if ( ! $refund instanceof WC_Order_Refund ) {
							continue;
						}
						$cn_has = $this->order_meta->has_document( $refund );
						$cn_num = $this->order_meta->get_document_number( $refund );
						?>
						<div class="certibill-metabox__refund-row">
							<?php if ( $cn_has ) : ?>
								<strong><?php echo esc_html( $cn_num ); ?></strong>
								<a href="<?php echo esc_url( $this->plugin->get_download_url( $refund->get_id(), 'pdf' ) ); ?>">PDF</a> ·
								<a href="<?php echo esc_url( $this->plugin->get_download_url( $refund->get_id(), 'xml' ) ); ?>">XML</a>
							<?php else : ?>
								<span>#<?php echo (int) $refund->get_id(); ?></span>
								<a href="<?php echo esc_url( $this->build_order_action_url( $refund->get_id(), 'generate' ) ); ?>" class="button button-small">
									<?php esc_html_e( 'Generate Credit Note', 'certibill-for-factur-x-and-woocommerce' ); ?>
								</a>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Builds a nonce-protected admin_post URL for single order Factur-X operations.
	 *
	 * @param int    $order_id Order or refund ID.
	 * @param string $op       Operation: generate, regenerate, audit, resend_webhook.
	 * @return string
	 */
	private function build_order_action_url( int $order_id, string $op ): string {
		$nonce = wp_create_nonce( 'certibill_order_op_' . $order_id . '_' . $op );
		return add_query_arg(
			array(
				'action'   => self::ORDER_ACTION,
				'order_id' => $order_id,
				'op'       => $op,
				'_wpnonce' => $nonce,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Handles authenticated single-order Factur-X operations and redirects back safely.
	 */
	public function handle_order_action(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'certibill-for-factur-x-and-woocommerce' ), 403 );
		}

		$order_id    = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$op          = isset( $_GET['op'] ) ? sanitize_key( (string) wp_unslash( $_GET['op'] ) ) : '';
		$nonce       = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$allowed_ops = array( 'generate', 'regenerate', 'audit', 'resend_webhook' );

		if ( $order_id <= 0 || ! in_array( $op, $allowed_ops, true ) || ! wp_verify_nonce( $nonce, 'certibill_order_op_' . $order_id . '_' . $op ) ) {
			wp_die( esc_html__( 'Invalid security token.', 'certibill-for-factur-x-and-woocommerce' ), 403 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( esc_html__( 'Order not found.', 'certibill-for-factur-x-and-woocommerce' ), 404 );
		}

		$notice_type = 'success';
		$notice_msg  = '';

		switch ( $op ) {
			case 'generate':
			case 'regenerate':
				$res         = $this->plugin->generate_document( $order, 'regenerate' === $op );
				$notice_type = $res['success'] ? 'success' : 'error';
				$notice_msg  = (string) $res['message'];
				break;

			case 'audit':
				$res         = $this->plugin->audit_order( $order, true );
				$notice_type = $res['is_valid'] ? 'success' : 'warning';
				$notice_msg  = $res['is_valid']
					? __( 'EN 16931 compliance audit passed with no blocking errors.', 'certibill-for-factur-x-and-woocommerce' )
					: sprintf(
						/* translators: %d: number of compliance errors. */
						__( 'EN 16931 audit detected %d blocking error(s). See order badge or metabox for details.', 'certibill-for-factur-x-and-woocommerce' ),
						count( $res['errors'] )
					);
				break;

			case 'resend_webhook':
				$event       = ( $order instanceof WC_Order_Refund ) ? 'credit_note.generated' : 'invoice.generated';
				$res         = $this->webhooks->dispatch( $order, $event, '', '', true );
				$notice_type = $res['sent'] ? 'success' : 'error';
				$notice_msg  = (string) $res['message'];
				break;
		}

		set_transient(
			'certibill_admin_notice_' . get_current_user_id(),
			array(
				'type'    => $notice_type,
				'message' => $notice_msg,
			),
			60
		);

		$redirect = wp_get_referer();
		if ( ! $redirect ) {
			$redirect = admin_url( 'admin.php?page=wc-orders' );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Displays transient feedback notice after a single-order Factur-X action.
	 */
	public function render_action_notice(): void {
		$key    = 'certibill_admin_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}
		delete_transient( $key );

		$allowed = array( 'success', 'error', 'warning', 'info' );
		$type    = in_array( $notice['type'] ?? 'info', $allowed, true ) ? $notice['type'] : 'info';

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( (string) $notice['message'] )
		);
	}
}

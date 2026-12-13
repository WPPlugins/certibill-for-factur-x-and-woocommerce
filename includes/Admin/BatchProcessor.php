<?php
/**
 * Retroactive AJAX Batch Audit & Factur-X Generation Processor.
 *
 * Scans historical WooCommerce orders using paginated, HPOS-native `wc_get_orders()`
 * queries so memory usage and transient storage stay O(1) even on large stores.
 *
 * @package CertiBill
 */

namespace CertiBill\Admin;

use CertiBill\Core\OrderMeta;
use CertiBill\Core\Plugin;
use WC_Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles paginated stateful AJAX batch jobs for auditing or generating Factur-X documents.
 */
final class BatchProcessor {

	/**
	 * AJAX action names.
	 */
	public const ACTION_INIT = 'certibill_batch_init';
	public const ACTION_STEP = 'certibill_batch_step';

	/**
	 * Number of orders processed per AJAX request.
	 */
	public const DEFAULT_BATCH_SIZE = 10;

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
	 * Constructor.
	 *
	 * @param Plugin    $plugin     Plugin orchestrator.
	 * @param OrderMeta $order_meta Order meta service.
	 */
	public function __construct( Plugin $plugin, OrderMeta $order_meta ) {
		$this->plugin     = $plugin;
		$this->order_meta = $order_meta;
	}

	/**
	 * Registers admin AJAX batch endpoints.
	 */
	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION_INIT, array( $this, 'handle_init' ) );
		add_action( 'wp_ajax_' . self::ACTION_STEP, array( $this, 'handle_step' ) );
	}

	/**
	 * Initializes a retroactive batch job using a lightweight paginated count query (HPOS-compatible).
	 */
	public function handle_init(): void {
		check_ajax_referer( 'certibill_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'certibill-for-factur-x-and-woocommerce' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce already verified via check_ajax_referer().
		$mode          = isset( $_POST['mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['mode'] ) ) : 'audit';
		$start_date    = isset( $_POST['start_date'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['start_date'] ) ) : '';
		$end_date      = isset( $_POST['end_date'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['end_date'] ) ) : '';
		$status_filter = isset( $_POST['statuses'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['statuses'] ) ) : 'completed,processing';
		$skip_raw      = isset( $_POST['skip_existing'] ) ? sanitize_key( (string) wp_unslash( $_POST['skip_existing'] ) ) : '';
		$skip_existing = ( '' !== $skip_raw && 'false' !== $skip_raw && '0' !== $skip_raw );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $mode, array( 'audit', 'generate' ), true ) ) {
			$mode = 'audit';
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) ) {
			$start_date = '';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
			$end_date = '';
		}

		$statuses = $this->parse_status_filter( $status_filter );

		// Lightweight paginated query to read total count without loading all order IDs into memory.
		$count_args             = $this->build_query_args( $start_date, $end_date, $statuses, 1, 1 );
		$count_args['paginate'] = true;

		$results = wc_get_orders( $count_args );
		$total   = 0;
		if ( is_object( $results ) && isset( $results->total ) ) {
			$total = absint( $results->total );
		} elseif ( is_array( $results ) ) {
			$total = count( $results );
		}

		$batch_size = max( 1, min( 50, (int) apply_filters( 'certibill_batch_chunk_size', self::DEFAULT_BATCH_SIZE, $mode ) ) );

		if ( 0 === $total ) {
			wp_send_json_success(
				array(
					'job_id'     => '',
					'total'      => 0,
					'batch_size' => $batch_size,
				)
			);
		}

		$job_id   = wp_generate_password( 24, false, false );
		$job_data = array(
			'user_id'       => get_current_user_id(),
			'mode'          => $mode,
			'start_date'    => $start_date,
			'end_date'      => $end_date,
			'statuses'      => $statuses,
			'skip_existing' => $skip_existing,
			'total'         => $total,
			'page'          => 1,
			'processed'     => 0,
			'succeeded'     => 0,
			'warnings'      => 0,
			'failed'        => 0,
			'skipped'       => 0,
		);

		set_transient( $this->job_transient_key( $job_id ), $job_data, HOUR_IN_SECONDS );

		wp_send_json_success(
			array(
				'job_id'     => $job_id,
				'total'      => $total,
				'batch_size' => $batch_size,
			)
		);
	}

	/**
	 * Executes the next paginated chunk of orders for a running batch job.
	 */
	public function handle_step(): void {
		check_ajax_referer( 'certibill_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'certibill-for-factur-x-and-woocommerce' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified via check_ajax_referer() above.
		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['job_id'] ) ) : '';
		if ( '' === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing batch job identifier.', 'certibill-for-factur-x-and-woocommerce' ) ), 400 );
		}

		$transient_key = $this->job_transient_key( $job_id );
		$job           = get_transient( $transient_key );

		if ( ! is_array( $job ) || (int) ( $job['user_id'] ?? 0 ) !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => __( 'Batch session expired or invalid.', 'certibill-for-factur-x-and-woocommerce' ) ), 404 );
		}

		$mode       = (string) $job['mode'];
		$batch_size = max( 1, min( 50, (int) apply_filters( 'certibill_batch_chunk_size', self::DEFAULT_BATCH_SIZE, $mode ) ) );
		$step       = $this->process_job_page( $job, $batch_size );
		$job        = $step['job'];

		if ( $step['done'] ) {
			delete_transient( $transient_key );
		} else {
			set_transient( $transient_key, $job, HOUR_IN_SECONDS );
		}

		wp_send_json_success(
			array(
				'done'      => $step['done'],
				'processed' => (int) $job['processed'],
				'total'     => max( 1, (int) $job['total'] ),
				'percent'   => $step['percent'],
				'succeeded' => (int) $job['succeeded'],
				'warnings'  => (int) $job['warnings'],
				'failed'    => (int) $job['failed'],
				'skipped'   => (int) $job['skipped'],
				'logs'      => $step['logs'],
			)
		);
	}

	/**
	 * Queries and processes a single paginated slice for a batch job.
	 *
	 * @param array<string, mixed> $job        Lightweight scalar job state.
	 * @param int                  $batch_size Number of orders per page.
	 * @return array{job: array<string, mixed>, done: bool, percent: int, logs: array<int, string>}
	 */
	public function process_job_page( array $job, int $batch_size ): array {
		$mode       = (string) $job['mode'];
		$page       = max( 1, (int) ( $job['page'] ?? 1 ) );
		$query_args = $this->build_query_args(
			(string) ( $job['start_date'] ?? '' ),
			(string) ( $job['end_date'] ?? '' ),
			(array) ( $job['statuses'] ?? array( 'wc-completed', 'wc-processing' ) ),
			$batch_size,
			$page
		);

		$raw_ids   = wc_get_orders( $query_args );
		$order_ids = array_values( array_map( 'absint', is_array( $raw_ids ) ? $raw_ids : array() ) );
		$logs      = array();

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				++$job['skipped'];
				continue;
			}

			if ( 'generate' === $mode ) {
				if ( ! empty( $job['skip_existing'] ) && $this->order_meta->has_document( $order ) ) {
					++$job['skipped'];
					$logs[] = sprintf(
						/* translators: 1: order number, 2: existing invoice number. */
						__( '#%1$s — Skipped (already invoiced as %2$s)', 'certibill-for-factur-x-and-woocommerce' ),
						$order->get_order_number(),
						$this->order_meta->get_document_number( $order )
					);
					continue;
				}

				$res = $this->plugin->generate_document( $order, false );
				if ( $res['success'] ) {
					++$job['succeeded'];
					$logs[] = sprintf(
						/* translators: 1: order number, 2: generated document number. */
						__( '#%1$s — Generated %2$s (PDF/A-3 + XML)', 'certibill-for-factur-x-and-woocommerce' ),
						$order->get_order_number(),
						(string) ( $res['number'] ?? '' )
					);
				} else {
					++$job['failed'];
					$logs[] = sprintf(
						/* translators: 1: order number, 2: error reason. */
						__( '#%1$s — Failed: %2$s', 'certibill-for-factur-x-and-woocommerce' ),
						$order->get_order_number(),
						(string) $res['message']
					);
				}
			} else {
				$audit = $this->plugin->audit_order( $order, true );
				if ( OrderMeta::STATUS_COMPLIANT === $audit['status'] ) {
					++$job['succeeded'];
					$logs[] = sprintf(
						/* translators: %s: order number. */
						__( '#%s — EN 16931 Compliant', 'certibill-for-factur-x-and-woocommerce' ),
						$order->get_order_number()
					);
				} elseif ( OrderMeta::STATUS_WARNING === $audit['status'] ) {
					++$job['warnings'];
					$first_w = $audit['warnings'][0]['message'] ?? '';
					$logs[]  = sprintf(
						/* translators: 1: order number, 2: warning message. */
						__( '#%1$s — Warning: %2$s', 'certibill-for-factur-x-and-woocommerce' ),
						$order->get_order_number(),
						$first_w
					);
				} else {
					++$job['failed'];
					$first_e = $audit['errors'][0]['message'] ?? '';
					$logs[]  = sprintf(
						/* translators: 1: order number, 2: error message. */
						__( '#%1$s — Non-compliant: %2$s', 'certibill-for-factur-x-and-woocommerce' ),
						$order->get_order_number(),
						$first_e
					);
				}
			}
		}

		$fetched          = count( $order_ids );
		$job['page']      = $page + 1;
		$job['processed'] = (int) ( $job['processed'] ?? 0 ) + $fetched;
		$total            = max( 1, (int) ( $job['total'] ?? 1 ) );
		$done             = ( 0 === $fetched || $fetched < $batch_size || $job['processed'] >= $total );
		$percent          = $done ? 100 : min( 99, (int) floor( ( $job['processed'] / $total ) * 100 ) );

		return array(
			'job'     => $job,
			'done'    => $done,
			'percent' => $percent,
			'logs'    => $logs,
		);
	}

	/**
	 * Builds paginated HPOS-safe `wc_get_orders()` arguments.
	 *
	 * @param string             $start_date Optional YYYY-MM-DD start date.
	 * @param string             $end_date   Optional YYYY-MM-DD end date.
	 * @param array<int, string> $statuses   WooCommerce status slugs.
	 * @param int                $limit      Page size.
	 * @param int                $page       1-based page number.
	 * @return array<string, mixed>
	 */
	private function build_query_args( string $start_date, string $end_date, array $statuses, int $limit, int $page ): array {
		$query_args = array(
			'type'    => 'shop_order',
			'status'  => $statuses,
			'limit'   => $limit,
			'page'    => $page,
			'orderby' => 'ID',
			'order'   => 'ASC',
			'return'  => 'ids',
		);

		if ( '' !== $start_date && '' !== $end_date ) {
			$query_args['date_created'] = $start_date . '...' . $end_date;
		} elseif ( '' !== $start_date ) {
			$query_args['date_created'] = '>=' . $start_date;
		} elseif ( '' !== $end_date ) {
			$query_args['date_created'] = '<=' . $end_date;
		}

		return $query_args;
	}

	/**
	 * Parses the status filter string into valid WooCommerce status slugs.
	 *
	 * @param string $filter Raw comma-separated status filter.
	 * @return array<int, string>
	 */
	private function parse_status_filter( string $filter ): array {
		if ( 'all' === $filter ) {
			return array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' );
		}

		$allowed = array( 'processing', 'completed', 'on-hold', 'pending', 'refunded' );
		$parts   = array_map( 'sanitize_key', explode( ',', $filter ) );
		$valid   = array_intersect( $parts, $allowed );

		if ( empty( $valid ) ) {
			return array( 'wc-completed', 'wc-processing' );
		}

		return array_map( static fn( string $s ): string => 'wc-' . $s, array_values( $valid ) );
	}

	/**
	 * Builds the transient key for a batch job token.
	 *
	 * @param string $job_id Job token.
	 * @return string
	 */
	private function job_transient_key( string $job_id ): string {
		return 'certibill_batch_' . md5( $job_id );
	}
}

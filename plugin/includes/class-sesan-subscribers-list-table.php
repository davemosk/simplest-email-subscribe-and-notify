<?php
/**
 * Subscribers list table.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * List table of subscribers. Loaded on demand, after WP_List_Table.
 */
class Sesan_Subscribers_List_Table extends WP_List_Table {

	/**
	 * Set up labels.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'subscriber',
				'plural'   => 'subscribers',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Current status filter, whitelisted.
	 *
	 * @return string '', active or pending.
	 */
	public function current_status(): string {
		$status = isset( $_REQUEST['status'] ) ? sanitize_key( wp_unslash( $_REQUEST['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		return in_array( $status, array( 'active', 'pending' ), true ) ? $status : '';
	}

	/**
	 * Search term from the request.
	 *
	 * @return string
	 */
	private function search_term(): string {
		return isset( $_REQUEST['s'] ) ? trim( sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox" />',
			'email'      => __( 'Email', 'simplest-email-subscribe-and-notify' ),
			'name'       => __( 'Name', 'simplest-email-subscribe-and-notify' ),
			'status'     => __( 'Status', 'simplest-email-subscribe-and-notify' ),
			'created_at' => __( 'Subscribed', 'simplest-email-subscribe-and-notify' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'email'      => array( 'email', false ),
			'created_at' => array( 'created_at', true ),
		);
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array( 'delete' => __( 'Delete', 'simplest-email-subscribe-and-notify' ) );
	}

	/**
	 * Status filter views with counts.
	 *
	 * @return array
	 */
	protected function get_views() {
		$current = $this->current_status();
		$base    = admin_url( 'admin.php?page=' . Sesan_Admin_Subscribers::SLUG );
		$views   = array();
		$labels  = array(
			''        => __( 'All', 'simplest-email-subscribe-and-notify' ),
			'active'  => __( 'Active', 'simplest-email-subscribe-and-notify' ),
			'pending' => __( 'Pending', 'simplest-email-subscribe-and-notify' ),
		);
		foreach ( $labels as $status => $label ) {
			$count            = Sesan_Subscribers::query(
				array(
					'status'   => $status,
					'per_page' => 1,
				)
			)['total'];
			$url              = '' === $status ? $base : add_query_arg( 'status', $status, $base );
			$views[ $status ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a>',
				esc_url( $url ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				(int) $count
			);
		}
		$views['all'] = $views[''];
		unset( $views[''] );
		return $views;
	}

	/**
	 * Load rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per     = 20;
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : 'created_at'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( $_REQUEST['order'] ) ) : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result  = Sesan_Subscribers::query(
			array(
				'search'   => $this->search_term(),
				'status'   => $this->current_status(),
				'per_page' => $per,
				'paged'    => $this->get_pagenum(),
				'orderby'  => $orderby,
				'order'    => $order,
			)
		);

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'email' );
		$this->items           = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per,
			)
		);
	}

	/**
	 * Checkbox column.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return '<input type="checkbox" name="subscriber[]" value="' . esc_attr( (string) $item->id ) . '" />';
	}

	/**
	 * Email column, linking to the edit screen, with Edit and Delete row actions.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_email( $item ) {
		$edit = esc_url( Sesan_Admin_Subscribers::edit_url( (int) $item->id ) );
		return '<strong><a class="row-title" href="' . $edit . '">' . esc_html( $item->email ) . '</a></strong>' . $this->row_actions(
			array(
				'edit'   => '<a href="' . $edit . '">' . esc_html__( 'Edit', 'simplest-email-subscribe-and-notify' ) . '</a>',
				'delete' => Sesan_Admin_Subscribers::delete_link( (int) $item->id ),
			)
		);
	}

	/**
	 * Name column: first and last name, or a dash.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_name( $item ) {
		$name = trim( $item->first_name . ' ' . $item->last_name );
		return '' === $name ? '&mdash;' : esc_html( $name );
	}

	/**
	 * Status column.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_status( $item ) {
		return esc_html( Sesan_Admin_Subscribers::status_label( $item ) );
	}

	/**
	 * Subscribed column, shown in the site timezone.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_created_at( $item ) {
		return esc_html( Sesan_Admin_Subscribers::subscribed_at( $item ) );
	}

	/**
	 * Empty state.
	 *
	 * @return void
	 */
	public function no_items() {
		esc_html_e( 'No subscribers found.', 'simplest-email-subscribe-and-notify' );
	}
}

<?php
/** PDF listing, per-item actions, and backup cleanup for the Media screens. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Crimp_Media_Admin {
	const PAGE_SIZE = 25;

	public function crimp_register_hooks() {
		add_filter( 'manage_media_columns', array( $this, 'crimp_add_media_column' ) );
		add_action( 'manage_media_custom_column', array( $this, 'crimp_render_media_column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( $this, 'crimp_add_attachment_modal_action' ), 10, 2 );
		add_action( 'admin_post_crimp_delete_backups', array( $this, 'crimp_delete_backups' ) );
		add_action( 'add_attachment', array( $this, 'crimp_record_upload_stats' ) );
		add_action( 'restrict_manage_posts', array( $this, 'crimp_add_media_filter' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'crimp_filter_unoptimized_pdfs' ) );
	}

	/** Render a Crimp optimization filter dropdown in Media Library list view. */
	public function crimp_add_media_filter( $post_type, $which ) {
		if ( 'upload.php' !== $GLOBALS['pagenow'] || 'attachment' !== $post_type || 'bar' !== $which ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Media Library list filter.
		$selected = isset( $_GET['crimp_filter'] ) && is_string( $_GET['crimp_filter'] ) ? sanitize_key( wp_unslash( $_GET['crimp_filter'] ) ) : '';
		?>
		<label for="crimp-media-filter" class="screen-reader-text"><?php echo esc_html__( 'Filter by Crimp optimization status', 'crimp-pdf' ); ?></label>
		<select name="crimp_filter" id="crimp-media-filter">
			<option value="" <?php selected( $selected, '' ); ?>><?php echo esc_html__( 'All Crimp statuses', 'crimp-pdf' ); ?></option>
			<option value="unoptimized" <?php selected( $selected, 'unoptimized' ); ?>><?php echo esc_html__( 'Unoptimized PDFs', 'crimp-pdf' ); ?></option>
			<option value="optimized" <?php selected( $selected, 'optimized' ); ?>><?php echo esc_html__( 'Optimized PDFs', 'crimp-pdf' ); ?></option>
		</select>
		<?php
	}

	/** Filter Media Library list view queries by Crimp optimization status. */
	public function crimp_filter_unoptimized_pdfs( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( 'upload.php' !== $GLOBALS['pagenow'] || 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Media Library list filter.
		$filter = isset( $_GET['crimp_filter'] ) && is_string( $_GET['crimp_filter'] ) ? sanitize_key( wp_unslash( $_GET['crimp_filter'] ) ) : '';
		if ( ! in_array( $filter, array( 'unoptimized', 'optimized' ), true ) ) {
			return;
		}

		$query->set( 'post_mime_type', 'application/pdf' );
		$meta_query = $query->get( 'meta_query' );
		if ( ! is_array( $meta_query ) ) {
			$meta_query = array();
		}
		$meta_query[] = array(
			'key'     => '_crimp_stats',
			'compare' => 'unoptimized' === $filter ? 'NOT EXISTS' : 'EXISTS',
		);
		$query->set( 'meta_query', $meta_query );
	}

	/** Persist Crimp stats when a PDF was compressed locally before upload. */
	public function crimp_record_upload_stats( $attachment_id ) {
		if ( ! current_user_can( 'upload_files' ) || 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Upload handlers (async-upload.php / REST) verify upload nonces before add_attachment fires.
		if ( ! isset( $_POST['crimp_original_bytes'], $_POST['crimp_compressed_bytes'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$original_bytes = absint( $_POST['crimp_original_bytes'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$compressed_bytes = absint( $_POST['crimp_compressed_bytes'] );
		if ( $original_bytes < 1 || $compressed_bytes < 1 || $compressed_bytes >= $original_bytes ) {
			return;
		}
		$file = get_attached_file( $attachment_id );
		if ( is_string( $file ) ) {
			clearstatcache( true, $file );
		}
		if ( ! is_string( $file ) || ! is_file( $file ) || (int) filesize( $file ) !== $compressed_bytes ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$preset = isset( $_POST['crimp_preset'] ) && is_string( $_POST['crimp_preset'] ) ? sanitize_key( wp_unslash( $_POST['crimp_preset'] ) ) : 'balanced';
		if ( ! in_array( $preset, array( 'light', 'balanced', 'strong' ), true ) ) {
			$preset = 'balanced';
		}

		update_post_meta(
			$attachment_id,
			'_crimp_stats',
			array(
				'original_bytes'   => $original_bytes,
				'compressed_bytes' => $compressed_bytes,
				'preset'           => $preset,
				'timestamp'        => current_time( 'mysql', true ),
			)
		);
	}

	/** Add a visible per-file action to the Media Library list table. */
	public function crimp_add_media_column( $columns ) {
		$columns['crimp_compress'] = __( 'Crimp', 'crimp-pdf' );
		return $columns;
	}

	public function crimp_render_media_column( $column, $attachment_id ) {
		if ( 'crimp_compress' !== $column || 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return;
		}
		$button = self::crimp_compress_button( $attachment_id );
		if ( '' === $button ) {
			echo '&mdash;';
			return;
		}
		echo $button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped attachment values in crimp_compress_button().
	}

	/** Add a single-file action to the attachment details modal in grid view. */
	public function crimp_add_attachment_modal_action( $fields, $attachment ) {
		if ( ! $attachment instanceof WP_Post || 'application/pdf' !== get_post_mime_type( $attachment ) ) {
			return $fields;
		}
		$button = self::crimp_compress_button( $attachment->ID );
		if ( '' === $button ) {
			return $fields;
		}
		$fields['crimp_compression'] = array(
			'label'         => __( 'PDF compression', 'crimp-pdf' ),
			'input'         => 'html',
			'html'          => $button,
			'show_in_edit'  => false,
			'show_in_modal' => true,
		);
		return $fields;
	}

	private static function crimp_compress_button( $attachment_id ) {
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $attachment_id ) ) {
			return '';
		}
		$file = get_attached_file( $attachment_id );
		$url  = wp_get_attachment_url( $attachment_id );
		if ( ! is_string( $file ) || ! is_string( $url ) || '' === $url ) {
			return '';
		}

		$stats          = get_post_meta( $attachment_id, '_crimp_stats', true );
		$has_backup     = is_file( $file . '.orig.pdf' ) && ! is_link( $file . '.orig.pdf' );
		$optimized      = is_array( $stats ) && isset( $stats['original_bytes'], $stats['compressed_bytes'] );
		$marked_optimal = self::crimp_is_marked_optimal( $stats );

		if ( $optimized ) {
			$orig  = (int) $stats['original_bytes'];
			$comp  = (int) $stats['compressed_bytes'];
			$saved = max( 0, $orig - $comp );
			$ratio = $orig > 0 ? (int) round( 100 * $saved / $orig ) : 0;
			$html  = sprintf(
				'<span class="crimp-media-summary">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: formatted byte savings, 2: percentage saved. */
						__( 'Optimized: %1$s (%2$d%%)', 'crimp-pdf' ),
						size_format( $saved ),
						$ratio
					)
				)
			);
			if ( $has_backup ) {
				$html .= sprintf(
					' <button type="button" class="button-link crimp-restore-btn" data-crimp-id="%1$d" data-crimp-name="%2$s" data-crimp-url="%3$s">%4$s</button>',
					(int) $attachment_id,
					esc_attr( wp_basename( $file ) ),
					esc_url( $url ),
					esc_html__( 'Restore', 'crimp-pdf' )
				);
			}
			$html .= '<span class="crimp-single-status" aria-live="polite"></span>';
			return $html;
		}

		if ( $has_backup ) {
			return sprintf(
				'<button type="button" class="button button-small crimp-restore-btn" data-crimp-id="%1$d" data-crimp-name="%2$s" data-crimp-url="%3$s">%4$s</button><span class="crimp-single-status" aria-live="polite"> %5$s</span>',
				(int) $attachment_id,
				esc_attr( wp_basename( $file ) ),
				esc_url( $url ),
				esc_html__( 'Restore', 'crimp-pdf' ),
				esc_html__( 'Backup kept.', 'crimp-pdf' )
			);
		}

		$status_note = '';
		if ( $marked_optimal ) {
			$detail      = isset( $stats['detail'] ) && is_string( $stats['detail'] ) ? $stats['detail'] : '';
			$status_note = ' ' . ( 'skipped_protected' === $detail ? __( 'Protected PDF, ignored', 'crimp-pdf' ) : __( 'Already optimal', 'crimp-pdf' ) );
		} else {
			$min_kb    = self::crimp_get_min_size_kb();
			$min_bytes = $min_kb * 1024;
			$size      = is_file( $file ) ? (int) filesize( $file ) : 0;
			if ( $min_bytes > 0 && $size > 0 && $size < $min_bytes ) {
				return sprintf(
					'<span class="crimp-single-status">%s</span>',
					esc_html(
						sprintf(
							/* translators: %d: minimum PDF size limit in kilobytes. */
							__( 'Skipped (under %d KB)', 'crimp-pdf' ),
							$min_kb
						)
					)
				);
			}
		}

		return sprintf(
			'<button type="button" class="button button-small crimp-single-compress" data-crimp-id="%1$d" data-crimp-name="%2$s" data-crimp-url="%3$s">%4$s</button><span class="crimp-single-status" aria-live="polite">%5$s</span>',
			(int) $attachment_id,
			esc_attr( wp_basename( $file ) ),
			esc_url( $url ),
			esc_html__( 'Compress PDF', 'crimp-pdf' ),
			esc_html( $status_note )
		);
	}

	/** Render the PDF table and sequential queue below the settings form. */
	public static function crimp_render_library_panel() {
		$paged         = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$page_data     = self::crimp_get_paginated_queue_items( $paged, self::PAGE_SIZE );
		$items         = $page_data['items'];
		$max_num_pages = $page_data['max_num_pages'];
		$min_kb        = $page_data['min_kb'];
		$eligible_count = count( array_filter( $items, function ( $item ) {
			return $item['eligible'] && '' !== $item['url'];
		} ) );
		$backup_count = self::crimp_count_backups();
		$total_saved  = self::crimp_calculate_total_saved();
		?>
		<div class="crimp-card crimp-library-card">
			<div class="crimp-card-header">
				<div>
					<h2><?php echo esc_html__( 'PDF media library', 'crimp-pdf' ); ?></h2>
					<p class="crimp-card-description"><?php echo esc_html__( 'Optimize existing PDFs in your Media Library one at a time, or compress individual files from Media -> Library.', 'crimp-pdf' ); ?></p>
				</div>
			</div>

			<div class="crimp-library-toolbar">
				<div class="crimp-stats-grid">
					<div class="crimp-stat-card">
						<span class="crimp-stat-label"><?php echo esc_html__( 'PDFs on this page', 'crimp-pdf' ); ?></span>
						<strong class="crimp-stat-value"><?php echo esc_html( (string) count( $items ) ); ?></strong>
					</div>
					<div class="crimp-stat-card">
						<span class="crimp-stat-label"><?php echo esc_html__( 'Ready to optimize', 'crimp-pdf' ); ?></span>
						<strong class="crimp-stat-value"><?php echo esc_html( (string) $eligible_count ); ?></strong>
					</div>
					<div class="crimp-stat-card">
						<span class="crimp-stat-label"><?php echo esc_html__( 'Session savings', 'crimp-pdf' ); ?></span>
						<strong class="crimp-stat-value" id="crimp-bulk-saved">0 B</strong>
					</div>
					<div class="crimp-stat-card">
						<span class="crimp-stat-label"><?php echo esc_html__( 'Total saved on this site', 'crimp-pdf' ); ?></span>
						<strong class="crimp-stat-value" id="crimp-total-saved" data-crimp-base-bytes="<?php echo esc_attr( (string) $total_saved ); ?>"><?php echo esc_html( $total_saved > 0 ? size_format( $total_saved ) : '0 B' ); ?></strong>
					</div>
				</div>

				<div class="crimp-bulk-controls" id="crimp-bulk-controls">
					<div class="crimp-bulk-actions">
						<button type="button" class="button button-primary" id="crimp-bulk-start" <?php disabled( 0 === $eligible_count ); ?>><?php echo esc_html__( 'Optimize PDFs on this page', 'crimp-pdf' ); ?></button>
						<button type="button" class="button" id="crimp-bulk-pause" hidden><?php echo esc_html__( 'Pause', 'crimp-pdf' ); ?></button>
						<button type="button" class="button" id="crimp-bulk-resume" hidden><?php echo esc_html__( 'Resume', 'crimp-pdf' ); ?></button>
						<button type="button" class="button" id="crimp-bulk-skip" hidden><?php echo esc_html__( 'Skip current PDF', 'crimp-pdf' ); ?></button>
					</div>
					<div class="crimp-progress-wrap">
						<progress id="crimp-bulk-progress" max="100" value="0" aria-label="<?php echo esc_attr__( 'Bulk compression progress', 'crimp-pdf' ); ?>"></progress>
						<span id="crimp-bulk-message" role="status" aria-live="polite"><?php echo esc_html__( 'Ready', 'crimp-pdf' ); ?></span>
					</div>
				</div>
			</div>

			<?php if ( $backup_count > 0 ) : ?>
				<div class="notice notice-warning inline is-dismissible crimp-backup-notice">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: number of original PDF backup files. */
								_n( '%d original PDF backup is stored beside its media file.', '%d original PDF backups are stored beside their media files.', $backup_count, 'crimp-pdf' ),
								$backup_count
							)
						);
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="crimp-backup-form">
						<input type="hidden" name="action" value="crimp_delete_backups">
						<?php wp_nonce_field( 'crimp_delete_backups' ); ?>
						<?php submit_button( __( 'Delete all backups', 'crimp-pdf' ), 'secondary small', 'submit', false ); ?>
					</form>
				</div>
			<?php endif; ?>

			<div class="crimp-table-wrap" tabindex="0" role="region" aria-label="<?php echo esc_attr__( 'PDF media library', 'crimp-pdf' ); ?>">
				<table class="widefat striped crimp-pdf-table">
					<thead><tr>
						<td class="manage-column column-cb check-column">
							<input type="checkbox" id="crimp-select-all" aria-label="<?php echo esc_attr__( 'Select all PDFs', 'crimp-pdf' ); ?>" <?php checked( $eligible_count > 0 && $eligible_count === count( $items ) ); ?>>
						</td>
						<th><?php echo esc_html__( 'PDF', 'crimp-pdf' ); ?></th>
						<th><?php echo esc_html__( 'Current size', 'crimp-pdf' ); ?></th>
						<th><?php echo esc_html__( 'Status', 'crimp-pdf' ); ?></th>
						<th><?php echo esc_html__( 'Savings', 'crimp-pdf' ); ?></th>
						<th class="crimp-actions-col"><?php echo esc_html__( 'Actions', 'crimp-pdf' ); ?></th>
					</tr></thead>
					<tbody id="crimp-bulk-items">
					<?php if ( empty( $items ) ) : ?>
						<?php
						$empty_message = $min_kb > 0
							? sprintf(
								/* translators: %d: minimum PDF size limit in kilobytes. */
								__( 'No PDFs at or above %d KB need compression.', 'crimp-pdf' ),
								$min_kb
							)
							: __( 'No PDFs need compression right now.', 'crimp-pdf' );
						?>
						<tr><td colspan="6" class="crimp-empty-state"><?php echo esc_html( $empty_message ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $items as $item ) : ?>
							<tr id="crimp-item-<?php echo esc_attr( $item['id'] ); ?>" data-crimp-id="<?php echo esc_attr( $item['id'] ); ?>">
								<th scope="row" class="check-column">
									<?php
									$select_label = sprintf(
										/* translators: %s: PDF file name. */
										__( 'Select %s', 'crimp-pdf' ),
										$item['name']
									);
									?>
									<input type="checkbox" class="crimp-item-select" value="<?php echo esc_attr( $item['id'] ); ?>" aria-label="<?php echo esc_attr( $select_label ); ?>" <?php checked( $item['eligible'] ); ?>>
								</th>
								<td class="crimp-item-name" data-label="<?php echo esc_attr__( 'PDF', 'crimp-pdf' ); ?>"><?php echo esc_html( $item['name'] ); ?></td>
								<td class="crimp-current-size" data-label="<?php echo esc_attr__( 'Current size', 'crimp-pdf' ); ?>"><?php echo esc_html( size_format( $item['size'] ) ); ?></td>
								<td class="crimp-item-status" data-label="<?php echo esc_attr__( 'Status', 'crimp-pdf' ); ?>">
									<span class="crimp-status-text"><?php echo esc_html( $item['status'] ); ?></span>
								</td>
								<td class="crimp-item-savings" data-label="<?php echo esc_attr__( 'Savings', 'crimp-pdf' ); ?>"><?php echo esc_html( $item['savings'] ); ?></td>
								<td class="crimp-item-actions" data-label="<?php echo esc_attr__( 'Actions', 'crimp-pdf' ); ?>">
									<?php if ( '' !== $item['url'] && ! $item['hasBackup'] ) : ?>
										<button type="button" class="button button-small crimp-single-compress" data-crimp-id="<?php echo esc_attr( $item['id'] ); ?>" data-crimp-name="<?php echo esc_attr( $item['name'] ); ?>" data-crimp-url="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html__( 'Compress', 'crimp-pdf' ); ?></button>
									<?php endif; ?>
									<?php if ( $item['hasBackup'] ) : ?>
										<button type="button" class="button button-small crimp-restore-btn" data-crimp-id="<?php echo esc_attr( $item['id'] ); ?>" data-crimp-name="<?php echo esc_attr( $item['name'] ); ?>" data-crimp-url="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html__( 'Restore', 'crimp-pdf' ); ?></button>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
					</tbody>
				</table>
			</div>
			<?php
			if ( $max_num_pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">';
				echo wp_kses_post( paginate_links( array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'current'   => $paged,
					'total'     => $max_num_pages,
					'prev_text' => __( '&laquo;', 'crimp-pdf' ),
					'next_text' => __( '&raquo;', 'crimp-pdf' ),
				) ) );
				echo '</div></div>';
			}
			?>
		</div>
		<p class="crimp-portfolio-attribution"><?php echo esc_html__( 'Built by', 'crimp-pdf' ); ?> <a href="https://humayanx.exammint.in/" rel="noopener noreferrer">Humayan Al Rosid</a>.</p>
		<?php
	}

	/** Data contract shared with the bulk queue; paths remain server-side. */
	public static function crimp_get_page_items( $paged ) {
		$page_data = self::crimp_get_paginated_queue_items( max( 1, absint( $paged ) ), self::PAGE_SIZE );
		return $page_data['items'];
	}

	private static function crimp_get_min_size_kb() {
		$settings = class_exists( 'Crimp_Admin' ) ? Crimp_Admin::crimp_get_settings() : array();
		return isset( $settings['min_size_kb'] ) ? max( 0, absint( $settings['min_size_kb'] ) ) : 0;
	}

	private static function crimp_get_paginated_queue_items( $paged, $per_page ) {
		$min_kb    = self::crimp_get_min_size_kb();
		$min_bytes = $min_kb * 1024;
		$posts     = get_posts( array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'post_mime_type'         => 'application/pdf',
			'posts_per_page'         => -1,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => false,
		) );

		$filtered = array();
		foreach ( $posts as $attachment ) {
			$item = self::crimp_item_data( $attachment );
			if ( ! $item['eligible'] ) {
				continue;
			}
			if ( $min_bytes > 0 && $item['size'] < $min_bytes ) {
				continue;
			}
			$filtered[] = $item;
		}

		$total_items   = count( $filtered );
		$max_num_pages = $total_items > 0 ? (int) ceil( $total_items / $per_page ) : 1;
		$offset        = ( max( 1, $paged ) - 1 ) * $per_page;

		return array(
			'items'         => array_slice( $filtered, $offset, $per_page ),
			'max_num_pages' => $max_num_pages,
			'min_kb'        => $min_kb,
		);
	}

	private static function crimp_preset_rank( $preset ) {
		$ranks = array(
			'light'    => 1,
			'balanced' => 2,
			'strong'   => 3,
		);
		return isset( $ranks[ $preset ] ) ? $ranks[ $preset ] : 2;
	}

	private static function crimp_is_marked_optimal( $stats ) {
		if ( ! is_array( $stats ) || isset( $stats['compressed_bytes'] ) || ! isset( $stats['status'] ) || 'optimal' !== $stats['status'] ) {
			return false;
		}
		$detail = isset( $stats['detail'] ) && is_string( $stats['detail'] ) ? $stats['detail'] : '';
		if ( 'skipped_protected' === $detail ) {
			return true;
		}
		$stored_preset  = isset( $stats['preset'] ) && is_string( $stats['preset'] ) ? $stats['preset'] : 'balanced';
		$settings       = class_exists( 'Crimp_Admin' ) ? Crimp_Admin::crimp_get_settings() : array();
		$current_preset = isset( $settings['preset'] ) ? $settings['preset'] : 'balanced';
		return self::crimp_preset_rank( $current_preset ) <= self::crimp_preset_rank( $stored_preset );
	}

	private static function crimp_item_data( $attachment ) {
		$file           = get_attached_file( $attachment->ID );
		$stats          = get_post_meta( $attachment->ID, '_crimp_stats', true );
		$backup         = is_string( $file ) ? $file . '.orig.pdf' : '';
		$has_backup     = '' !== $backup && is_file( $backup ) && ! is_link( $backup );
		$size           = is_string( $file ) && is_file( $file ) ? (int) filesize( $file ) : 0;
		$optimized      = is_array( $stats ) && isset( $stats['compressed_bytes'] );
		$marked_optimal = self::crimp_is_marked_optimal( $stats );
		$status         = $optimized ? __( 'Optimized', 'crimp-pdf' ) : __( 'Not optimized', 'crimp-pdf' );
		$savings        = '-';
		if ( $optimized && isset( $stats['original_bytes'], $stats['compressed_bytes'] ) ) {
			$saved = max( 0, (int) $stats['original_bytes'] - (int) $stats['compressed_bytes'] );
			$ratio = (int) $stats['original_bytes'] > 0 ? (int) round( 100 * $saved / (int) $stats['original_bytes'] ) : 0;
			$savings = sprintf( '%1$s (%2$d%%)', size_format( $saved ), $ratio );
		} elseif ( $marked_optimal ) {
			$detail = isset( $stats['detail'] ) && is_string( $stats['detail'] ) ? $stats['detail'] : '';
			$status = 'skipped_protected' === $detail ? __( 'Protected PDF, ignored', 'crimp-pdf' ) : __( 'Already optimal', 'crimp-pdf' );
		}
		if ( $has_backup ) {
			$status = $optimized ? __( 'Optimized · backup kept', 'crimp-pdf' ) : __( 'Backup kept', 'crimp-pdf' );
		}

		return array(
			'id'           => (int) $attachment->ID,
			'name'         => is_string( $file ) ? wp_basename( $file ) : get_the_title( $attachment ),
			'url'          => (string) wp_get_attachment_url( $attachment->ID ),
			'size'         => $size,
			'status'       => $status,
			'savings'      => $savings,
			'eligible'     => ! $optimized && ! $marked_optimal && ! $has_backup && $size > 0 && is_string( $file ) && is_readable( $file ),
			'hasBackup'    => $has_backup,
		);
	}

	private static function crimp_calculate_total_saved() {
		$ids = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'application/pdf',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_key'       => '_crimp_stats', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded to PDF attachments.
		) );
		if ( ! empty( $ids ) ) {
			update_meta_cache( 'post', $ids );
		}
		$total = 0;
		foreach ( $ids as $id ) {
			$stats = get_post_meta( $id, '_crimp_stats', true );
			if ( is_array( $stats ) && isset( $stats['original_bytes'], $stats['compressed_bytes'] ) ) {
				$total += max( 0, (int) $stats['original_bytes'] - (int) $stats['compressed_bytes'] );
			}
		}
		return $total;
	}

	private static function crimp_count_backups() {
		$ids = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'application/pdf',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		$count = 0;
		foreach ( $ids as $id ) {
			$file = get_attached_file( $id );
			if ( is_string( $file ) && is_file( $file . '.orig.pdf' ) && ! is_link( $file . '.orig.pdf' ) ) {
				++$count;
			}
		}
		return $count;
	}

	/** Delete only Crimp backup files beside known PDF attachments. */
	public function crimp_delete_backups() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to delete Crimp backups.', 'crimp-pdf' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'crimp_delete_backups' );

		$uploads = wp_upload_dir( null, false );
		$base    = isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		$deleted = 0;
		$failed  = 0;
		$ids     = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'application/pdf',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		foreach ( $ids as $id ) {
			$file   = get_attached_file( $id );
			$backup = is_string( $file ) ? $file . '.orig.pdf' : '';
			if ( '' === $backup || ! file_exists( $backup ) || is_link( $backup ) ) {
				continue;
			}
			$real_file = realpath( $file );
			$directory = realpath( dirname( $backup ) );
			$base_path = false === $base ? '' : trailingslashit( $base );
			if ( false === $real_file || false === $directory || dirname( $real_file ) !== $directory || '' === $base_path || 0 !== strpos( $real_file, $base_path ) || ! is_file( $backup ) ) {
				++$failed;
				continue;
			}
			wp_delete_file( $backup );
			if ( ! file_exists( $backup ) ) {
				++$deleted;
			} else {
				++$failed;
			}
		}

		$url = add_query_arg(
			array( 'page' => 'crimp', 'crimp_backups_deleted' => $deleted, 'crimp_backups_failed' => $failed ),
			admin_url( 'upload.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}

<?php
/** Authenticated, atomic replacement endpoint for existing PDF attachments. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Crimp_REST {
	const REST_NAMESPACE = 'crimp/v1';
	const TEMP_PREFIX    = '.crimp-';

	/** Register routes after the REST API has initialized. */
	public function crimp_register_hooks() {
		add_action( 'rest_api_init', array( $this, 'crimp_register_routes' ) );
	}

	/** Register the binary PDF replacement route. */
	public function crimp_register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/replace/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'crimp_replace_pdf' ),
				'permission_callback' => array( $this, 'crimp_check_permissions' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/restore/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'crimp_restore_pdf' ),
				'permission_callback' => array( $this, 'crimp_check_permissions' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/mark-optimal/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'crimp_mark_optimal_pdf' ),
				'permission_callback' => array( $this, 'crimp_check_permissions' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/stats/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'crimp_record_stats' ),
				'permission_callback' => array( $this, 'crimp_check_permissions' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/** Require a REST nonce and both attachment capabilities. */
	public function crimp_check_permissions( $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error(
				'crimp_rest_nonce_invalid',
				__( 'A valid WordPress REST nonce is required.', 'crimp-pdf' ),
				array( 'status' => 403 )
			);
		}

		$attachment_id = absint( $request['id'] );
		if ( ! current_user_can( 'upload_files' ) || ! current_user_can( 'edit_post', $attachment_id ) ) {
			return new WP_Error(
				'crimp_rest_forbidden',
				__( 'You are not allowed to replace this media file.', 'crimp-pdf' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/** Validate a request, stage the bytes beside the original, then replace atomically. */
	public function crimp_replace_pdf( $request ) {
		$attachment_id = absint( $request['id'] );
		$attachment    = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return $this->crimp_error( 'crimp_attachment_not_found', __( 'The requested media file was not found.', 'crimp-pdf' ), 404 );
		}
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return $this->crimp_error( 'crimp_attachment_not_pdf', __( 'Only PDF attachments can be replaced.', 'crimp-pdf' ), 400 );
		}

		$filesystem = $this->crimp_get_filesystem();
		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		$paths = $this->crimp_resolve_target( $attachment_id, $filesystem );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}
		$target_path = $paths['target'];
		$directory   = $paths['directory'];

		$original_bytes = filesize( $target_path );
		if ( false === $original_bytes || $original_bytes < 1 ) {
			return $this->crimp_error( 'crimp_original_unavailable', __( 'The original PDF could not be read.', 'crimp-pdf' ), 500 );
		}

		$body       = $request->get_body();
		$new_bytes  = strlen( $body );
		$preset     = $this->crimp_request_preset( $request );
		if ( ! in_array( $preset, array( 'light', 'balanced', 'strong' ), true ) ) {
			return $this->crimp_error( 'crimp_invalid_preset', __( 'A valid compression preset is required.', 'crimp-pdf' ), 400 );
		}
		if ( $new_bytes < 5 || '%PDF-' !== substr( $body, 0, 5 ) ) {
			return $this->crimp_error( 'crimp_invalid_pdf_payload', __( 'The submitted data is not a PDF file.', 'crimp-pdf' ), 400 );
		}
		if ( ! $this->crimp_is_below_savings_threshold( $new_bytes, $original_bytes ) ) {
			return $this->crimp_error( 'crimp_not_smaller', __( 'The replacement must save at least 5% of the original file size.', 'crimp-pdf' ), 400 );
		}

		$temp_path = $this->crimp_write_temp_file( $filesystem, $directory, $body, $paths['permissions'] );
		if ( is_wp_error( $temp_path ) ) {
			return $temp_path;
		}

		$mime_check = wp_check_filetype_and_ext(
			$temp_path,
			basename( $target_path ),
			array( 'pdf' => 'application/pdf' )
		);
		if ( 'pdf' !== $mime_check['ext'] || 'application/pdf' !== $mime_check['type'] ) {
			$this->crimp_remove_file( $temp_path );
			return $this->crimp_error( 'crimp_invalid_pdf_type', __( 'The replacement file did not pass WordPress PDF validation.', 'crimp-pdf' ), 400 );
		}

		$backup_created = false;
		if ( $this->crimp_backup_enabled() ) {
			$backup_path = $target_path . '.orig.pdf';
			if ( file_exists( $backup_path ) || is_link( $backup_path ) ) {
				$this->crimp_remove_file( $temp_path );
				return $this->crimp_error( 'crimp_backup_exists', __( 'A backup already exists for this PDF. Remove it before replacing the file again.', 'crimp-pdf' ), 409 );
			}
			$backup_created = $this->crimp_create_backup( $filesystem, $target_path, $backup_path, $directory, $paths['permissions'] );
			if ( is_wp_error( $backup_created ) ) {
				$this->crimp_remove_file( $temp_path );
				return $backup_created;
			}
		}

		if ( ! $filesystem->move( $temp_path, $target_path, true ) ) {
			$this->crimp_remove_file( $temp_path );
			if ( $backup_created ) {
				$this->crimp_remove_file( $backup_path );
			}
			return $this->crimp_error( 'crimp_replace_failed', __( 'The PDF could not be replaced. The original file is unchanged.', 'crimp-pdf' ), 500 );
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}
		$metadata['filesize'] = $new_bytes;
		wp_update_attachment_metadata( $attachment_id, $metadata );

		$stats = array(
			'original_bytes'   => (int) $original_bytes,
			'compressed_bytes' => (int) $new_bytes,
			'preset'           => $preset,
			'timestamp'        => current_time( 'mysql', true ),
		);
		update_post_meta( $attachment_id, '_crimp_stats', $stats );

		return rest_ensure_response(
			array(
				'id'               => $attachment_id,
				'status'           => 'replaced',
				'originalBytes'    => (int) $original_bytes,
				'compressedBytes'  => (int) $new_bytes,
				'bytesSaved'       => (int) $original_bytes - $new_bytes,
				'preset'           => $preset,
				'backupCreated'    => (bool) $backup_created,
			)
		);
	}

	/** Atomically restore an attachment from its .orig.pdf backup. */
	public function crimp_restore_pdf( $request ) {
		$attachment_id = absint( $request['id'] );
		$attachment    = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return $this->crimp_error( 'crimp_attachment_not_found', __( 'The requested media file was not found.', 'crimp-pdf' ), 404 );
		}
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return $this->crimp_error( 'crimp_attachment_not_pdf', __( 'Only PDF attachments can be restored.', 'crimp-pdf' ), 400 );
		}

		$filesystem = $this->crimp_get_filesystem();
		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		$paths = $this->crimp_resolve_target( $attachment_id, $filesystem );
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}
		$target_path = $paths['target'];
		$backup_path = $target_path . '.orig.pdf';

		if ( ! file_exists( $backup_path ) || is_link( $backup_path ) || ! is_file( $backup_path ) || ! is_readable( $backup_path ) ) {
			return $this->crimp_error( 'crimp_backup_not_found', __( 'No backup file was found for this PDF.', 'crimp-pdf' ), 404 );
		}

		$mime_check = wp_check_filetype_and_ext(
			$backup_path,
			basename( $target_path ),
			array( 'pdf' => 'application/pdf' )
		);
		if ( 'pdf' !== $mime_check['ext'] || 'application/pdf' !== $mime_check['type'] ) {
			return $this->crimp_error( 'crimp_invalid_pdf_type', __( 'The backup file did not pass WordPress PDF validation.', 'crimp-pdf' ), 400 );
		}

		if ( ! $filesystem->move( $backup_path, $target_path, true ) ) {
			return $this->crimp_error( 'crimp_restore_failed', __( 'The original PDF could not be restored.', 'crimp-pdf' ), 500 );
		}

		clearstatcache( true, $target_path );
		$restored_bytes = filesize( $target_path );
		if ( false !== $restored_bytes ) {
			$metadata = wp_get_attachment_metadata( $attachment_id );
			if ( ! is_array( $metadata ) ) {
				$metadata = array();
			}
			$metadata['filesize'] = (int) $restored_bytes;
			wp_update_attachment_metadata( $attachment_id, $metadata );
		}

		delete_post_meta( $attachment_id, '_crimp_stats' );

		return rest_ensure_response(
			array(
				'id'            => $attachment_id,
				'status'        => 'restored',
				'restoredBytes' => false === $restored_bytes ? 0 : (int) $restored_bytes,
			)
		);
	}

	/** Record that an attachment was checked and left unchanged as already optimal or protected. */
	public function crimp_mark_optimal_pdf( $request ) {
		$attachment_id = absint( $request['id'] );
		$attachment    = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return $this->crimp_error( 'crimp_attachment_not_found', __( 'The requested media file was not found.', 'crimp-pdf' ), 404 );
		}
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return $this->crimp_error( 'crimp_attachment_not_pdf', __( 'Only PDF attachments can be updated.', 'crimp-pdf' ), 400 );
		}

		$existing = get_post_meta( $attachment_id, '_crimp_stats', true );
		if ( is_array( $existing ) && isset( $existing['compressed_bytes'] ) ) {
			return rest_ensure_response(
				array(
					'id'     => $attachment_id,
					'status' => 'optimized',
				)
			);
		}

		$preset = $this->crimp_request_preset( $request );
		if ( ! in_array( $preset, array( 'light', 'balanced', 'strong' ), true ) ) {
			$preset = 'balanced';
		}

		$payload         = json_decode( (string) $request->get_body(), true );
		$detail          = is_array( $payload ) && isset( $payload['detail'] ) && is_string( $payload['detail'] )
			? sanitize_key( $payload['detail'] )
			: 'already_optimal';
		$allowed_details = array( 'already_optimal', 'no_supported_changes', 'below_savings_threshold', 'skipped_protected' );
		if ( ! in_array( $detail, $allowed_details, true ) ) {
			$detail = 'already_optimal';
		}

		update_post_meta(
			$attachment_id,
			'_crimp_stats',
			array(
				'status'    => 'optimal',
				'detail'    => $detail,
				'preset'    => $preset,
				'timestamp' => current_time( 'mysql', true ),
			)
		);

		return rest_ensure_response(
			array(
				'id'     => $attachment_id,
				'status' => 'optimal',
				'detail' => $detail,
				'preset' => $preset,
			)
		);
	}

	/** Record compression stats for an attachment compressed in the browser before upload. */
	public function crimp_record_stats( $request ) {
		$attachment_id = absint( $request['id'] );
		$attachment    = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
			return $this->crimp_error( 'crimp_attachment_not_found', __( 'The requested media file was not found.', 'crimp-pdf' ), 404 );
		}
		if ( 'application/pdf' !== get_post_mime_type( $attachment_id ) ) {
			return $this->crimp_error( 'crimp_attachment_not_pdf', __( 'Only PDF attachments can be updated.', 'crimp-pdf' ), 400 );
		}

		$original_bytes   = absint( $request->get_param( 'original_bytes' ) );
		$compressed_bytes = absint( $request->get_param( 'compressed_bytes' ) );
		$raw_preset       = $request->get_param( 'preset' );
		$preset           = is_string( $raw_preset ) ? sanitize_key( $raw_preset ) : '';

		if ( ! in_array( $preset, array( 'light', 'balanced', 'strong' ), true ) ) {
			return $this->crimp_error( 'crimp_invalid_preset', __( 'A valid compression preset is required.', 'crimp-pdf' ), 400 );
		}
		if ( $compressed_bytes < 1 || $original_bytes <= $compressed_bytes ) {
			return $this->crimp_error( 'crimp_invalid_stats', __( 'Original size must be greater than compressed size.', 'crimp-pdf' ), 400 );
		}

		$stats = array(
			'original_bytes'   => $original_bytes,
			'compressed_bytes' => $compressed_bytes,
			'preset'           => $preset,
			'timestamp'        => current_time( 'mysql', true ),
		);
		update_post_meta( $attachment_id, '_crimp_stats', $stats );

		return rest_ensure_response(
			array(
				'id'              => $attachment_id,
				'status'          => 'recorded',
				'originalBytes'   => $original_bytes,
				'compressedBytes' => $compressed_bytes,
				'preset'          => $preset,
			)
		);
	}

	/** Initialize the WordPress filesystem abstraction for REST requests. */
	private function crimp_get_filesystem() {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}
		if ( ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			return $this->crimp_error(
				'crimp_filesystem_unavailable',
				__( 'The WordPress filesystem is unavailable.', 'crimp-pdf' ),
				500
			);
		}
		return $wp_filesystem;
	}

	/** Resolve the attachment file without accepting any client-supplied path. */
	private function crimp_resolve_target( $attachment_id, $filesystem ) {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return $this->crimp_error( 'crimp_uploads_unavailable', __( 'The uploads directory is unavailable.', 'crimp-pdf' ), 500 );
		}

		$base_real   = realpath( $uploads['basedir'] );
		$stored_path = get_attached_file( $attachment_id );
		if ( false === $base_real || ! is_string( $stored_path ) || '' === $stored_path || is_link( $stored_path ) ) {
			return $this->crimp_error( 'crimp_invalid_target', __( 'The media file path is not valid.', 'crimp-pdf' ), 403 );
		}

		$target_real = realpath( $stored_path );
		if ( false === $target_real || ! is_file( $target_real ) || ! is_readable( $target_real ) || ! $filesystem->is_writable( $target_real ) ) {
			return $this->crimp_error( 'crimp_invalid_target', __( 'The media file is not available for replacement.', 'crimp-pdf' ), 403 );
		}

		$base_prefix = trailingslashit( $base_real );
		$target_cmp  = $target_real;
		$prefix_cmp  = $base_prefix;
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$target_cmp = strtolower( $target_cmp );
			$prefix_cmp = strtolower( $prefix_cmp );
		}
		if ( 0 !== strncmp( $target_cmp, $prefix_cmp, strlen( $prefix_cmp ) ) ) {
			return $this->crimp_error( 'crimp_invalid_target', __( 'The media file is outside the uploads directory.', 'crimp-pdf' ), 403 );
		}

		$directory = realpath( dirname( $target_real ) );
		if ( false === $directory || $directory !== dirname( $target_real ) || ! $filesystem->is_writable( $directory ) ) {
			return $this->crimp_error( 'crimp_invalid_target', __( 'The media directory is not available for replacement.', 'crimp-pdf' ), 403 );
		}

		$permissions = fileperms( $target_real );
		return array(
			'target'      => $target_real,
			'directory'   => $directory,
			'permissions' => false === $permissions ? 0644 : ( $permissions & 0777 ),
		);
	}

	/** Write complete bytes to a same-directory temp file via WP_Filesystem. */
	private function crimp_write_temp_file( $filesystem, $directory, $bytes, $permissions ) {
		$temp_path = @tempnam( $directory, self::TEMP_PREFIX );
		if ( false === $temp_path || realpath( dirname( $temp_path ) ) !== $directory ) {
			if ( is_string( $temp_path ) ) {
				$this->crimp_remove_file( $temp_path );
			}
			return $this->crimp_error( 'crimp_temp_unavailable', __( 'A temporary file could not be created beside the PDF.', 'crimp-pdf' ), 500 );
		}

		$written = $filesystem->put_contents( $temp_path, $bytes, $permissions );
		clearstatcache( true, $temp_path );
		if ( ! $written || strlen( $bytes ) !== @filesize( $temp_path ) ) {
			$this->crimp_remove_file( $temp_path );
			return $this->crimp_error( 'crimp_temp_write_failed', __( 'The replacement file could not be written safely.', 'crimp-pdf' ), 500 );
		}

		return $temp_path;
	}

	/** Create a complete backup through a temporary file and same-directory move. */
	private function crimp_create_backup( $filesystem, $target_path, $backup_path, $directory, $permissions ) {
		$backup_temp = @tempnam( $directory, self::TEMP_PREFIX );
		if ( false === $backup_temp || realpath( dirname( $backup_temp ) ) !== $directory ) {
			if ( is_string( $backup_temp ) ) {
				$this->crimp_remove_file( $backup_temp );
			}
			return $this->crimp_error( 'crimp_backup_failed', __( 'The original PDF backup could not be created.', 'crimp-pdf' ), 500 );
		}

		$source_size = filesize( $target_path );
		$copied      = $filesystem->copy( $target_path, $backup_temp, true, $permissions );
		clearstatcache( true, $backup_temp );
		$backup_size = @filesize( $backup_temp );
		if ( ! $copied || false === $source_size || $source_size !== $backup_size || ! $filesystem->move( $backup_temp, $backup_path, true ) ) {
			$this->crimp_remove_file( $backup_temp );
			return $this->crimp_error( 'crimp_backup_failed', __( 'The original PDF backup could not be completed.', 'crimp-pdf' ), 500 );
		}

		return true;
	}

	private function crimp_backup_enabled() {
		$settings = class_exists( 'Crimp_Admin' ) ? Crimp_Admin::crimp_get_settings() : array();
		return isset( $settings['keep_backup'] ) && true === $settings['keep_backup'];
	}

	private function crimp_request_preset( $request ) {
		$preset = $request->get_header( 'X-Crimp-Preset' );
		if ( ! is_string( $preset ) || '' === $preset ) {
			$settings = class_exists( 'Crimp_Admin' ) ? Crimp_Admin::crimp_get_settings() : array();
			$preset   = isset( $settings['preset'] ) ? $settings['preset'] : 'balanced';
		}
		return sanitize_key( $preset );
	}

	private function crimp_is_below_savings_threshold( $new_bytes, $original_bytes ) {
		return $new_bytes < $original_bytes - intdiv( $original_bytes, 20 );
	}

	private function crimp_remove_file( $path ) {
		if ( is_string( $path ) && ( file_exists( $path ) || is_link( $path ) ) ) {
			wp_delete_file( $path );
		}
	}

	private function crimp_error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}

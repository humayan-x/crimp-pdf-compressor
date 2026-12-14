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

		$paths = $this->crimp_resolve_target( $attachment_id );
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

		$temp_path = $this->crimp_write_temp_file( $directory, $body, $paths['permissions'] );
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
			$backup_created = $this->crimp_create_backup( $target_path, $backup_path, $directory, $paths['permissions'] );
			if ( is_wp_error( $backup_created ) ) {
				$this->crimp_remove_file( $temp_path );
				return $backup_created;
			}
		}

		if ( ! @rename( $temp_path, $target_path ) ) {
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

		$paths = $this->crimp_resolve_target( $attachment_id );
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

		if ( ! @rename( $backup_path, $target_path ) ) {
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

	/** Resolve the attachment file without accepting any client-supplied path. */
	private function crimp_resolve_target( $attachment_id ) {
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
		if ( false === $target_real || ! is_file( $target_real ) || ! is_readable( $target_real ) || ! is_writable( $target_real ) ) {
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
		if ( false === $directory || $directory !== dirname( $target_real ) || ! is_writable( $directory ) ) {
			return $this->crimp_error( 'crimp_invalid_target', __( 'The media directory is not available for replacement.', 'crimp-pdf' ), 403 );
		}

		$permissions = fileperms( $target_real );
		return array(
			'target'      => $target_real,
			'directory'   => $directory,
			'permissions' => false === $permissions ? 0644 : ( $permissions & 0777 ),
		);
	}

	/** Write complete bytes to a same-directory temp file and flush it. */
	private function crimp_write_temp_file( $directory, $bytes, $permissions ) {
		$temp_path = @tempnam( $directory, self::TEMP_PREFIX );
		if ( false === $temp_path || realpath( dirname( $temp_path ) ) !== $directory ) {
			if ( is_string( $temp_path ) ) {
				$this->crimp_remove_file( $temp_path );
			}
			return $this->crimp_error( 'crimp_temp_unavailable', __( 'A temporary file could not be created beside the PDF.', 'crimp-pdf' ), 500 );
		}

		$handle = @fopen( $temp_path, 'wb' );
		if ( false === $handle ) {
			$this->crimp_remove_file( $temp_path );
			return $this->crimp_error( 'crimp_temp_unavailable', __( 'The replacement could not be staged safely.', 'crimp-pdf' ), 500 );
		}

		$length  = strlen( $bytes );
		$written = 0;
		while ( $written < $length ) {
			$count = @fwrite( $handle, substr( $bytes, $written ) );
			if ( false === $count || 0 === $count ) {
				$written = -1;
				break;
			}
			$written += $count;
		}
		$flushed = ( -1 !== $written ) && @fflush( $handle );
		if ( $flushed && function_exists( 'fsync' ) ) {
			$flushed = @fsync( $handle );
		}
		$closed = @fclose( $handle );
		if ( ! $flushed || ! $closed || $length !== @filesize( $temp_path ) || ! @chmod( $temp_path, $permissions ) ) {
			$this->crimp_remove_file( $temp_path );
			return $this->crimp_error( 'crimp_temp_write_failed', __( 'The replacement file could not be written safely.', 'crimp-pdf' ), 500 );
		}

		return $temp_path;
	}

	/** Create a complete backup through a temporary file and same-directory rename. */
	private function crimp_create_backup( $target_path, $backup_path, $directory, $permissions ) {
		$backup_temp = @tempnam( $directory, self::TEMP_PREFIX );
		if ( false === $backup_temp || realpath( dirname( $backup_temp ) ) !== $directory ) {
			if ( is_string( $backup_temp ) ) {
				$this->crimp_remove_file( $backup_temp );
			}
			return $this->crimp_error( 'crimp_backup_failed', __( 'The original PDF backup could not be created.', 'crimp-pdf' ), 500 );
		}

		$source_size = filesize( $target_path );
		$copied      = @copy( $target_path, $backup_temp );
		$backup_size = @filesize( $backup_temp );
		if ( ! $copied || false === $source_size || $source_size !== $backup_size || ! @chmod( $backup_temp, $permissions ) || ! @rename( $backup_temp, $backup_path ) ) {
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
			@unlink( $path );
		}
	}

	private function crimp_error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}

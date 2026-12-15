<?php
/** Admin settings, Media menu page, and scoped asset loading. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Crimp_Admin {
	private $crimp_page_hook = '';

	/** Register hooks owned by the WordPress admin integration. */
	public function crimp_register_hooks() {
	add_action( 'admin_init', array( $this, 'crimp_register_settings' ) );
	add_action( 'admin_menu', array( $this, 'crimp_register_menu' ) );
	add_action( 'admin_enqueue_scripts', array( $this, 'crimp_enqueue_assets' ) );
	}

	/** Canonical settings defaults. */
	public static function crimp_default_settings() {
		return array(
			'preset'        => 'balanced',
			'auto_compress' => true,
			'strip_meta'    => true,
			'keep_backup'   => true,
			'min_size_kb'   => 200,
		);
	}

	/** Return sanitized settings, even if the stored option was edited manually. */
	public static function crimp_get_settings() {
		$stored = get_option( CRIMP_PDF_OPTION, self::crimp_default_settings() );
		return self::crimp_normalize_settings( $stored );
	}

	/** Normalize stored values to the strict settings schema. */
	public static function crimp_normalize_settings( $settings ) {
		$defaults = self::crimp_default_settings();
		if ( ! is_array( $settings ) ) {
			return $defaults;
		}

		$preset = isset( $settings['preset'] ) && is_string( $settings['preset'] )
			? sanitize_key( $settings['preset'] )
			: '';
		if ( ! in_array( $preset, array( 'light', 'balanced', 'strong' ), true ) ) {
			$preset = $defaults['preset'];
		}

		$min_size_kb = array_key_exists( 'min_size_kb', $settings )
			? min( 10240, max( 0, absint( $settings['min_size_kb'] ) ) )
			: $defaults['min_size_kb'];

		return array(
			'preset'        => $preset,
			'auto_compress' => self::crimp_to_boolean( $settings, 'auto_compress', $defaults['auto_compress'] ),
			'strip_meta'    => self::crimp_to_boolean( $settings, 'strip_meta', $defaults['strip_meta'] ),
			'keep_backup'   => self::crimp_to_boolean( $settings, 'keep_backup', $defaults['keep_backup'] ),
			'min_size_kb'   => $min_size_kb,
		);
	}

	private static function crimp_to_boolean( $settings, $key, $default ) {
		if ( ! array_key_exists( $key, $settings ) ) {
			return $default;
		}
		$value = $settings[ $key ];
		if ( in_array( $value, array( true, 1, '1', 'on', 'yes' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( false, 0, '0', 'off', 'no' ), true ) ) {
			return false;
		}
		return $default;
	}

	/** Register one serialized option with the Settings API. */
	public function crimp_register_settings() {
		register_setting(
			'crimp_settings_group',
			CRIMP_PDF_OPTION,
			array(
				'type'              => 'array',
				'default'           => self::crimp_default_settings(),
				'sanitize_callback' => array( $this, 'crimp_sanitize_settings' ),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			'crimp_main_settings',
			__( 'Compression settings', 'crimp-pdf' ),
			'__return_false',
			CRIMP_PDF_OPTION
		);
		add_settings_field(
			'crimp_preset',
			__( 'Compression preset', 'crimp-pdf' ),
			array( $this, 'crimp_render_preset_field' ),
			CRIMP_PDF_OPTION,
			'crimp_main_settings'
		);
		add_settings_field(
			'crimp_auto_compress',
			__( 'Auto-compress on upload', 'crimp-pdf' ),
			array( $this, 'crimp_render_auto_field' ),
			CRIMP_PDF_OPTION,
			'crimp_main_settings'
		);
		add_settings_field(
			'crimp_strip_meta',
			__( 'Strip PDF metadata and thumbnails', 'crimp-pdf' ),
			array( $this, 'crimp_render_metadata_field' ),
			CRIMP_PDF_OPTION,
			'crimp_main_settings'
		);
		add_settings_field(
			'crimp_keep_backup',
			__( 'Keep an original backup', 'crimp-pdf' ),
			array( $this, 'crimp_render_backup_field' ),
			CRIMP_PDF_OPTION,
			'crimp_main_settings'
		);
	}

	/** Reject unsupported values and preserve each previous valid setting. */
	public function crimp_sanitize_settings( $input ) {
		$current = self::crimp_get_settings();
		if ( ! is_array( $input ) ) {
			add_settings_error( CRIMP_PDF_OPTION, 'crimp_invalid_settings', __( 'Settings were not saved because the submitted values were invalid.', 'crimp-pdf' ) );
			return $current;
		}
		$input   = wp_unslash( $input );
		$updated = $current;

		if ( array_key_exists( 'preset', $input ) ) {
			$preset = is_string( $input['preset'] ) ? sanitize_key( $input['preset'] ) : '';
			if ( in_array( $preset, array( 'light', 'balanced', 'strong' ), true ) ) {
				$updated['preset'] = $preset;
			} else {
				add_settings_error( CRIMP_PDF_OPTION, 'crimp_invalid_preset', __( 'The selected preset is not available. Your previous preset was kept.', 'crimp-pdf' ) );
			}
		}

		foreach ( array( 'auto_compress', 'strip_meta', 'keep_backup' ) as $crimp_key ) {
			if ( ! array_key_exists( $crimp_key, $input ) ) {
				continue;
			}
			$value = $input[ $crimp_key ];
			if ( in_array( $value, array( true, 1, '1', 'on', 'yes' ), true ) ) {
				$updated[ $crimp_key ] = true;
			} elseif ( in_array( $value, array( false, 0, '0', 'off', 'no' ), true ) ) {
				$updated[ $crimp_key ] = false;
			} else {
				add_settings_error( CRIMP_PDF_OPTION, 'crimp_invalid_toggle', __( 'An invalid toggle value was submitted. Your previous setting was kept.', 'crimp-pdf' ) );
			}
		}

		if ( array_key_exists( 'min_size_kb', $input ) ) {
			$updated['min_size_kb'] = min( 10240, max( 0, absint( $input['min_size_kb'] ) ) );
		}

		return $updated;
	}

	/** Add Crimp beneath Media; Settings API writes are restricted to admins. */
	public function crimp_register_menu() {
		$this->crimp_page_hook = add_media_page(
			__( 'Crimp PDF Compression', 'crimp-pdf' ),
			__( 'Crimp PDF', 'crimp-pdf' ),
			'manage_options',
			'crimp',
			array( $this, 'crimp_render_page' )
		);
	}

	/** Render settings and the existing-PDF compression queue. */
	public function crimp_render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage Crimp settings.', 'crimp-pdf' ) );
		}
		$settings = self::crimp_get_settings();
		?>
		<div class="wrap crimp-admin">
			<div class="crimp-header">
				<div class="crimp-header-title">
					<h1><?php echo esc_html__( 'Crimp PDF Compression', 'crimp-pdf' ); ?></h1>
					<p class="crimp-header-subtitle"><?php echo esc_html__( 'Everything runs locally in your browser with WebAssembly, with zero external uploads.', 'crimp-pdf' ); ?></p>
				</div>
				<div class="crimp-header-actions">
					<a href="mailto:humayanx@exammint.in" class="crimp-contact-btn"><?php echo esc_html__( 'Contact', 'crimp-pdf' ); ?></a>
					<span class="crimp-version-badge"><?php echo esc_html( 'v' . CRIMP_PDF_VERSION ); ?></span>
				</div>
			</div>
			<?php settings_errors( CRIMP_PDF_OPTION ); ?>
			<?php $this->crimp_render_backup_notice(); ?>
			<div class="crimp-card crimp-settings-card">
				<form action="options.php" method="post" class="crimp-settings-form">
					<?php settings_fields( 'crimp_settings_group' ); ?>
					<div class="crimp-card-header crimp-settings-header">
						<h2><?php echo esc_html__( 'Compression settings', 'crimp-pdf' ); ?></h2>
						<?php submit_button( __( 'Save settings', 'crimp-pdf' ), 'primary', 'submit', false ); ?>
					</div>
					<div class="crimp-settings-grid">
						<div class="crimp-setting-card">
							<div class="crimp-setting-copy">
								<label class="crimp-setting-title" for="crimp-preset"><?php echo esc_html__( 'Compression preset', 'crimp-pdf' ); ?></label>
								<p class="crimp-setting-desc"><?php echo esc_html__( 'Max image size and JPEG quality', 'crimp-pdf' ); ?></p>
							</div>
							<div class="crimp-setting-control">
								<select id="crimp-preset" name="<?php echo esc_attr( CRIMP_PDF_OPTION ); ?>[preset]">
									<option value="light" <?php selected( $settings['preset'], 'light' ); ?>><?php echo esc_html__( 'Light (2200px / Q82)', 'crimp-pdf' ); ?></option>
									<option value="balanced" <?php selected( $settings['preset'], 'balanced' ); ?>><?php echo esc_html__( 'Balanced (1600px / Q72)', 'crimp-pdf' ); ?></option>
									<option value="strong" <?php selected( $settings['preset'], 'strong' ); ?>><?php echo esc_html__( 'Strong (1200px / Q60)', 'crimp-pdf' ); ?></option>
								</select>
							</div>
						</div>
						<div class="crimp-setting-card">
							<div class="crimp-setting-copy">
								<label class="crimp-setting-title" for="crimp-auto-compress"><?php echo esc_html__( 'Auto-compress on upload', 'crimp-pdf' ); ?></label>
								<p class="crimp-setting-desc"><?php echo esc_html__( 'Optimize new PDFs before upload', 'crimp-pdf' ); ?></p>
							</div>
							<div class="crimp-setting-control">
								<?php $this->crimp_render_toggle( 'auto_compress', $settings['auto_compress'], 'crimp-auto-compress', __( 'Auto-compress on upload', 'crimp-pdf' ) ); ?>
							</div>
						</div>
						<div class="crimp-setting-card">
							<div class="crimp-setting-copy">
								<label class="crimp-setting-title" for="crimp-strip-meta"><?php echo esc_html__( 'Strip metadata & thumbnails', 'crimp-pdf' ); ?></label>
								<p class="crimp-setting-desc"><?php echo esc_html__( 'Remove XMP metadata and page thumbs', 'crimp-pdf' ); ?></p>
							</div>
							<div class="crimp-setting-control">
								<?php $this->crimp_render_toggle( 'strip_meta', $settings['strip_meta'], 'crimp-strip-meta', __( 'Strip metadata and thumbnails', 'crimp-pdf' ) ); ?>
							</div>
						</div>
						<div class="crimp-setting-card">
							<div class="crimp-setting-copy">
								<label class="crimp-setting-title" for="crimp-keep-backup"><?php echo esc_html__( 'Keep original backup', 'crimp-pdf' ); ?></label>
								<p class="crimp-setting-desc"><?php echo esc_html__( 'Store original copy beside optimized PDF', 'crimp-pdf' ); ?></p>
							</div>
							<div class="crimp-setting-control">
								<?php $this->crimp_render_toggle( 'keep_backup', $settings['keep_backup'], 'crimp-keep-backup', __( 'Keep original backup', 'crimp-pdf' ) ); ?>
							</div>
						</div>
						<div class="crimp-setting-card">
							<div class="crimp-setting-copy">
								<label class="crimp-setting-title" for="crimp-min-size-kb"><?php echo esc_html__( 'Skip PDFs under', 'crimp-pdf' ); ?></label>
								<p class="crimp-setting-desc"><?php echo esc_html__( 'Ignore PDFs smaller than this size on upload, manual compression, and the Crimp PDF page (0 = off)', 'crimp-pdf' ); ?></p>
							</div>
							<div class="crimp-setting-control crimp-number-control">
								<input type="number" id="crimp-min-size-kb" name="<?php echo esc_attr( CRIMP_PDF_OPTION ); ?>[min_size_kb]" min="0" max="10240" step="50" value="<?php echo esc_attr( (string) $settings['min_size_kb'] ); ?>">
								<span class="crimp-unit"><?php echo esc_html__( 'KB', 'crimp-pdf' ); ?></span>
							</div>
						</div>
					</div>
				</form>
			</div>
			<?php Crimp_Media_Admin::crimp_render_library_panel(); ?>
		</div>
		<?php
	}

	public function crimp_render_preset_field() {
		$settings = self::crimp_get_settings();
		?>
		<select id="crimp-preset" name="<?php echo esc_attr( CRIMP_PDF_OPTION ); ?>[preset]">
			<option value="light" <?php selected( $settings['preset'], 'light' ); ?>><?php echo esc_html__( 'Light (2200 px / Q82)', 'crimp-pdf' ); ?></option>
			<option value="balanced" <?php selected( $settings['preset'], 'balanced' ); ?>><?php echo esc_html__( 'Balanced (1600 px / Q72)', 'crimp-pdf' ); ?></option>
			<option value="strong" <?php selected( $settings['preset'], 'strong' ); ?>><?php echo esc_html__( 'Strong (1200 px / Q60)', 'crimp-pdf' ); ?></option>
		</select>
		<p class="description"><?php echo esc_html__( 'Choose how aggressively embedded images are downsampled and recompressed.', 'crimp-pdf' ); ?></p>
		<?php
	}

	public function crimp_render_auto_field() {
		$settings = self::crimp_get_settings();
		$this->crimp_render_toggle( 'auto_compress', $settings['auto_compress'] );
		?><p class="description"><?php echo esc_html__( 'Automatically optimize new PDFs in your browser before WordPress saves them.', 'crimp-pdf' ); ?></p><?php
	}

	public function crimp_render_metadata_field() {
		$settings = self::crimp_get_settings();
		$this->crimp_render_toggle( 'strip_meta', $settings['strip_meta'] );
		?><p class="description"><?php echo esc_html__( 'Remove embedded XMP metadata, piece info, and page thumbnails to reduce file size.', 'crimp-pdf' ); ?></p><?php
	}

	public function crimp_render_backup_field() {
		$settings = self::crimp_get_settings();
		$this->crimp_render_toggle( 'keep_backup', $settings['keep_backup'] );
		?><p class="description"><?php echo esc_html__( 'Save a copy of the original PDF beside the optimized file. Delete backups below to re-optimize.', 'crimp-pdf' ); ?></p><?php
	}

	private function crimp_render_backup_notice() {
		if ( ! isset( $_GET['crimp_backups_deleted'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only redirect result.
			return;
		}
		$deleted = absint( $_GET['crimp_backups_deleted'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$failed  = isset( $_GET['crimp_backups_failed'] ) ? absint( $_GET['crimp_backups_failed'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$class   = $failed > 0 ? 'notice notice-warning is-dismissible' : 'notice notice-success is-dismissible';
		$message = sprintf(
			/* translators: %d: number of deleted backup files. */
			_n( '%d backup deleted.', '%d backups deleted.', $deleted, 'crimp-pdf' ),
			$deleted
		);
		if ( $failed > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of backup files that failed to delete. */
				_n( '%d file could not be deleted.', '%d files could not be deleted.', $failed, 'crimp-pdf' ),
				$failed
			);
		}
		printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
	}

	private function crimp_render_toggle( $key, $enabled, $id = '', $label = '' ) {
		$name = CRIMP_PDF_OPTION . '[' . $key . ']';
		?>
		<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="0">
		<label class="crimp-switch">
			<input type="checkbox"<?php echo $id ? ' id="' . esc_attr( $id ) . '"' : ''; ?> class="crimp-switch-input" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( $enabled ); ?> aria-label="<?php echo esc_attr( $label ? $label : $key ); ?>">
			<span class="crimp-switch-track" aria-hidden="true"></span>
		</label>
		<?php
	}

	private function crimp_asset_version( $relative_path ) {
		$full_path = CRIMP_PDF_DIR . ltrim( $relative_path, '/' );
		$mtime     = is_readable( $full_path ) ? filemtime( $full_path ) : false;
		return false !== $mtime ? (string) $mtime : CRIMP_PDF_VERSION;
	}

	/** Keep Crimp CSS and scripts off the public site and unrelated admin pages. */
	public function crimp_enqueue_assets( $hook_suffix ) {
		$allowed_screens = array( 'upload.php', 'media-new.php', 'post.php', 'post-new.php', 'site-editor.php', 'media_page_crimp' );
		if ( ! in_array( $hook_suffix, $allowed_screens, true ) ) {
			return;
		}

		$css_ver    = $this->crimp_asset_version( 'assets/crimp-admin.css' );
		$worker_ver = $this->crimp_asset_version( 'assets/crimp-worker.js' );
		$wasm_ver   = $this->crimp_asset_version( 'wasm/crimp_core_bg.wasm' );
		$bulk_ver   = $this->crimp_asset_version( 'assets/crimp-bulk.js' );
		$upload_ver = $this->crimp_asset_version( 'assets/crimp-upload.js' );

		wp_enqueue_style( 'crimp-admin', CRIMP_PDF_URL . 'assets/crimp-admin.css', array(), $css_ver );
		$settings = self::crimp_get_settings();
		$config   = array(
			'workerUrl' => CRIMP_PDF_URL . 'assets/crimp-worker.js?ver=' . rawurlencode( $worker_ver ),
			'wasmUrl'   => CRIMP_PDF_URL . 'wasm/crimp_core_bg.wasm?ver=' . rawurlencode( $wasm_ver ),
			'restUrl'   => rest_url( 'crimp/v1/' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'settings'  => array(
				'preset'        => $settings['preset'],
				'autoCompress'  => $settings['auto_compress'],
				'stripMeta'     => $settings['strip_meta'],
				'keepBackup'    => $settings['keep_backup'],
				'minSizeKb'     => $settings['min_size_kb'],
			),
		);

		if ( 'media_page_crimp' === $hook_suffix ) {
			wp_enqueue_script( 'crimp-bulk', CRIMP_PDF_URL . 'assets/crimp-bulk.js', array(), $bulk_ver, true );
			$paged            = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
			$config['items']  = Crimp_Media_Admin::crimp_get_page_items( $paged );
			wp_localize_script( 'crimp-bulk', 'crimpPdfConfig', $config );
			return;
		}

		if ( in_array( $hook_suffix, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_script( 'crimp-bulk', CRIMP_PDF_URL . 'assets/crimp-bulk.js', array(), $bulk_ver, true );
			wp_localize_script( 'crimp-bulk', 'crimpPdfConfig', $config );
			if ( $settings['auto_compress'] ) {
				wp_enqueue_script( 'crimp-upload', CRIMP_PDF_URL . 'assets/crimp-upload.js', array(), $upload_ver, true );
			}
			return;
		}

		if ( $settings['auto_compress'] ) {
			wp_enqueue_script( 'crimp-upload', CRIMP_PDF_URL . 'assets/crimp-upload.js', array(), $upload_ver, true );
			wp_localize_script( 'crimp-upload', 'crimpPdfConfig', $config );
		}
	}
}

<?php
/**
 * Plugin Name:       WebsiteBG – Schwarz-Weiß-Hintergrund-Diashow
 * Description:       Zeigt eine Foto- und Video-Diashow im Hintergrund der Website – in Schwarz-Weiß, weichgezeichnet und mit organisch wechselnder Unschärfe.
 * Version:           1.2.0
 * Requires at least: 5.6
 * Requires PHP:      7.2
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       websitebg
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WEBSITEBG_VERSION', '1.2.0' );
define( 'WEBSITEBG_FILE', __FILE__ );
define( 'WEBSITEBG_URL', plugin_dir_url( __FILE__ ) );

final class WebsiteBG {

	const OPTION = 'websitebg_options';
	const PAGE   = 'websitebg';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'frontend_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WEBSITEBG_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Optionen                                                            */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'images'          => '',        // Kommagetrennte Attachment-IDs (Bilder und Videos).
			'duration'        => 6,         // Sekunden, die ein Bild voll sichtbar ist.
			'video_max'       => 30,        // Maximale Abspieldauer eines Videos in Sekunden.
			'fade'            => 2,         // Sekunden für die Überblendung.
			'blur_min'        => 3,         // px.
			'blur_max'        => 14,        // px.
			'blur_speed'      => 1,         // Faktor für das Tempo der Unschärfe-Änderung.
			'image_size'      => 'large',
			'shuffle'         => 0,
			'overlay_color'   => '#ffffff',
			'overlay_opacity' => 0,         // 0–100 %.
			'transparent_bg'  => 1,
		);
	}

	public static function get_options() {
		$opts = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $opts ) ? $opts : array(), self::defaults() );
	}

	public static function get_image_ids( $opts = null ) {
		$opts = $opts ? $opts : self::get_options();
		$ids  = array_filter( array_map( 'absint', explode( ',', (string) $opts['images'] ) ) );
		return array_values( array_unique( $ids ) );
	}

	public static function sanitize( $input ) {
		$d   = self::defaults();
		$out = array();

		$ids = isset( $input['images'] ) ? explode( ',', (string) $input['images'] ) : array();
		$ids = array_filter(
			array_unique( array_map( 'absint', $ids ) ),
			function ( $id ) {
				return $id && self::media_type( $id );
			}
		);
		$out['images'] = implode( ',', $ids );

		$num = function ( $key, $min, $max ) use ( $input, $d ) {
			$v = isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? (float) $input[ $key ] : $d[ $key ];
			return max( $min, min( $max, $v ) );
		};

		$out['duration']        = $num( 'duration', 1, 120 );
		$out['fade']            = $num( 'fade', 0, 30 );
		$out['video_max']       = $num( 'video_max', 1, 600 );
		$out['blur_min']        = $num( 'blur_min', 0, 100 );
		$out['blur_max']        = $num( 'blur_max', 0, 100 );
		$out['blur_speed']      = $num( 'blur_speed', 0.1, 10 );
		$out['overlay_opacity'] = $num( 'overlay_opacity', 0, 100 );

		if ( $out['blur_min'] > $out['blur_max'] ) {
			list( $out['blur_min'], $out['blur_max'] ) = array( $out['blur_max'], $out['blur_min'] );
		}

		$sizes             = self::image_sizes();
		$out['image_size'] = isset( $input['image_size'] ) && isset( $sizes[ $input['image_size'] ] ) ? $input['image_size'] : $d['image_size'];

		$color                = isset( $input['overlay_color'] ) ? sanitize_hex_color( $input['overlay_color'] ) : '';
		$out['overlay_color'] = $color ? $color : $d['overlay_color'];

		$out['shuffle']        = empty( $input['shuffle'] ) ? 0 : 1;
		$out['transparent_bg'] = empty( $input['transparent_bg'] ) ? 0 : 1;

		return $out;
	}

	/**
	 * 'image', 'video' oder '' für nicht unterstützte Anhänge.
	 */
	public static function media_type( $id ) {
		if ( wp_attachment_is_image( $id ) ) {
			return 'image';
		}
		if ( wp_attachment_is( 'video', $id ) ) {
			return 'video';
		}
		return '';
	}

	/**
	 * Vorschaubild für die Admin-Liste.
	 */
	public static function admin_thumb( $id ) {
		if ( 'video' === self::media_type( $id ) ) {
			$poster = get_the_post_thumbnail_url( $id, 'thumbnail' );
			return $poster ? $poster : wp_mime_type_icon( $id );
		}
		return wp_get_attachment_image_url( $id, 'thumbnail' );
	}

	/**
	 * Abspielbare Quellen eines Videos, beste zuerst.
	 *
	 * iPhone-Videos (.mov, HEVC) spielen nicht in jedem Browser. Liegt im selben
	 * Upload-Ordner eine Datei mit gleichem Namen als .mp4 (H.264) oder .webm,
	 * wird sie zuerst angeboten; das Original bleibt als letzte Quelle dabei.
	 */
	public static function video_sources( $id ) {
		$url  = wp_get_attachment_url( $id );
		$file = get_attached_file( $id );
		if ( ! $url ) {
			return array();
		}

		$sources = array();
		if ( $file ) {
			$dir  = dirname( $file );
			$name = pathinfo( $file, PATHINFO_FILENAME );
			$ext  = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
			foreach ( array( 'mp4' => 'video/mp4', 'webm' => 'video/webm' ) as $alt => $mime ) {
				if ( $alt !== $ext && file_exists( "{$dir}/{$name}.{$alt}" ) ) {
					$sources[] = array(
						'src'  => trailingslashit( dirname( $url ) ) . rawurlencode( $name ) . '.' . $alt,
						'type' => $mime,
					);
				}
			}
		}

		$sources[] = array(
			'src'  => $url,
			'type' => (string) get_post_mime_type( $id ),
		);
		return $sources;
	}

	/**
	 * Standbild neben dem Video (gleicher Name, .jpg/.webp/.png), z. B. IMG_2602.jpg
	 * neben IMG_2602.mov. Wird gezeigt, solange das Video lädt oder wenn es nicht spielt.
	 */
	public static function video_poster_file( $id ) {
		$url  = wp_get_attachment_url( $id );
		$file = get_attached_file( $id );
		if ( ! $url || ! $file ) {
			return '';
		}
		$dir  = dirname( $file );
		$name = pathinfo( $file, PATHINFO_FILENAME );
		foreach ( array( 'jpg', 'webp', 'png' ) as $ext ) {
			if ( file_exists( "{$dir}/{$name}.{$ext}" ) ) {
				return trailingslashit( dirname( $url ) ) . rawurlencode( $name ) . '.' . $ext;
			}
		}
		return '';
	}

	/**
	 * Video, das nur als .mov/QuickTime vorliegt (ohne MP4/WebM daneben).
	 */
	public static function is_mov_only( $id ) {
		if ( 'video' !== self::media_type( $id ) ) {
			return false;
		}
		$sources = self::video_sources( $id );
		return 1 === count( $sources ) && 'video/quicktime' === $sources[0]['type'];
	}

	public static function image_sizes() {
		$sizes = array();
		foreach ( get_intermediate_image_sizes() as $s ) {
			$sizes[ $s ] = $s;
		}
		$sizes['full'] = __( 'Original (full)', 'websitebg' );
		return $sizes;
	}

	/* ------------------------------------------------------------------ */
	/* Admin                                                               */
	/* ------------------------------------------------------------------ */

	public static function admin_menu() {
		add_options_page(
			__( 'Hintergrund-Diashow', 'websitebg' ),
			__( 'Hintergrund-Diashow', 'websitebg' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	public static function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Einstellungen', 'websitebg' ) . '</a>' );
		return $links;
	}

	public static function admin_assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'websitebg-admin', WEBSITEBG_URL . 'assets/admin.css', array(), WEBSITEBG_VERSION );
		wp_enqueue_script( 'websitebg-admin', WEBSITEBG_URL . 'assets/admin.js', array( 'jquery', 'jquery-ui-sortable' ), WEBSITEBG_VERSION, true );
		wp_localize_script(
			'websitebg-admin',
			'websitebgAdmin',
			array(
				'frameTitle'  => __( 'Bilder und Videos für die Hintergrund-Diashow wählen', 'websitebg' ),
				'frameButton' => __( 'Hinzufügen', 'websitebg' ),
				'remove'      => __( 'Entfernen', 'websitebg' ),
				'confirmAll'  => __( 'Wirklich alle Bilder aus der Diashow entfernen?', 'websitebg' ),
			)
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o    = self::get_options();
		$ids  = self::get_image_ids( $o );
		$name = self::OPTION;
		?>
		<div class="wrap websitebg-admin">
			<h1><?php esc_html_e( 'Hintergrund-Diashow', 'websitebg' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>

				<h2><?php esc_html_e( 'Bilder & Videos', 'websitebg' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Reihenfolge per Drag & Drop ändern. Bilder und Videos werden automatisch in Schwarz-Weiß und weichgezeichnet angezeigt. Videos laufen stumm.', 'websitebg' ); ?></p>

				<?php $mov_count = count( array_filter( $ids, array( __CLASS__, 'is_mov_only' ) ) ); ?>
				<?php if ( $mov_count ) : ?>
					<div class="notice notice-warning inline"><p>
						<?php
						printf(
							/* translators: %d: number of videos */
							esc_html( _n( '%d Video liegt nur als .mov (iPhone/HEVC) vor.', '%d Videos liegen nur als .mov (iPhone/HEVC) vor.', $mov_count, 'websitebg' ) ),
							(int) $mov_count
						);
						echo ' ';
						esc_html_e( 'Firefox, viele Android-Geräte und manche Chrome-Versionen können sie nicht abspielen und überspringen sie. Lege eine MP4-Fassung (H.264) mit gleichem Dateinamen in denselben Upload-Ordner, z. B. IMG_2602.mp4 neben IMG_2602.mov – sie wird dann automatisch zuerst verwendet. Ein Standbild mit gleichem Namen (IMG_2602.jpg) wird angezeigt, solange das Video lädt. Markierte Vorschaubilder (gelber Rand) sind betroffen.', 'websitebg' );
						?>
					</p></div>
				<?php endif; ?>

				<ul id="websitebg-image-list" class="websitebg-image-list">
					<?php foreach ( $ids as $id ) : ?>
						<?php $thumb = self::admin_thumb( $id ); ?>
						<?php if ( $thumb ) : ?>
							<?php $mov_only = self::is_mov_only( $id ); ?>
							<li data-id="<?php echo esc_attr( $id ); ?>" class="<?php echo esc_attr( trim( ( 'video' === self::media_type( $id ) ? 'is-video' : '' ) . ( $mov_only ? ' is-mov-only' : '' ) ) ); ?>"<?php echo $mov_only ? ' title="' . esc_attr__( 'Nur .mov: spielt nicht in jedem Browser', 'websitebg' ) . '"' : ''; ?>>
								<img src="<?php echo esc_url( $thumb ); ?>" alt="" />
								<button type="button" class="websitebg-remove" aria-label="<?php esc_attr_e( 'Entfernen', 'websitebg' ); ?>">&times;</button>
							</li>
						<?php endif; ?>
					<?php endforeach; ?>
				</ul>
				<input type="hidden" id="websitebg-images" name="<?php echo esc_attr( $name ); ?>[images]" value="<?php echo esc_attr( implode( ',', $ids ) ); ?>" />
				<p>
					<button type="button" class="button button-secondary" id="websitebg-add"><?php esc_html_e( 'Bilder/Videos hinzufügen …', 'websitebg' ); ?></button>
					<button type="button" class="button-link button-link-delete" id="websitebg-clear"><?php esc_html_e( 'Alle entfernen', 'websitebg' ); ?></button>
				</p>

				<h2><?php esc_html_e( 'Ablauf', 'websitebg' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="websitebg-duration"><?php esc_html_e( 'Anzeigedauer pro Bild', 'websitebg' ); ?></label></th>
						<td><input type="number" id="websitebg-duration" name="<?php echo esc_attr( $name ); ?>[duration]" value="<?php echo esc_attr( $o['duration'] ); ?>" min="1" max="120" step="0.5" class="small-text" /> <?php esc_html_e( 'Sekunden', 'websitebg' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="websitebg-fade"><?php esc_html_e( 'Dauer der Überblendung', 'websitebg' ); ?></label></th>
						<td><input type="number" id="websitebg-fade" name="<?php echo esc_attr( $name ); ?>[fade]" value="<?php echo esc_attr( $o['fade'] ); ?>" min="0" max="30" step="0.5" class="small-text" /> <?php esc_html_e( 'Sekunden', 'websitebg' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="websitebg-video-max"><?php esc_html_e( 'Max. Abspieldauer pro Video', 'websitebg' ); ?></label></th>
						<td>
							<input type="number" id="websitebg-video-max" name="<?php echo esc_attr( $name ); ?>[video_max]" value="<?php echo esc_attr( $o['video_max'] ); ?>" min="1" max="600" step="1" class="small-text" /> <?php esc_html_e( 'Sekunden', 'websitebg' ); ?>
							<p class="description"><?php esc_html_e( 'Kürzere Videos laufen bis zum Ende, längere werden nach dieser Zeit ins nächste Element übergeblendet.', 'websitebg' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Reihenfolge', 'websitebg' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[shuffle]" value="1" <?php checked( $o['shuffle'], 1 ); ?> /> <?php esc_html_e( 'Zufällige Reihenfolge', 'websitebg' ); ?></label></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Unschärfe', 'websitebg' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Unschärfe-Bereich', 'websitebg' ); ?></th>
						<td>
							<label><?php esc_html_e( 'min.', 'websitebg' ); ?> <input type="number" name="<?php echo esc_attr( $name ); ?>[blur_min]" value="<?php echo esc_attr( $o['blur_min'] ); ?>" min="0" max="100" step="0.5" class="small-text" /> px</label>
							&nbsp;
							<label><?php esc_html_e( 'max.', 'websitebg' ); ?> <input type="number" name="<?php echo esc_attr( $name ); ?>[blur_max]" value="<?php echo esc_attr( $o['blur_max'] ); ?>" min="0" max="100" step="0.5" class="small-text" /> px</label>
							<p class="description"><?php esc_html_e( 'Die Unschärfe wandert fließend und unregelmäßig zwischen diesen Werten. Gleiche Werte = konstante Unschärfe.', 'websitebg' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="websitebg-speed"><?php esc_html_e( 'Tempo der Veränderung', 'websitebg' ); ?></label></th>
						<td>
							<input type="number" id="websitebg-speed" name="<?php echo esc_attr( $name ); ?>[blur_speed]" value="<?php echo esc_attr( $o['blur_speed'] ); ?>" min="0.1" max="10" step="0.1" class="small-text" />
							<p class="description"><?php esc_html_e( '1 = ruhig (Standard), 0.5 = sehr langsam, 2 = lebhafter.', 'websitebg' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Darstellung', 'websitebg' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="websitebg-size"><?php esc_html_e( 'Bildgröße', 'websitebg' ); ?></label></th>
						<td>
							<select id="websitebg-size" name="<?php echo esc_attr( $name ); ?>[image_size]">
								<?php foreach ( self::image_sizes() as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $o['image_size'], $key ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Da die Bilder unscharf sind, reicht meist „large“ – das lädt deutlich schneller.', 'websitebg' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Farbschleier', 'websitebg' ); ?></th>
						<td>
							<input type="color" name="<?php echo esc_attr( $name ); ?>[overlay_color]" value="<?php echo esc_attr( $o['overlay_color'] ); ?>" />
							<input type="number" name="<?php echo esc_attr( $name ); ?>[overlay_opacity]" value="<?php echo esc_attr( $o['overlay_opacity'] ); ?>" min="0" max="100" step="1" class="small-text" /> %
							<p class="description"><?php esc_html_e( 'Optionaler Schleier über den Bildern, z. B. Weiß mit 40 % für bessere Lesbarkeit des Textes. 0 = aus.', 'websitebg' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Seitenhintergrund', 'websitebg' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[transparent_bg]" value="1" <?php checked( $o['transparent_bg'], 1 ); ?> /> <?php esc_html_e( 'Hintergrundfarbe von &lt;html&gt; und &lt;body&gt; transparent machen', 'websitebg' ); ?></label>
							<p class="description"><?php esc_html_e( 'Nötig, wenn das Theme eine Hintergrundfarbe setzt, die die Diashow verdeckt. Haben weitere Container des Themes eine Hintergrundfarbe, diese per Customizer/Zusätzliches CSS entfernen.', 'websitebg' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Frontend                                                            */
	/* ------------------------------------------------------------------ */

	public static function frontend_assets() {
		$o   = self::get_options();
		$ids = self::get_image_ids( $o );

		/**
		 * Filter: Diashow auf der aktuellen Seite anzeigen?
		 * Beispiel: add_filter( 'websitebg_enabled', fn() => ! is_page( 'impressum' ) );
		 */
		if ( empty( $ids ) || ! apply_filters( 'websitebg_enabled', true ) ) {
			return;
		}

		$items = array();
		foreach ( $ids as $id ) {
			$type = self::media_type( $id );
			if ( 'image' === $type ) {
				$url = wp_get_attachment_image_url( $id, $o['image_size'] );
				if ( $url ) {
					$items[] = array(
						'type' => 'image',
						'src'  => $url,
					);
				}
			} elseif ( 'video' === $type ) {
				$sources = self::video_sources( $id );
				if ( $sources ) {
					$poster  = get_the_post_thumbnail_url( $id, $o['image_size'] );
					$poster  = $poster ? $poster : self::video_poster_file( $id );
					$items[] = array(
						'type'    => 'video',
						'src'     => $sources[0]['src'],
						'sources' => $sources,
						'poster'  => $poster ? $poster : '',
					);
				}
			}
		}
		if ( empty( $items ) ) {
			return;
		}

		wp_enqueue_style( 'websitebg', WEBSITEBG_URL . 'assets/slideshow.css', array(), WEBSITEBG_VERSION );
		if ( $o['transparent_bg'] ) {
			wp_add_inline_style( 'websitebg', 'html,body{background:transparent!important;}' );
		}

		$config = array(
			'items'          => $items,
			'duration'       => (float) $o['duration'],
			'videoMax'       => (float) $o['video_max'],
			'fade'           => (float) $o['fade'],
			'blurMin'        => (float) $o['blur_min'],
			'blurMax'        => (float) $o['blur_max'],
			'blurSpeed'      => (float) $o['blur_speed'],
			'shuffle'        => (bool) $o['shuffle'],
			'overlayColor'   => $o['overlay_color'],
			'overlayOpacity' => (float) $o['overlay_opacity'] / 100,
		);

		wp_enqueue_script( 'websitebg', WEBSITEBG_URL . 'assets/slideshow.js', array(), WEBSITEBG_VERSION, true );
		wp_add_inline_script( 'websitebg', 'window.websitebgConfig = ' . wp_json_encode( apply_filters( 'websitebg_config', $config ) ) . ';', 'before' );
	}
}

WebsiteBG::init();

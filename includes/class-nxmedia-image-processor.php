<?php
/**
 * Nexora Media — Image Processor (Orchestrator)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class NXMEDIA_Image_Processor {

    private static ?NXMEDIA_Image_Processor $instance = null;
    
    private ?NXMEDIA_Engine $engine = null;

    public static function get_instance(): NXMEDIA_Image_Processor {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->detect_engine();
    }

    private function detect_engine(): void {
        if ( NXMEDIA_Engine_Imagick::is_available() ) {
            $this->engine = new NXMEDIA_Engine_Imagick();
        } elseif ( NXMEDIA_Engine_GD::is_available() ) {
            $this->engine = new NXMEDIA_Engine_GD();
        }
    }

    public function has_engine(): bool {
        return null !== $this->engine;
    }

    /**
     * Determine if a format is supported by the active engine.
     */
    public function supports( string $format ): bool {
        if ( ! $this->has_engine() ) {
            return false;
        }

        if ( $this->engine instanceof NXMEDIA_Engine_Imagick ) {
            return NXMEDIA_Engine_Imagick::supports_format( $format );
        }
        
        if ( $this->engine instanceof NXMEDIA_Engine_GD ) {
            return NXMEDIA_Engine_GD::supports_format( $format );
        }

        return false;
    }

    /**
     * Convert an image to AVIF or WebP.
     */
    public function convert( string $source_path, string $format, int $quality = 82 ): ?string {
        if ( ! $this->has_engine() || ! $this->supports( $format ) || ! $this->is_supported_file( $source_path ) ) {
            return null;
        }

        // Animated GIFs would be flattened to their first frame, so keep them.
        if ( self::is_animated_gif( $source_path ) ) {
            return null;
        }

        // The full source name is kept (photo.jpg.webp), so photo.jpg and
        // photo.png never share a variant and no upload is ever overwritten.
        $target_path = $source_path . '.' . strtolower( $format );

        if ( file_exists( $target_path ) && filesize( $target_path ) > 0 ) {
            return $target_path; // Already converted
        }

        $tmp_path = $target_path . '.tmp';
        $success  = $this->engine->convert( $source_path, $tmp_path, $format, $quality );
        if ( $success && file_exists( $tmp_path ) ) {
            // Atomic publish: move the fully-encoded temp file into place so a
            // half-written variant never appears at the final path.
            $fs = self::filesystem();
            if ( $fs && $fs->move( $tmp_path, $target_path, true ) ) {
                // Moved.
            } elseif ( file_exists( $tmp_path ) ) {
                wp_delete_file( $tmp_path );
            }
        } elseif ( file_exists( $tmp_path ) ) {
            wp_delete_file( $tmp_path );
        }

        // A failed encode can leave an empty file behind.
        if ( file_exists( $target_path ) && 0 === filesize( $target_path ) ) {
            wp_delete_file( $target_path );
        }

        return file_exists( $target_path ) ? $target_path : null;
    }

    /**
     * Path of the existing variant for a source image, or null.
     *
     * Falls back to the 1.0.0 naming (photo.webp) only when that file cannot
     * belong to anything else: no sibling source with the same name, and not an
     * image the user uploaded.
     */
    public static function find_variant( string $source_path, string $format ): ?string {
        $variant = $source_path . '.' . $format;
        if ( is_file( $variant ) && filesize( $variant ) > 0 ) {
            return $variant;
        }

        $stem   = preg_replace( '/\.[A-Za-z0-9]+$/', '', $source_path );
        $legacy = $stem . '.' . $format;
        if ( $legacy === $source_path || ! is_file( $legacy ) || 0 === filesize( $legacy ) ) {
            return null;
        }

        $siblings = 0;
        foreach ( [ 'jpg', 'jpeg', 'png', 'gif', 'JPG', 'JPEG', 'PNG', 'GIF' ] as $ext ) {
            if ( is_file( $stem . '.' . $ext ) ) {
                $siblings++;
                if ( strtolower( $ext ) !== strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) ) ) {
                    return null;
                }
            }
        }

        return ( $siblings && ! self::is_uploaded_file( $legacy ) ) ? $legacy : null;
    }

    /** True when a file in uploads is itself a Media Library item. */
    public static function is_uploaded_file( string $path ): bool {
        static $cache = [];
        if ( isset( $cache[ $path ] ) ) {
            return $cache[ $path ];
        }

        $base = wp_normalize_path( trailingslashit( wp_upload_dir()['basedir'] ) );
        $rel  = str_replace( $base, '', wp_normalize_path( $path ) );
        $ids  = get_posts( [
            'post_type'   => 'attachment',
            'post_status' => 'any',
            'numberposts' => 1,
            'fields'      => 'ids',
            'meta_key'    => '_wp_attached_file', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $rel, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        ] );

        return $cache[ $path ] = ! empty( $ids );
    }

    private static function is_animated_gif( string $path ): bool {
        if ( 'gif' !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
            return false;
        }

        // Each frame starts with a graphic control extension; two or more means animation.
        $data = (string) file_get_contents( $path );
        return preg_match_all( '/\x21\xF9\x04.{4}\x00(\x2C|\x21)/s', $data ) > 1;
    }

    /**
     * Lazily initialize and return the WP_Filesystem instance, or null on failure.
     */
    private static function filesystem() {
        global $wp_filesystem;
        if ( $wp_filesystem instanceof \WP_Filesystem_Base ) {
            return $wp_filesystem;
        }
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( WP_Filesystem() ) {
            return $wp_filesystem;
        }
        return null;
    }

    /**
     * Create responsive sizes.
     */
    public function create_sizes( string $source_path, array $sizes ): array {
        if ( ! $this->has_engine() ) {
            return [];
        }

        $results = [];
        $dir  = dirname( $source_path );
        $name = pathinfo( $source_path, PATHINFO_FILENAME );
        $ext  = pathinfo( $source_path, PATHINFO_EXTENSION );

        foreach ( $sizes as $width ) {
            // Keep height proportional (e.g. 0 allows engine logic to auto-calculate height from ratio)
            // For this orchestrator, we assume the engine `resize` can handle 0 as proportional.
            // Let's calculate height here based on source image to be safe.
            $img_info = @getimagesize( $source_path );
            if ( ! $img_info ) continue;
            
            $orig_w = $img_info[0];
            $orig_h = $img_info[1];
            
            if ( $orig_w <= $width ) continue; // Skip if source is smaller

            $height = (int) round( $orig_h * ( $width / $orig_w ) );
            
            $target_path = $dir . DIRECTORY_SEPARATOR . $name . '-nxm-' . $width . 'w.' . $ext;
            
            if ( ! file_exists( $target_path ) ) {
                $this->engine->resize( $source_path, $target_path, $width, $height, false );
            }
            
            if ( file_exists( $target_path ) ) {
                $results[ $width ] = $target_path;
            }
        }
        
        return $results;
    }

    public function is_supported_file( string $source_path ): bool {
        $ext = strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) );
        return in_array( $ext, [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ], true );
    }

    public static function responsive_widths(): array {
        $raw = (string) get_option( 'nxmedia_responsive_widths', '320,640,960,1600' );
        $widths = array_filter( array_map( 'absint', preg_split( '/[\s,]+/', $raw ) ) );
        $widths = array_values( array_unique( array_filter( $widths, static fn( $width ) => $width >= 160 && $width <= 3840 ) ) );
        sort( $widths );

        return $widths ?: [ 320, 640, 960, 1600 ];
    }

    public function engine_name(): string {
        if ( $this->engine instanceof NXMEDIA_Engine_Imagick ) {
            return 'Imagick';
        }
        if ( $this->engine instanceof NXMEDIA_Engine_GD ) {
            return 'GD';
        }
        return 'None';
    }
}

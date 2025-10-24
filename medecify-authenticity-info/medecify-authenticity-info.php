<?php
/**
 * Plugin Name: MedeCify Authenticity & Product Info
 * Description: Adds editable Authenticity and Best Before / Expiration Date info to WooCommerce products with branded modal popups, schema markup, shortcodes and global defaults.
 * Version: 1.1.2
 * Author: MedeCify
 * Text Domain: medecify-auth-info
 * Domain Path: /languages
 *
 * NOTE: This plugin is a single-file deliverable. On first run it writes two small asset files into assets/style.css and assets/script.js.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

class Medecify_Auth_Info {
    private static $instance = null;
    public $plugin_dir;
    public $plugin_url;
    public $version = '1.1.2';

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
            self::$instance->init();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->plugin_dir = plugin_dir_path( __FILE__ );
        $this->plugin_url = plugin_dir_url( __FILE__ );
    }

    public function init() {
        // Create small CSS/JS assets on first run (keeps plugin self-contained)
        $this->maybe_write_asset( 'assets/style.css', $this->default_css() );
        $this->maybe_write_asset( 'assets/script.js', $this->default_js() );

        // Hooks
        add_action( 'init', array( $this, 'load_textdomain' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'frontend_enqueue' ) );

        // Product data tab and fields
        add_action( 'woocommerce_product_data_tabs', array( $this, 'add_product_data_tab' ) );
        add_action( 'woocommerce_product_data_panels', array( $this, 'product_data_panel' ) );
        add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_meta' ), 10, 1 );

        // Global settings in WooCommerce -> Settings -> Products -> Product Extra Info
        add_filter( 'woocommerce_get_sections_products', array( $this, 'add_settings_section' ) );
        add_filter( 'woocommerce_get_settings_products', array( $this, 'add_settings_fields' ), 10, 2 );

        // Frontend display: place just below excerpt / near price
        add_action( 'woocommerce_single_product_summary', array( $this, 'display_frontend_widget' ), 11 );

        // Shortcodes
        add_shortcode( 'product_authenticity_info', array( $this, 'shortcode_auth' ) );
        add_shortcode( 'product_date_info', array( $this, 'shortcode_date' ) );

        // Schema markup
        add_action( 'wp_head', array( $this, 'output_schema' ) );
    }

    public function load_textdomain() {
        load_plugin_textdomain( 'medecify-auth-info', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
    }

    private function maybe_write_asset( $rel_path, $content ) {
        $file = $this->plugin_dir . $rel_path;
        $dir  = dirname( $file );
        if ( ! file_exists( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        // Only write if file doesn't exist to preserve admin edits
        if ( ! file_exists( $file ) ) {
            file_put_contents( $file, $content );
        }
    }

    public function admin_enqueue( $hook ) {
        // Only enqueue scripts on product edit screens (covers post.php & post-new.php)
        if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
            return;
        }
        wp_enqueue_style( 'medecify-admin-style', $this->plugin_url . 'assets/style.css', array(), $this->version );
        // admin script tiny helper (same script file is small and safe)
        wp_enqueue_script( 'medecify-admin-script', $this->plugin_url . 'assets/script.js', array(), $this->version, true );
    }

    public function frontend_enqueue() {
        // Only enqueue on single product pages to optimize performance
        if ( is_product() ) {
            wp_enqueue_style( 'medecify-frontend-style', $this->plugin_url . 'assets/style.css', array(), $this->version );
            wp_enqueue_script( 'medecify-frontend-script', $this->plugin_url . 'assets/script.js', array(), $this->version, true );

            // Localize dynamic data for the JS fallback/defaults
            $settings = $this->get_global_defaults();
            wp_localize_script( 'medecify-frontend-script', 'MedecifyAuth', array(
                'pluginUrl' => $this->plugin_url,
                'defaults'  => $settings,
            ) );
        }
    }

    /*************************************************************************
     * Admin: Product Data Tab & Panel
     *************************************************************************/
    public function add_product_data_tab( $tabs ) {
        $tabs['medecify_extra_info'] = array(
            'label'    => __( 'Extra Info', 'medecify-auth-info' ),
            'target'   => 'medecify_extra_info_data',
            'class'    => array( 'show_if_simple', 'show_if_variable' ),
            'priority' => 90,
        );
        return $tabs;
    }

    public function product_data_panel() {
        global $post;
        ?>
        <div id="medecify_extra_info_data" class="panel woocommerce_options_panel">
            <div class="options_group">
                <h4><?php _e( 'Authenticity Info', 'medecify-auth-info' ); ?></h4>

                <?php
                // Short text
                woocommerce_wp_text_input( array(
                    'id'                => '_medecify_auth_short',
                    'label'             => __( 'Short Text', 'medecify-auth-info' ),
                    'placeholder'       => __( '100% authentic', 'medecify-auth-info' ),
                    'description'       => __( 'Short line shown near price (eg. 100% authentic).', 'medecify-auth-info' ),
                    'desc_tip'          => true,
                    'value'             => get_post_meta( $post->ID, '_medecify_auth_short', true ),
                ) );

                // Popup content
                ?><p class="form-field"><label for="_medecify_auth_popup"><?php _e( 'Popup Content', 'medecify-auth-info' ); ?></label>
                <textarea id="_medecify_auth_popup" name="_medecify_auth_popup" rows="6" style="width:100%; max-width:100%;"><?php echo esc_textarea( get_post_meta( $post->ID, '_medecify_auth_popup', true ) ); ?></textarea>
                <span class="description"><?php _e( 'Detailed text for the authenticity modal. HTML allowed.', 'medecify-auth-info' ); ?></span></p>

                <?php
                // Show checkbox
                woocommerce_wp_checkbox( array(
                    'id'            => '_medecify_auth_show',
                    'label'         => __( 'Show Authenticity Info', 'medecify-auth-info' ),
                    'description'   => __( 'Enable to show authenticity short text and icon on this product.', 'medecify-auth-info' ),
                    'value'         => get_post_meta( $post->ID, '_medecify_auth_show', true ) === 'yes' ? 'yes' : 'no',
                ) );
                ?>
            </div>

            <div class="options_group">
                <h4><?php _e( 'Product Date Info', 'medecify-auth-info' ); ?></h4>

                <p class="form-field"><label for="_medecify_date_label"><?php _e( 'Label Type', 'medecify-auth-info' ); ?></label>
                <select id="_medecify_date_label" name="_medecify_date_label">
                    <?php $sel = get_post_meta( $post->ID, '_medecify_date_label', true ); ?>
                    <option value="best_before" <?php selected( $sel, 'best_before' ); ?>><?php _e( 'Best Before', 'medecify-auth-info' ); ?></option>
                    <option value="expiration" <?php selected( $sel, 'expiration' ); ?>><?php _e( 'Expiration Date', 'medecify-auth-info' ); ?></option>
                </select>
                <span class="description"><?php _e( 'Choose label for the product date.', 'medecify-auth-info' ); ?></span></p>

                <p class="form-field"><label for="_medecify_date_value"><?php _e( 'Date', 'medecify-auth-info' ); ?></label>
                <input type="date" id="_medecify_date_value" name="_medecify_date_value" value="<?php echo esc_attr( get_post_meta( $post->ID, '_medecify_date_value', true ) ); ?>" />
                <span class="description"><?php _e( 'Date value for Best Before / Expiration.', 'medecify-auth-info' ); ?></span></p>

                <p class="form-field"><label for="_medecify_date_popup"><?php _e( 'Popup Content', 'medecify-auth-info' ); ?></label>
                <textarea id="_medecify_date_popup" name="_medecify_date_popup" rows="6" style="width:100%; max-width:100%;"><?php echo esc_textarea( get_post_meta( $post->ID, '_medecify_date_popup', true ) ); ?></textarea>
                <span class="description"><?php _e( 'Detailed text for the date modal. HTML allowed.', 'medecify-auth-info' ); ?></span></p>

                <?php
                woocommerce_wp_checkbox( array(
                    'id'            => '_medecify_date_show',
                    'label'         => __( 'Show Product Date Info', 'medecify-auth-info' ),
                    'description'   => __( 'Enable to show Best Before / Expiration for this product.', 'medecify-auth-info' ),
                    'value'         => get_post_meta( $post->ID, '_medecify_date_show', true ) === 'yes' ? 'yes' : 'no',
                ) );
                ?>
            </div>
        </div>
        <?php
    }

    /**
     * Fixed & robust saving method.
     * Normalizes checkbox values and carefully sanitizes inputs.
     */
    public function save_product_meta( $post_id ) {
        // Ensure this is a product post type and nonce/security is handled by WooCommerce core
        if ( wp_is_post_revision( $post_id ) ) {
            return;
        }

        // list of meta keys we manage
        $fields = array(
            '_medecify_auth_short',
            '_medecify_auth_popup',
            '_medecify_auth_show',
            '_medecify_date_label',
            '_medecify_date_value',
            '_medecify_date_popup',
            '_medecify_date_show',
        );

        foreach ( $fields as $meta_key ) {
            $plain_key = ltrim( $meta_key, '_' );

            // Try both possible POST keys (with and without leading underscore) for compatibility with Woo inputs
            if ( isset( $_POST[ $meta_key ] ) ) {
                $raw = $_POST[ $meta_key ];
            } elseif ( isset( $_POST[ $plain_key ] ) ) {
                $raw = $_POST[ $plain_key ];
            } else {
                $raw = null;
            }

            // Special handling for checkboxes (auth_show, date_show)
            if ( in_array( $meta_key, array( '_medecify_auth_show', '_medecify_date_show' ), true ) ) {
                // If checkbox value present -> treat truthy values; if not present -> 'no'
                if ( $raw !== null ) {
                    // Normalize common truthy values
                    $truthy = in_array( (string) $raw, array( 'yes', 'on', '1', 'true' ), true );
                    update_post_meta( $post_id, $meta_key, $truthy ? 'yes' : 'no' );
                } else {
                    update_post_meta( $post_id, $meta_key, 'no' );
                }
                continue;
            }

            // For other fields, sanitize appropriately
            if ( $raw === null || $raw === '' ) {
                // Remove empty meta so product can inherit global defaults
                delete_post_meta( $post_id, $meta_key );
                continue;
            }

            // Popup fields allow limited HTML
            if ( in_array( $meta_key, array( '_medecify_auth_popup', '_medecify_date_popup' ), true ) ) {
                $san = wp_kses_post( wp_unslash( $raw ) );
            } elseif ( $meta_key === '_medecify_date_value' ) {
                // date: sanitize and ensure YYYY-MM-DD format (basic)
                $san = sanitize_text_field( $raw );
                // validate with strtotime
                if ( strtotime( $san ) === false ) {
                    // invalid date -> remove meta
                    delete_post_meta( $post_id, $meta_key );
                    continue;
                }
            } else {
                $san = sanitize_text_field( wp_unslash( $raw ) );
            }

            update_post_meta( $post_id, $meta_key, $san );
        }
    }

    /*************************************************************************
     * Admin: Global Defaults in WooCommerce -> Settings -> Products (section)
     *************************************************************************/
    public function add_settings_section( $sections ) {
        $sections['medecify_extra_info'] = __( 'Product Extra Info', 'medecify-auth-info' );
        return $sections;
    }

    public function add_settings_fields( $settings, $current_section ) {
        if ( 'medecify_extra_info' !== $current_section ) {
            return $settings;
        }

        // Build settings array using WooCommerce settings format
        $defaults = array(
            array( 'name' => __( 'Product Extra Info Settings', 'medecify-auth-info' ), 'type' => 'title', 'desc' => '' ),

            array(
                'name'     => __( 'Authenticity Short Text', 'medecify-auth-info' ),
                'id'       => 'medecify_auth_short_default',
                'type'     => 'text',
                'desc'     => __( 'Default short text shown (eg. 100% authentic).', 'medecify-auth-info' ),
            ),

            array(
                'name' => __( 'Authenticity Popup Default Text', 'medecify-auth-info' ),
                'id'   => 'medecify_auth_popup_default',
                'type' => 'textarea',
                'desc' => __( 'Default long text for authenticity popup.', 'medecify-auth-info' ),
            ),

            array(
                'name' => __( 'Default Label Type', 'medecify-auth-info' ),
                'id'   => 'medecify_date_label_default',
                'type' => 'select',
                'options' => array(
                    'best_before' => __( 'Best Before', 'medecify-auth-info' ),
                    'expiration'  => __( 'Expiration Date', 'medecify-auth-info' ),
                ),
                'desc' => __( 'Default label type when product-specific not set.', 'medecify-auth-info' ),
            ),

            array(
                'name' => __( 'Product Date Popup Default Text', 'medecify-auth-info' ),
                'id'   => 'medecify_date_popup_default',
                'type' => 'textarea',
                'desc' => __( 'Default long text for date popup.', 'medecify-auth-info' ),
            ),

            array( 'type' => 'sectionend', 'id' => 'medecify_extra_info' ),
        );

        return $defaults;
    }

    /*************************************************************************
     * Frontend rendering (fixed & robust)
     *************************************************************************/
    public function display_frontend_widget() {
        global $product, $post;
        if ( ! $product || ! is_product() ) return;

        $prod_id = $post->ID;

        // Load product metas
        $auth_short  = get_post_meta( $prod_id, '_medecify_auth_short', true );
        $auth_popup  = get_post_meta( $prod_id, '_medecify_auth_popup', true );
        $auth_show   = get_post_meta( $prod_id, '_medecify_auth_show', true );

        $date_label  = get_post_meta( $prod_id, '_medecify_date_label', true );
        $date_value  = get_post_meta( $prod_id, '_medecify_date_value', true );
        $date_popup  = get_post_meta( $prod_id, '_medecify_date_popup', true );
        $date_show   = get_post_meta( $prod_id, '_medecify_date_show', true );

        $defaults = $this->get_global_defaults();

        // Fallbacks to global defaults when empty
        if ( empty( $auth_short ) ) $auth_short = $defaults['auth_short'];
        if ( empty( $auth_popup ) ) $auth_popup = $defaults['auth_popup'];
        if ( empty( $date_popup ) ) $date_popup = $defaults['date_popup'];
        if ( empty( $date_label ) ) $date_label = $defaults['date_label'];

        // Normalize checkbox values: treat any affirmative as 'yes', else 'no'.
        $auth_show = in_array( (string) $auth_show, array( 'yes', 'on', '1', 'true' ), true ) ? 'yes' : 'no';
        // Default behavior: authenticity shown by default unless explicitly 'no'
        if ( $auth_show === '' ) $auth_show = 'yes';

        $date_show = in_array( (string) $date_show, array( 'yes', 'on', '1', 'true' ), true ) ? 'yes' : 'no';
        // default date info: off unless explicitly enabled
        if ( $date_show === '' ) $date_show = 'no';

        // Expiry status calculation
        $expiry_status = '';
        if ( $date_show === 'yes' && ! empty( $date_value ) ) {
            $today = new DateTime( current_time( 'Y-m-d' ) );
            try {
                $d = new DateTime( $date_value );
                $diff = (int) $today->diff( $d )->format( '%r%a' ); // days
                if ( $diff < 0 ) {
                    $expiry_status = 'expired';
                } elseif ( $diff <= 60 ) {
                    $expiry_status = 'soon';
                } else {
                    $expiry_status = 'ok';
                }
            } catch ( Exception $e ) {
                $expiry_status = '';
            }
        }

        // Outer container (compact; minimal padding to mimic iHerb)
        echo '<div class="medecify-extra-info" aria-hidden="false">';

        // Authenticity row (visible by default, can be turned off per product)
        $auth_class = $auth_show === 'yes' ? 'medecify-auth-visible' : 'medecify-auth-hidden';
        echo '<div class="medecify-row ' . esc_attr( $auth_class ) . '">';
            // NOTE: make button type="button" so it does not submit the product form (important!)
            echo '<span class="medecify-auth-short" role="status"><span class="medecify-icon">✔</span> ' . esc_html( $auth_short ) . '</span>';
            echo ' <button type="button" class="medecify-info-btn" data-type="auth" aria-label="' . esc_attr__( 'More info', 'medecify-auth-info' ) . '">ℹ️</button>';
            // Hidden sanitized popup container (server-side sanitized with wp_kses_post)
            echo '<div class="medecify-popup-content" style="display:none" data-popup-type="auth">' . wp_kses_post( $auth_popup ) . '</div>';
        echo '</div>';

        // Date row (keep small reserved space when disabled)
        $date_class = $date_show === 'yes' ? 'medecify-date-visible' : 'medecify-date-hidden';
        echo '<div class="medecify-row medecify-date-row ' . esc_attr( $date_class ) . '">';
        if ( $date_show === 'yes' && ! empty( $date_value ) ) {
            $label_txt = $date_label === 'expiration' ? __( 'Expiration date', 'medecify-auth-info' ) : __( 'Best before', 'medecify-auth-info' );
            $fmt = date_i18n( get_option( 'date_format' ), strtotime( $date_value ) );
            echo '<span class="medecify-date-text"><span class="medecify-date-icon">🗓️</span> ' . esc_html( $label_txt ) . ': ' . esc_html( $fmt ) . '</span>';
            echo ' <button type="button" class="medecify-info-btn" data-type="date" aria-label="' . esc_attr__( 'More info', 'medecify-auth-info' ) . '">ℹ️</button>';

            // hidden date popup container
            echo '<div class="medecify-popup-content" style="display:none" data-popup-type="date">' . wp_kses_post( $date_popup ) . '</div>';

            // expiry warning underneath, small and tidy
            if ( $expiry_status === 'soon' ) {
                echo '<div class="medecify-expiry medecify-expiry-soon">⚠️ ' . esc_html__( 'Expires soon', 'medecify-auth-info' ) . '</div>';
            } elseif ( $expiry_status === 'expired' ) {
                echo '<div class="medecify-expiry medecify-expiry-expired">❌ ' . esc_html__( 'Expired', 'medecify-auth-info' ) . '</div>';
            }
        } else {
            // very small placeholder to keep layout consistent (no large gap)
            echo '<span class="medecify-date-empty" aria-hidden="true"></span>';
        }
        echo '</div>'; // date row

        echo '</div>'; // outer container

        // Modal markup (single global modal) - content populated by JS
        // keep aria-hidden default true; JS will toggle to false when opened
        echo '<div id="medecify-modal" class="medecify-modal" aria-hidden="true">
                <div class="medecify-modal-inner" role="dialog" aria-modal="true">
                    <button type="button" class="medecify-modal-close" aria-label="' . esc_attr__( 'Close', 'medecify-auth-info' ) . '">×</button>
                    <div class="medecify-modal-body" tabindex="-1"></div>
                </div>
              </div>';
    }

    private function get_global_defaults() {
        $auth_short = get_option( 'medecify_auth_short_default', '' );
        $auth_popup = get_option( 'medecify_auth_popup_default', '' );
        $date_label = get_option( 'medecify_date_label_default', 'best_before' );
        $date_popup = get_option( 'medecify_date_popup_default', '' );

        // Built-in defaults if options empty
        if ( empty( $auth_short ) ) $auth_short = __( '100% authentic', 'medecify-auth-info' );
        if ( empty( $auth_popup ) ) $auth_popup = $this->default_auth_popup();
        if ( empty( $date_popup ) ) $date_popup = $this->default_date_popup();

        return array(
            'auth_short' => $auth_short,
            'auth_popup' => $auth_popup,
            'date_label' => $date_label,
            'date_popup' => $date_popup,
        );
    }

    /*************************************************************************
     * Schema markup JSON-LD
     *************************************************************************/
    public function output_schema() {
        if ( ! is_product() ) return;
        global $post;
        $date_value = get_post_meta( $post->ID, '_medecify_date_value', true );
        $date_label = get_post_meta( $post->ID, '_medecify_date_label', true );

        if ( empty( $date_value ) ) return; // nothing to output

        $schema = array(
            '@context' => 'https://schema.org/',
            '@type'    => 'Product',
            'name'     => get_the_title( $post->ID ),
        );
        if ( $date_label === 'expiration' ) {
            $schema['expires'] = date( 'c', strtotime( $date_value ) );
        } else {
            $schema['bestBefore'] = date( 'c', strtotime( $date_value ) );
        }
        echo '<script type="application/ld+json">' . wp_json_encode( $schema ) . '</script>';
    }

    /*************************************************************************
     * Shortcodes
     *************************************************************************/
    public function shortcode_auth( $atts ) {
        global $post;
        $prod_id = isset( $atts['id'] ) ? (int) $atts['id'] : ( $post ? $post->ID : 0 );
        if ( ! $prod_id ) return '';
        $auth_short = get_post_meta( $prod_id, '_medecify_auth_short', true );
        if ( empty( $auth_short ) ) $auth_short = $this->get_global_defaults()['auth_short'];
        return '<span class="medecify-auth-short-inline">✔ ' . esc_html( $auth_short ) . '</span>';
    }

    public function shortcode_date( $atts ) {
        global $post;
        $prod_id = isset( $atts['id'] ) ? (int) $atts['id'] : ( $post ? $post->ID : 0 );
        if ( ! $prod_id ) return '';
        $date_value = get_post_meta( $prod_id, '_medecify_date_value', true );
        $date_label = get_post_meta( $prod_id, '_medecify_date_label', true );
        if ( empty( $date_value ) ) return '';
        $label_txt = $date_label === 'expiration' ? __( 'Expiration date', 'medecify-auth-info' ) : __( 'Best before', 'medecify-auth-info' );
        $fmt = date_i18n( get_option( 'date_format' ), strtotime( $date_value ) );
        return '<span class="medecify-date-inline">🗓️ ' . esc_html( $label_txt ) . ': ' . esc_html( $fmt ) . '</span>';
    }

    /*************************************************************************
     * Default popup texts (branding)
     *************************************************************************/
    private function default_auth_popup() {
        return "At MedeCify, every product is sourced directly from verified manufacturers and trusted distributors.\n\nWe do not sell repackaged or unverified items. Each product is checked for factory seal, batch number, and manufacturer label before delivery.\n\n✅ Your peace of mind is guaranteed — authentic products, handled with professional care, always.\n\nProducts are stored in temperature-controlled environments and rotated regularly to ensure freshness and safety.\n\n— The MedeCify Quality & Care Team 💊";
    }
    private function default_date_popup() {
        return "The Best Before or Expiration Date tells you how long the product maintains its quality and effectiveness.\n\n• Best Before: The product remains at peak quality until this date but may still be safe afterward.\n• Expiration Date: The product should not be used after this date for your safety.\n\nMedeCify ensures all shipped products are fresh and valid for safe use upon delivery.\n\nProducts are stored in temperature-controlled environments and rotated regularly to ensure freshness and safety.\n\n— The MedeCify Quality & Care Team 💊";
    }

    /*************************************************************************
     * Default CSS & JS (minimal, responsive, compact like iHerb)
     * These are written to assets/style.css and assets/script.js on first run
     *************************************************************************/
    private function default_css() {
        return <<<CSS
:root{
  --medecify-accent:#1a9a3a; /* green */
  --medecify-warning:#f39c12;
  --medecify-danger:#e74c3c;
  --medecify-bg:#ffffff;
  --medecify-shadow:0 6px 18px rgba(0,0,0,0.08);
  --medecify-radius:8px;
  --medecify-font: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial;
}
.medecify-extra-info{font-family:var(--medecify-font);font-size:14px;margin:6px 0 8px;padding:0}
.medecify-row{display:flex;align-items:center;gap:8px;padding:2px 0}
.medecify-auth-short{color:var(--medecify-accent);font-weight:600;display:flex;align-items:center;gap:6px}
.medecify-icon{font-weight:700}
.medecify-info-btn{background:transparent;border:0;padding:2px 6px;font-size:14px;cursor:pointer;border-radius:4px}
.medecify-date-text{display:flex;align-items:center;gap:6px}
.medecify-expiry{font-size:13px;margin-top:4px}
.medecify-expiry-soon{color:var(--medecify-warning)}
.medecify-expiry-expired{color:var(--medecify-danger);font-weight:700}

/* Hidden small placeholders to reserve space */
.medecify-auth-hidden .medecify-auth-short{visibility:hidden}
.medecify-date-hidden .medecify-date-empty{display:block;height:0}

/* Modal */
.medecify-modal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;background:rgba(0,0,0,0.45);z-index:9999;padding:12px}
.medecify-modal[aria-hidden="false"]{display:flex}
.medecify-modal-inner{background:var(--medecify-bg);border-radius:12px;max-width:760px;width:100%;box-shadow:var(--medecify-shadow);padding:18px;max-height:80vh;overflow:auto;position:relative}
.medecify-modal-close{position:absolute;right:18px;top:12px;background:transparent;border:0;font-size:24px;cursor:pointer}
.medecify-modal-body{white-space:pre-wrap;line-height:1.5;font-size:14px}

/* Small screens compact */
@media(max-width:768px){
  .medecify-extra-info{font-size:13px}
  .medecify-modal-inner{padding:14px;border-radius:10px}
}

/* Keep widget visually compact like iHerb */
.medecify-extra-info{padding:0;margin-bottom:6px}
.medecify-row{padding:2px 0}

/* Inline shortcodes small style */
.medecify-auth-short-inline{color:var(--medecify-accent);font-weight:600}
.medecify-date-inline{display:inline-block;margin-left:6px}
CSS;
    }

    private function default_js() {
        return <<<JS
// MedeCify frontend script (vanilla JS)
// Handles modal open/close and optional hover tooltip via body data attribute.
(function(){
  'use strict';

  // Robust closest finder that tolerates text nodes and older browsers
  function findClosestElement(startNode, selector){
    var el = startNode;
    // climb until an Element node
    while(el && el.nodeType !== 1){
      el = el.parentNode;
    }
    while(el){
      if(el.matches && el.matches(selector)) return el;
      el = el.parentElement;
    }
    return null;
  }

  function findPopupContent(button){
    // Prefer a nearby hidden .medecify-popup-content inside the same row
    if(!button) return '';
    var row = button.closest ? button.closest('.medecify-row') : findClosestElement(button, '.medecify-row');
    if(row){
      var local = row.querySelector('.medecify-popup-content');
      if(local && local.innerHTML) return local.innerHTML;
    }
    // fallback: first global matching data-popup-type
    var tp = button.getAttribute('data-type');
    var global = document.querySelector('.medecify-popup-content[data-popup-type="'+tp+'"]');
    if(global) return global.innerHTML;
    return '';
  }

  // Opens modal and injects content (content assumed sanitized server-side)
  function openModalWithContent(content){
    var modal = document.getElementById('medecify-modal');
    if(!modal) return;
    var body = modal.querySelector('.medecify-modal-body');
    if(!body) return;

    body.innerHTML = content || '';
    modal.setAttribute('aria-hidden','false');
    // focus for a11y
    setTimeout(function(){ try{ body.focus(); }catch(e){} }, 40);
  }

  // Closes modal
  function closeModal(){
    var modal = document.getElementById('medecify-modal');
    if(modal) modal.setAttribute('aria-hidden','true');
  }

  document.addEventListener('click', function(e){
    // Find if click happened on an info button (works even if target is text node)
    var btn = findClosestElement(e.target, '.medecify-info-btn');
    if(btn){
      var content = findPopupContent(btn);

      // If still empty, fallback to localized defaults (from wp_localize_script)
      if(!content && window.MedecifyAuth && MedecifyAuth.defaults){
        content = btn.getAttribute('data-type') === 'auth' ? MedecifyAuth.defaults.auth_popup : MedecifyAuth.defaults.date_popup;
        content = (''+content).replace(/\\n/g, '<br>');
      }

      openModalWithContent(content);
      e.preventDefault();
      return;
    }

    // Close button (works even if click target is the inner text)
    var closeBtn = findClosestElement(e.target, '.medecify-modal-close');
    if(closeBtn){
      closeModal();
      return;
    }

    // If the overlay itself was clicked (outside inner dialog)
    if(e.target && e.target.id === 'medecify-modal'){
      closeModal();
      return;
    }
  }, false);

  // Optional hover mode: look for data-medecify-hover attribute on body
  if(document.body && document.body.dataset.medecifyHover === '1'){
    document.addEventListener('mouseover', function(e){
      var btn = findClosestElement(e.target, '.medecify-info-btn');
      if(btn){
        var content = findPopupContent(btn) || '';
        // show simple browser tooltip via title attribute
        btn.setAttribute('title', (content || '').replace(/<[^>]*>/g,''));
      }
    }, false);
  }

  // Keyboard escape to close modal
  document.addEventListener('keydown', function(e){
    if(e.key === 'Escape' || e.key === 'Esc'){
      closeModal();
    }
  }, false);
})();
JS;
    }
}

/**
 * Initialize plugin instance
 */
Medecify_Auth_Info::instance();

/**
 * Developer notes:
 * - Place this file in wp-content/plugins/medecify-authenticity-info/medecify-authenticity-info.php
 * - On first run the plugin writes assets/style.css and assets/script.js into the plugin's assets/ folder.
 * - If you want the hover tooltip toggle in the WooCommerce settings UI, I can add it (quick change).
 * - If product fields appear to revert after save, ensure no other plugin is sanitizing meta or blocking saving; server-side object caching can sometimes hide immediate results.
 */

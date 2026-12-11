<?php
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['royals_test_caps'] = array();
$GLOBALS['royals_test_options'] = array();
$GLOBALS['royals_test_transients'] = array();
$GLOBALS['royals_test_uploads'] = sys_get_temp_dir() . '/royals-webp-tests-' . getmypid();
if ( ! is_dir( $GLOBALS['royals_test_uploads'] ) ) { mkdir( $GLOBALS['royals_test_uploads'], 0700, true ); }

function __( $text, $domain = 'default' ) { return $text; }
function esc_html__( $text, $domain = 'default' ) { return $text; }
function esc_attr__( $text, $domain = 'default' ) { return $text; }
function current_user_can( $capability ) { return ! empty( $GLOBALS['royals_test_caps'][ $capability ] ); }
function absint( $value ) { return abs( (int) $value ); }
function get_current_user_id() { return 1; }
function wp_send_json_error( $data = null, $status = 400 ) { throw new RuntimeException( 'json-error:' . $status ); }
function check_ajax_referer( $action, $query_arg = false ) { if ( empty( $GLOBALS['royals_test_nonce_valid'] ) ) { throw new RuntimeException( 'invalid-nonce' ); } }
function wp_verify_nonce( $nonce, $action ) { return ! empty( $GLOBALS['royals_test_nonce_valid'] ); }
function get_option( $key, $default = false ) { return $GLOBALS['royals_test_options'][ $key ] ?? $default; }
function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) { if ( array_key_exists( $key, $GLOBALS['royals_test_options'] ) ) { return false; } $GLOBALS['royals_test_options'][ $key ] = $value; return true; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['royals_test_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['royals_test_options'][ $key ] ); return true; }
function set_transient( $key, $value, $expiration = 0 ) { $GLOBALS['royals_test_transients'][ $key ] = $value; return true; }
function get_transient( $key ) { return $GLOBALS['royals_test_transients'][ $key ] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['royals_test_transients'][ $key ] ); return true; }
function wp_get_upload_dir() { return array( 'basedir' => $GLOBALS['royals_test_uploads'], 'baseurl' => 'https://example.test/uploads', 'error' => false ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/\\' ) . '/'; }
function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path, 0777, true ); }
function wp_raise_memory_limit( $context ) { return false; }
function apply_filters( $hook, $value ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
$GLOBALS['royals_test_meta'] = array();
$GLOBALS['royals_test_posts'] = array();
$GLOBALS['royals_test_admin'] = false;
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['royals_test_meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['royals_test_meta'][ $id ][ $key ] = $value; return true; }
function delete_post_meta( $id, $key ) { unset( $GLOBALS['royals_test_meta'][ $id ][ $key ] ); return true; }
function get_post_type( $id ) { return $GLOBALS['royals_test_posts'][ $id ] ?? false; }
function wp_update_post( $args ) { return $args['ID']; }
function wp_get_attachment_metadata( $id ) { return $GLOBALS['royals_test_meta'][ $id ]['_wp_attachment_metadata'] ?? array(); }
function wp_update_attachment_metadata( $id, $meta ) { $GLOBALS['royals_test_meta'][ $id ]['_wp_attachment_metadata'] = $meta; return true; }
function wp_generate_attachment_metadata( $id, $file ) { return array(); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function sanitize_file_name( $name ) { return basename( (string) $name ); }
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function wp_unslash( $v ) { return $v; }
function is_admin() { return ! empty( $GLOBALS['royals_test_admin'] ); }
function wp_doing_ajax() { return false; }
function wp_send_json_success( $data = null ) { throw new RuntimeException( 'json-success:' . json_encode( $data ) ); }
class Royals_Test_WPDB {
	public $postmeta = 'wp_postmeta';
	public $deleted = array();
	public $undo_ids = array();
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_col( $sql ) { return $this->undo_ids; }
	public function delete( $table, $where, $fmt = null ) { $this->deleted[] = $where['meta_key']; return 1; }
}
class WP_Error {
	private $data;
	private $message;
	public function __construct( $code = '', $message = '', $data = null ) { $this->data = $data; $this->message = $message; }
	public function get_error_data() { return $this->data; }
	public function get_error_message() { return $this->message; }
}

require_once dirname( __DIR__ ) . '/includes/class-royals-webp-converter.php';
require_once dirname( __DIR__ ) . '/includes/class-royals-webp-duplicates.php';
require_once dirname( __DIR__ ) . '/includes/class-royals-webp-videos.php';

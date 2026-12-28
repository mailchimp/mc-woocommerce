<?php
/**
 * Regression: Mailchimp UTM fallback vs existing WooCommerce attribution.
 * WooCommerce marks direct visits source_type=typein with placeholder UTM
 * values ((direct)/(none)); those, and an empty source_type with no real
 * UTM values, must receive all four Mailchimp fields. Any other
 * source_type, or a real UTM value, must be preserved untouched.
 * Run: php tests/regression/utm-attribution-fallback.php
 */
if ( PHP_SAPI !== 'cli' ) { fwrite( STDERR, "CLI only\n" ); exit( 2 ); }
function apply_filters( $tag, $value ) { return $value; }
function WC() { return (object) array( 'session' => new class { public function get( $k ) { return null; } } ); }
class MailChimp_WooCommerce_Options {}
class WC_Order {
    public $meta;
    public function __construct( $meta ) { $this->meta = $meta; }
    public function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
    public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
    public function save_meta_data() {}
}
require dirname( __DIR__, 2 ) . '/includes/class-mailchimp-woocommerce-service.php';
$svc = ( new ReflectionClass( 'MailChimp_WooCommerce_Service' ) )->newInstanceWithoutConstructor();
$p = '_wc_order_attribution_';
$fallback = array( $p.'utm_campaign'=>'mc-campaign', $p.'utm_source'=>'mailchimp', $p.'utm_medium'=>'email', $p.'source_type'=>'utm' );
$cases = array(
    'typein placeholders fall back (all 4)' => array( array( $p.'source_type'=>'typein', $p.'utm_campaign'=>'(none)', $p.'utm_source'=>'(direct)', $p.'utm_medium'=>'(none)' ), $fallback ),
    'empty source_type and UTM fall back (all 4)' => array( array( $p.'source_type'=>'', $p.'utm_campaign'=>'', $p.'utm_source'=>'', $p.'utm_medium'=>'' ), $fallback ),
    'empty source_type with placeholders falls back' => array( array( $p.'source_type'=>'', $p.'utm_campaign'=>'(none)', $p.'utm_source'=>'(direct)', $p.'utm_medium'=>'(none)' ), $fallback ),
    'real UTM preserved' => array( array( $p.'source_type'=>'utm', $p.'utm_campaign'=>'spring', $p.'utm_source'=>'google', $p.'utm_medium'=>'cpc' ), array( $p.'source_type'=>'utm', $p.'utm_campaign'=>'spring', $p.'utm_source'=>'google', $p.'utm_medium'=>'cpc' ) ),
    'organic preserved' => array( array( $p.'source_type'=>'organic', $p.'utm_campaign'=>'', $p.'utm_source'=>'google', $p.'utm_medium'=>'organic' ), array( $p.'source_type'=>'organic', $p.'utm_campaign'=>'', $p.'utm_source'=>'google', $p.'utm_medium'=>'organic' ) ),
    'typein with a real UTM value preserved' => array( array( $p.'source_type'=>'typein', $p.'utm_campaign'=>'', $p.'utm_source'=>'google', $p.'utm_medium'=>'' ), array( $p.'source_type'=>'typein', $p.'utm_campaign'=>'', $p.'utm_source'=>'google', $p.'utm_medium'=>'' ) ),
);
$fail = 0;
foreach ( $cases as $name => $case ) {
    $order = new WC_Order( $case[0] );
    $svc->inject_mailchimp_attribution( $order, array( 'session_entry' => array( 'mc_cid' => 'mc-campaign' ) ) );
    foreach ( $case[1] as $k => $expected ) {
        $actual = $order->get_meta( $k );
        if ( $actual !== $expected ) { $fail++; fwrite( STDERR, "FAIL $name: $k expected '$expected' got '$actual'\n" ); }
    }
    if ( $order->get_meta( '_mailchimp_campaign_id' ) !== 'mc-campaign' ) { $fail++; fwrite( STDERR, "FAIL $name: campaign id not recorded\n" ); }
}
if ( $fail ) { fwrite( STDERR, "$fail assertion(s) failed\n" ); exit( 1 ); }
echo "utm-attribution-fallback: all cases passed\n";

<?php
/**
 * Regression test for issue #1484: expireLandingSiteCookie() must send
 * the expiry Set-Cookie header at most once per request, even when it is
 * called repeatedly (for example on every order save during checkout).
 *
 * Run: php tests/regression/landing-site-cookie-expiry-once.php
 */

define('ABSPATH', __DIR__ . '/');

$GLOBALS['mailchimp_set_cookie_calls'] = array();

function mailchimp_allowed_to_use_cookie($cookie) {
    return true;
}

function mailchimp_set_cookie($name, $value, $expire = 0, $path = '/') {
    $GLOBALS['mailchimp_set_cookie_calls'][] = array($name, $value, $expire, $path);
    return true;
}

class MailChimp_WooCommerce_Options {
    protected $is_admin = false;
}

require dirname(__DIR__, 2) . '/includes/class-mailchimp-woocommerce-service.php';

class Landing_Site_Cookie_Test_Service extends MailChimp_Service {
    public $session = array();
    public function is_rest() {
        return false;
    }
    public function getCookieDuration() {
        return 3600;
    }
    public function setWooSession($key, $value) {
        $this->session[$key] = $value;
        return $this;
    }
}

function landing_site_cookie_assert($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$expired = new ReflectionProperty('MailChimp_Service', 'landing_site_cookie_expired');
$expired->setAccessible(true);
$expired->setValue(null, false);

$_COOKIE['mailchimp_landing_site'] = 'https://example.com/?utm_source=newsletter';

$service = new Landing_Site_Cookie_Test_Service();
$service->expireLandingSiteCookie();
$service->expireLandingSiteCookie();
(new Landing_Site_Cookie_Test_Service())->expireLandingSiteCookie();

landing_site_cookie_assert(
    1 === count($GLOBALS['mailchimp_set_cookie_calls']),
    'expiry cookie is sent only once per request across repeated calls and instances'
);
landing_site_cookie_assert(
    !isset($_COOKIE['mailchimp_landing_site']),
    'request cookie is unset after expiry so the stale value is not reused'
);
landing_site_cookie_assert(
    array_key_exists('mailchimp_landing_site', $service->session) && false === $service->session['mailchimp_landing_site'],
    'landing site session value is cleared'
);

echo "All landing-site cookie expiry tests passed.\n";

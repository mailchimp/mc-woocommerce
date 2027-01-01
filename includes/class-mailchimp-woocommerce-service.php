<?php

/**
 * Created by MailChimp.
 *
 * Name: Ryan Hungate
 * Email: ryan@vextras.com
 * Date: 2/17/16
 * Time: 12:03 PM
 */
class MailChimp_Service extends MailChimp_WooCommerce_Options
{
    protected $user_email = null;
    protected $previous_email = null;
    protected $user_language = null;
    protected $force_cart_post = false;
    protected $cart_was_submitted = false;
    protected $cart_was_deleted = false;
    protected $cart = array();
    protected $cart_token = null;
    protected $validated_cart_db = false;
    // this is used during rest api requests to force the user update through the is_admin function
    protected $force_user_update = false;
    /** @var null|static */
    protected static $_instance = null;

    /**
     * @return MailChimp_Service
     */
    public static function instance()
    {
        if (!empty(static::$_instance)) {
            return static::$_instance;
        }
        $env = mailchimp_environment_variables();
        static::$_instance = new MailChimp_Service();
        static::$_instance->setVersion($env->version);
        return static::$_instance;
    }

    /**
     * hook fired when we know everything is booted
     */
    public function wooIsRunning()
    {
        // make sure the site option for setting the mailchimp_carts has been saved.
        $this->validated_cart_db = \Mailchimp_Woocommerce_DB_Helpers::get_option('mailchimp_woocommerce_db_mailchimp_carts');
        $this->is_admin = current_user_can('administrator');
    }

    /**
     * @param $r
     * @param $url
     * @return mixed
     */
    public function addHttpRequestArgs( $r, $url ) {
        // not sure whether or not we need to implement something like this yet.
        //$r['headers']['Authorization'] = 'Basic ' . base64_encode('username:password');
        return $r;
    }

    /**
     * @param $key
     * @param $default
     * @return mixed
     */
    protected function cookie($key, $default = null)
    {
        // if we're not allowed to use cookies, just return the default
        if ($this->is_admin || !mailchimp_allowed_to_use_cookie($key)) {
            return $default;
        }

        return isset($_COOKIE[$key]) ? $_COOKIE[$key] : $default;
    }

    /**
     * This should only fire on a web based order so we can do real campaign tracking here.
     *
     * @param $order_id
     * @return array|void
     */
    public function onNewOrder($order_id)
    {
        $order = MailChimp_WooCommerce_HPOS::get_order($order_id);
        if (!mailchimp_is_configured()) {
        	return;
        }

        // grab the landing site cookie if we have one here.
        $landing_site = $this->getLandingSiteCookie();
        if (empty($landing_site) && is_a($order, 'WC_Order')) {
            $landing_site =  $order->get_meta('mailchimp_woocommerce_landing_site');
        }

        // expire the landing site cookie so we can rinse and repeat tracking
        $this->expireLandingSiteCookie();

        // remove this record from the db.
        $this->clearCartData();

        return array (
            'landing_site' => $landing_site
        );
    }

	/**
	 * @param $order_id
	 * @param $old_status
	 * @param $new_status
	 */
    public function handleOrderStatusChanged($order_id, $old_status, $new_status)
    {
        if (!mailchimp_is_configured()) return;

        $tracking = null;
        $newOrder = false;

        if ("pending" == $old_status && ("processing" == $new_status || "completed" == $new_status)) {
            $tracking = $this->onNewOrder($order_id);
            $newOrder = true;
        }

        mailchimp_log('debug', "Order ID {$order_id} was {$old_status} and is now {$new_status}", array('new_order' => $newOrder, 'tracking' => $tracking));

        $this->onOrderSave($order_id, $tracking, $newOrder);
    }

	/**
	 * @param $order_id
	 * @param null $tracking
	 * @param null $newOrder
	 */
    public function onOrderSave($order_id, $tracking = null, $newOrder = null)
    {
        if (!mailchimp_is_configured()) return;
        // queue up the single order to be processed.
        $landing_site = isset($tracking) && isset($tracking['landing_site']) ? $tracking['landing_site'] : null;
        $language = $newOrder ? substr( get_locale(), 0, 2 ) : null;

        $gdpr_fields = isset($_POST['mailchimp_woocommerce_gdpr']) ?
            $_POST['mailchimp_woocommerce_gdpr'] : false;

        $is_subscribed = isset($_POST['mailchimp_woocommerce_newsletter']) ?
            (bool) $_POST['mailchimp_woocommerce_newsletter'] : false;

        // update the post meta with landing site details
        if (!empty($landing_site)) {
            MailChimp_WooCommerce_HPOS::update_order_meta($order_id, 'mailchimp_woocommerce_landing_site', $landing_site);
            //update_post_meta($order_id, 'mailchimp_woocommerce_landing_site', $landing_site);
        }

        // if we have gdpr fields in the post - let's save them to the order
        if (!empty($gdpr_fields)) {
            MailChimp_WooCommerce_HPOS::update_order_meta($order_id, 'mailchimp_woocommerce_gdpr_fields', $gdpr_fields);
            //update_post_meta($order_id, "mailchimp_woocommerce_gdpr_fields", $gdpr_fields);
        }

		// on order save
        if ($is_subscribed) {
            MailChimp_WooCommerce_HPOS::update_order_meta($order_id, 'mailchimp_woocommerce_is_subscribed', true);
	        if ($order = MailChimp_WooCommerce_HPOS::get_order($order_id)) {
				if ($user_id = $order->get_user_id()) {
					update_user_meta($user_id, 'mailchimp_woocommerce_is_subscribed', true);
				}
	        }
        }

        $handler = new MailChimp_WooCommerce_Single_Order($order_id, null, $landing_site, $language, $gdpr_fields);
        $handler->is_update = $newOrder ? !$newOrder : null;
        $handler->is_admin_save = is_admin();
        $handler->prepend_to_queue = mailchimp_should_prepend_live_traffic_to_queue();

        mailchimp_handle_or_queue_live($handler, 90);
    }

    /**
     * @param $order_id
     */
    public function onPartiallyRefunded($order_id)
    {
        if (!mailchimp_is_configured()) return;

        $handler = new MailChimp_WooCommerce_Single_Order($order_id, null, null, null);
        $handler->partially_refunded = true;
        $handler->prepend_to_queue = mailchimp_should_prepend_live_traffic_to_queue();
        mailchimp_handle_or_queue_live($handler);
    }

    /**
     * Clear the card data for a user.
     */
    public function clearCartData()
    {
        if (($user_email = $this->getCurrentUserEmail()) && $this->canModifyCart($user_email)) {
            $this->deleteCart(mailchimp_hash_trim_lower($user_email));
            $this->cart_was_deleted = true;
        }
    }

	/**
	 * Fired on woocommerce_cart_item_removed.
	 *
	 * WooCommerce fires this before WC_Cart::calculate_totals() (priority 20) has run, and the
	 * session copy of the cart is only rewritten by WC_Cart_Session::set_session() on
	 * woocommerce_after_calculate_totals. Reading the session here would hand us the pre-removal
	 * contents, so removing the last item looked like a normal update and the cart got deleted
	 * and immediately re-added in Mailchimp. Read the live cart object instead.
	 *
	 * @param null $cart_item_key
	 *
	 * @return bool|mixed|null
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function handleCartItemRemoved($cart_item_key = null)
    {
        $cart = $this->getCartItems(true);

        // if we couldn't read the live cart don't guess, and definitely don't delete anything.
        if (!is_array($cart)) {
            return false;
        }

        $this->cart = $cart;

        if (empty($cart)) {
            return $this->handleCartEmptied();
        }

        return $this->handleCartUpdated();
    }

	/**
	 * Fired on woocommerce_cart_emptied, and from handleCartItemRemoved() when the last item goes.
	 *
	 * Nothing else was listening for this, so an "empty cart" action left the abandoned cart sitting
	 * in Mailchimp and the shopper kept getting "you left something behind" emails.
	 *
	 * Careful with $clear_persistent_cart: WooCommerce also empties the cart on logout and when it
	 * throws away an invalid session cookie (WC_Session_Handler::forget_session), and those go
	 * through wc_empty_cart() which passes false so the persistent cart in usermeta survives. That
	 * shopper has not abandoned anything, so we leave their Mailchimp cart alone. A real empty -
	 * the Store API "remove all items" route, a post-payment clear, or an empty-cart plugin calling
	 * WC()->cart->empty_cart() - passes true.
	 *
	 * @param bool $clear_persistent_cart
	 *
	 * @return bool
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function handleCartEmptied($clear_persistent_cart = true)
    {
        if (mailchimp_carts_disabled() || $this->is_admin || !mailchimp_is_configured()) {
            return false;
        }

        // logout / session teardown - not an abandoned cart.
        if (!$clear_persistent_cart || doing_action('wp_logout')) {
            return false;
        }

        // the order flow already tears the cart down (onNewOrder + the Single_Order job), and
        // WC_Checkout empties the cart right after, so don't pay for a second delete at checkout.
        if ($this->cart_was_deleted) {
            return false;
        }

        if (!($user_email = $this->getCurrentUserEmail())) {
            return false;
        }

        if (mailchimp_email_is_privacy_protected($user_email)) {
            return false;
        }

        // the email comes from a cookie the browser controls - only the cart's owner may delete it.
        if (!$this->canModifyCart($user_email)) {
            return false;
        }

        $uid = mailchimp_hash_trim_lower($user_email);

        // trackCart() writes the local row every time we post a cart, so no row means there is
        // nothing in Mailchimp to delete. wc_clear_cart_after_payment() empties the cart on every
        // single order-received page load, so without this we would fire a DELETE on each refresh.
        if ($this->validated_cart_db && !$this->getCart($uid)) {
            mailchimp_delete_job_by_id($uid, 'MailChimp_WooCommerce_Cart_Update');
            return false;
        }

        $this->cart = array();
        $this->cart_was_deleted = true;

        // drop the local row too, otherwise a later ?mc_cart_id= click re-hydrates the emptied
        // cart into the woo session and pushes it straight back up to Mailchimp.
        $this->deleteCart($uid);
        if ($this->api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($uid) {
            return $api->deleteCartByID($this->getUniqueStoreID(), $uid);
        })) {
            mailchimp_log('ac.cart_emptied', "Deleted cart [$user_email] :: ID [$uid]");
        }

        return true;
    }

	/**
	 * @param null $updated
	 *
	 * @return bool|mixed|null
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function handleCartUpdated($updated = null)
    {
        if (mailchimp_carts_disabled()) {
            return $updated;
        }

        if ($updated === false || $this->is_admin || $this->cart_was_submitted || !mailchimp_is_configured()) {
            return !is_null($updated) ? $updated : false;
        }

        if (empty($this->cart)) {
            $this->cart = $this->getCartItems();
        }

        if (($user_email = $this->getCurrentUserEmail())) {

            // let's skip this right here - no need to go any further.
            if (mailchimp_email_is_privacy_protected($user_email)) {
                return !is_null($updated) ? $updated : false;
            }

            // if the user chose to send to subscribers only we need to do a quick check
            // to see if this email has already subscribed.
            if (mailchimp_carts_subscribers_only() || mailchimp_submit_subscribed_only()) {
                $transient_key = mailchimp_hash_trim_lower($user_email).".mc.status";
                $cached_status = mailchimp_get_transient($transient_key);
                if ($cached_status === null) {
                    $cached_status = mailchimp_get_subscriber_status($user_email);
                    mailchimp_set_transient($transient_key, $cached_status ? $cached_status : false, 300);
                }

                if (isset($cached_status['value'])) {
	                $cached_status = $cached_status['value'];
                }

                if ($cached_status !== 'subscribed') {
                    mailchimp_debug('filter', "preventing {$user_email} from submitting cart data due to subscriber settings.");
                    return $updated;
                }
            }

            // the email comes from the request or a cookie, so on its own it proves nothing - only the
            // cart's owner may overwrite or delete it. The response to the browser stays the same either
            // way, so this can't be used to probe which addresses have a saved cart.
            if (!$this->canModifyCart($user_email)) {
                mailchimp_debug('carts', "blocked cart update for {$user_email} :: this browser does not own that cart");
                return !is_null($updated) ? $updated : false;
            }

            $previous = $this->getPreviousEmailFromSession();

            $uid = mailchimp_hash_trim_lower($user_email);

            $unique_sid = $this->getUniqueStoreID();

            // delete the previous records.
            if (!empty($previous) && $previous !== $user_email && $this->canModifyCart($previous)) {

                $previous_email = mailchimp_hash_trim_lower($previous);
                $this->deleteCart($previous_email);
                if ($this->api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($unique_sid, $previous_email) {
                    return $api->deleteCartByID($unique_sid, $previous_email);
                })) {
                    mailchimp_log('ac.cart_swap', "Deleted cart [$previous] :: ID [$previous_email]");
                }
            }

            // Discard queued snapshots before the remote call can fail.
            if (empty($this->cart)) {
                $this->deleteCart($uid);
                $this->cart_was_deleted = true;
            }

            // delete the current cart record if there is one
            $this->api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($unique_sid, $uid) {
                return $api->deleteCartByID($unique_sid, $uid);
            });

            if ($this->cart && !empty($this->cart)) {

                // track the cart locally so we can repopulate things for cross device compatibility.
                $token = $this->resolveCartToken($uid);
                $this->trackCart($uid, $user_email, $token);

                $this->cart_was_submitted = true;

                // get user language or default to admin main language
                $language = $this->user_language ?: substr(get_locale(), 0, 2);

                $session_id = function_exists('WC') && WC()->session ? WC()->session->get_customer_id() : null;

                // fire up the job handler
                $handler = new MailChimp_WooCommerce_Cart_Update($uid, $user_email, $this->cart, $language, $session_id);

                // a cart carries no consent: the newsletter checkbox is captured when the order is placed.
                $handler->setCartToken($token);
                $handler->prepend_to_queue = true;
                mailchimp_handle_or_queue_live($handler);
            }

            return !is_null($updated) ? $updated : true;
        }

        return !is_null($updated) ? $updated : false;
    }

    /**
     * @param $post_id
     */
    public function handleNewCoupon($post_id)
    {
        $this->handleCouponSaved($post_id, new WC_Coupon($post_id));
    }

    /**
     * @param $post_id
     * @param null $coupon
     */
    public function handleCouponSaved($post_id, $coupon = null)
    {
        if (!mailchimp_is_configured()) return;

        if ($coupon instanceof WC_Coupon) {
            mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_SingleCoupon($post_id));
        }
    }

    /**
     * @param $post_id
     */
    public function handleCouponRestored($post_id)
    {
        $this->handleCouponSaved($post_id, new WC_Coupon($post_id));
    }

    /**
     * @param WC_Data          $object   The deleted or trashed object.
     * @param WP_REST_Response $response The response data.
     * @param WP_REST_Request  $request  The request sent to the API.
     */
    public function handleAPICouponUpdated($object, $response, $request)
    {
        try {
            mailchimp_log('api.promo_code.updated', "api promo code {$object->get_id()} hook");
            $this->handleCouponSaved($object->get_id(), $object);
        } catch (Exception $e) {
            mailchimp_error('api updated promo code', $e->getMessage());
        }
    }

    /**
     * @param WC_Data          $object   The deleted or trashed object.
	 * @param WP_REST_Response $response The response data.
     * @param WP_REST_Request  $request  The request sent to the API.
     */
    public function handleAPICouponTrashed($object, $response, $request)
    {
        try {
            $deleted = mailchimp_get_api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($request) {
                return $api->deletePromoRule(mailchimp_get_store_id(), $request['id']);
            });
            if ($deleted) mailchimp_log('api.promo_code.deleted', "deleted promo code {$request['id']}");
            else mailchimp_log('api.promo_code.delete_fail', "Unable to delete promo code {$request['id']}");
        } catch (Exception $e) {
            mailchimp_error('delete promo code', $e->getMessage());
        }
    }

    /**
     * When a product post has been updated, handle or queue syncing when key fields have changed.
     *
     * @param int     $post_ID     The ID of the post/product being updated
     * @param WP_Post $post_after  The post object as it existed before the update
     * @param WP_Post $post_before The post object as it exists after the update
     * @return void
     */
    public function handleProductUpdated( int $post_ID, ?WP_Post $post_after, ?WP_Post $post_before )
    {
        mailchimp_log('product.updated', "1");
        if (is_null($post_after) || is_null($post_before)) {
            return;
        }

        if ('product' !== $post_after->post_type) {
            return;
        }

        // Only work with products that have certain statuses
        if (! mailchimp_is_configured()) {
            return;
        }

        /// old filter array('trash', 'auto-draft', 'draft', 'pending', 'private')
        if (in_array($post_after->post_status, array('trash', 'auto-draft'))) {
            mailchimp_log('product.update.blocked', "product {$post_ID} was blocked because status is {$post_after->post_status}");
            return;
        }

        // Check if product title or description has been altered
        if ($post_after->post_title !== $post_before->post_title
            || $post_after->post_content !== $post_before->post_content
            || $post_after->post_status !== $post_before->post_status
            || $post_after->post_excerpt !== $post_before->post_excerpt
        ) {
            mailchimp_handle_or_queue_live( new MailChimp_WooCommerce_Single_Product($post_ID), 5);
        }
    }

    /**
     * @param WC_Product $product
     * @param $data
     */
    public function handleProcessProductMeta($product, $data)
    {
        if (!is_array($data) || empty($data) || !$product) {
            return;
        }

        $valid_keys = apply_filters( 'mailchimp_filter_valid_keys', array(
            '_thumbnail_id',
            'description',
            'image_id',
            'price',
            'sku',
            'regular_price',
            'sale_price',
            '_stock_status',
            'stock_quantity',
            '_stock',
            'stock_status',
            'manage_stock',
            'gallery_image_ids',
            'name',
            'status',
            'slug',
            'backorders'
        ) );

        // if there's not a valid prop in the update, just skip this.
        if (!array_intersect($valid_keys, $data)) {
            return;
        }

        $id = $product->get_id();

        mailchimp_debug('action', "handleProcessProductMeta {$id} update being queued", array(
            'data' => $data,
        ));

        if ($product instanceof WC_Product_Variation) {
			mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product_Variation($id), 5);
		} else {
			$id = $product->get_parent_id() > 0 ? $product->get_parent_id() : $product->get_id();

			mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product($id), 5);
		}
    }

	/**
	 * When the _stock, _thumbnail_id,
     * meta is updated for a product, handle or queue syncing updates.
	 *
	 * @param int    $meta_id     The ID of the post meta entry that was updated
	 * @param int    $object_id   The ID of the object the post meta entry is attached to
	 * @param string $meta_key    The key of the meta entry that was updated
	 * @param mixed  $_meta_value The value of the meta entry that was updated
	 * @return void
	 */
	public function handleProductMetaUpdated($meta_id, $object_id, $meta_key, $_meta_value)
    {
		// If we're not working with the meta key used to store stock quantity, bail
		if (!in_array($meta_key, array('_thumbnail_id'), true)) {
			return;
		}

		// Confirm that we're working with an object that is a WooCommerce product with a certain status
		$product = wc_get_product($object_id);

        // this isn't working properly for some hooks.
        if (!$product) {
            return;
        }

		if (!in_array($product->get_status(), array('trash', 'auto-draft', 'draft', 'pending', 'private'))) {
			if ($product instanceof WC_Product) {
				mailchimp_debug('queue', "handling meta update for meta [{$meta_key}] on product {$object_id}");
				mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product($object_id), 5);
			} else if ($product instanceof WC_Product_Variation){
				mailchimp_debug('queue', "handling meta update for meta [{$meta_key}] on product variation {$object_id}");
				mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product_Variation($object_id), 5);
			}
		}
	}

	/**
	 * Add a listener that updates the marketing status timestamp on users when the subscription status is changed.
	 * @param $meta_id
	 * @param $object_id
	 * @param $meta_key
	 * @param $_meta_value
	 *
	 * @return void
	 */
	public function handleUserMetaUpdated($meta_id, $object_id, $meta_key, $_meta_value)
	{
		if ('mailchimp_woocommerce_is_subscribed' === $meta_key) {
			update_user_meta($object_id, 'mailchimp_woocommerce_marketing_status_updated_at', time());
            // any time we update this status from the rest api, we need to honor this.
            if ($this->is_request_to_rest_api()) {
                mailchimp_debug('user_meta', "updating subscriber status through the API", array(
                    'id' => $object_id,
                ));
                // allow the force user update to go through real quick
                $this->force_user_update = true;
                // process the user updated request.
                $this->handleUserUpdated($object_id, null);
                // set the force request back to false after we process this request
                $this->force_user_update = false;
            }
		}
	}

	/**
	 * If a product has been updated and isn't an existing post, handle or queue syncing updates.
	 *
	 * @param int     $post_ID           The ID of the post that was updated/created
	 * @param WP_Post $post              The post object that was updated/created
	 * @param bool    $is_existing_post  Whether the updated post existed before the update
	 * @return void
	 */
	public function handleProductCreated($post_ID, WP_Post $post, $is_existing_post)
    {
		// Since the handleProductUpdated() function above handles product updates, bail for existing posts/products.
		if ($is_existing_post || !mailchimp_is_configured()) {
			return;
		}

		// If the product is of a certain status, process it. ( old values included 'draft', 'pending')
		if (!in_array($post->post_status, array('trash', 'auto-draft', 'draft', 'pending', 'private'))) {
			mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product($post_ID), 5);
		}
	}

	/**
	 * If the product type has changed from variable to simple, then we delete this product from MailChimp.
	 *
	 * @param int $variation_id
	 */
	public function handleDeleteProductVariation($variation_id) {
		try {
            if (!mailchimp_is_configured()) {
                return;
            }
			$product = MailChimp_WooCommerce_HPOS::get_product($variation_id);

			$product_id = $product ? $product->get_parent_id() : null;

			$deleted = mailchimp_get_api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($product_id, $variation_id) {
				return $api->deleteStoreProductVariation(mailchimp_get_store_id(), $product_id, $variation_id);
			});
			if ($deleted) mailchimp_log('product_variation.deleted', "deleted product variation {$variation_id}");
			else mailchimp_log('product_variation.delete_fail', "Unable to deleted product variation {$variation_id}");
		} catch (Exception $e) {
			mailchimp_error('delete product variation', $e->getMessage());
		}
	}

    public function handleProductVariationUpdated($variation_id, $product)
    {
        try {
            if (!mailchimp_is_configured()) {
                return;
            }

            mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product_Variation($variation_id), 5);
        } catch (Exception $e) {
            mailchimp_error('update product variation', $e->getMessage());
        }
    }

    /**
     * Fire new order and order save handling/queueing events when a shop_order post is saved.
     *
     * @param $order_id
     * @param $order
     * @param $is_existing_post
     */
	public function handleOrderSaved($order_id, $order, $is_existing_post)
    {
		if (!mailchimp_is_configured()) {
			return;
		}

        $tracking = $this->onNewOrder($order_id);
        $this->onOrderSave($order_id, $tracking, !$is_existing_post);
	}

    /**
     * @param $order_id
     * @param $order
     */
	public function handleOrderCreate($order_id, $order = null) {
		if (empty($order)) $order = MailChimp_WooCommerce_HPOS::get_order($order_id);
        $this->handleOrderSaved($order_id, $order, false);
    }

	/**
	 * @param $order_id
	 * @param $order
	 */
	public function handleOrderUpdate($order_id, $order = null) {
		// Recording sync history writes order meta; that save must never re-queue the order.
		if (MailChimp_WooCommerce_Order_Sync_History::is_writing($order_id)) {
			return;
		}
		if (empty($order)) $order = MailChimp_WooCommerce_HPOS::get_order($order_id);
        if ($order && $order->get_status() === 'checkout-draft' && $order->is_created_via( 'store-api' )) {
            if ($order->get_billing_email()) {
                $this->set_user_from_block_checkout($order->get_billing_email());
                $this->handleCartUpdated();
                return;
            }
        }
		mailchimp_log('handleOrderUpdate', 'order_status');
		$this->handleOrderSaved($order_id, $order, true);
	}

    /**
     * @param $post_id
     */
    public function handlePostTrashed($post_id)
    {
        if (!mailchimp_is_configured()) return;
        switch (get_post_type($post_id)) {
            case 'shop_coupon':
                try {
                    $deleted = mailchimp_get_api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($post_id) {
                        return $api->deletePromoRule(mailchimp_get_store_id(), $post_id);
                    });
                    if ($deleted) mailchimp_log('promo_code.deleted', "deleted promo code {$post_id}");
                    else mailchimp_log('promo_code.delete_fail', "Unable to delete promo code {$post_id}");
                } catch (Exception $e) {
                    mailchimp_error('delete promo code', $e->getMessage());
                }
                break;
            case 'product':
                try {
                    $deleted = mailchimp_get_api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($post_id) {
                        return $api->deleteStoreProduct(mailchimp_get_store_id(), $post_id);
                    });
                    if ($deleted) mailchimp_log('product.deleted', "deleted product {$post_id}");
                    else mailchimp_log('product.delete_fail', "Unable to deleted product {$post_id}");
                } catch (Exception $e) {
                    mailchimp_error('delete product', $e->getMessage());
                }
                break;
        }
    }

    /**
     * @param $product_id
     * @param $new_categories
     * @param $tt_ids
     * @param $taxonomy
     * @param $append
     * @param $old_categories
     * @return false|void
     */
    public function handleProductCategoriesChange($product_id, $new_categories, $tt_ids, $taxonomy, $append, $old_categories)
    {
        try {
            if (!mailchimp_is_configured()) {
                return false;
            }

            if ($taxonomy !== 'product_cat') {
                return;
            }

            // Find added and removed categories
            $added_categories = array_diff($new_categories, $old_categories);
            $removed_categories = array_diff($old_categories, $new_categories);

            $categories_to_process = array_merge($added_categories, $removed_categories);

            foreach ($categories_to_process as $category_id) {
                mailchimp_handle_or_queue_live(new Mailchimp_WooCommerce_Single_Product_Category($category_id), 6);

                mailchimp_debug('product_cat_changes', "Product ID {$product_id} assigned categories: ", [
                    'processing' => $category_id,
                ]);
            }
        } catch (Exception $e) {
            mailchimp_error('product_cat.update', 'Failed to push products to category', array(
                'message' => $e->getMessage()
            ));
        }
    }

    /**
     * @param $term_id
     * @return void
     */
    public function handleProductCategory($term_id) {
        try {
            if (!mailchimp_is_configured()) {
                return false;
            }

            if ($term = get_term($term_id, 'product_cat')) {
                $transformer = new MailChimp_WooCommerce_Transform_Product_Categories();

                $product_category = $transformer->transform($term);

                mailchimp_debug('product_cat.update',"Updating product category " , [
                    'mc_term' => $product_category->toArray(),
                    'term' => $term
                ]);

                mailchimp_get_api()->executeCallback(function (MailChimp_WooCommerce_MailChimpApi $api) use ($term_id, $product_category) {
                    return $api->updateProductCategory(mailchimp_get_store_id(), $term_id, $product_category);
                });

                mailchimp_log('product_cat.update',"Updated product category $term_id");
            }
        } catch (Exception $e) {
            mailchimp_error('product_cat.update', 'Failed to update product category', array(
                'message' => $e->getMessage()
            ));
        }
    }

    /**
     * @param $post_id
     * @return void
     */
    public function handlePostRestored($post_id)
    {
        if (!mailchimp_is_configured() || !($post = MailChimp_WooCommerce_HPOS::get_type( $post_id ))) {
        	return;
        }

        // don't handle any of these statuses because they're not ready for the show
        if (in_array($post->post_status, array('trash', 'auto-draft', 'draft', 'pending', 'private'))) {
            return;
        }

        switch(get_post_type($post_id)) {
            case 'shop_coupon':
                $this->handleCouponRestored($post_id);
                break;
            case 'product':
                mailchimp_handle_or_queue_live(new MailChimp_WooCommerce_Single_Product($post_id), 5);
                break;
        }
    }

    /**
     * @param $user_id
     */
    public function handleUserRegistration($user_id)
    {
        if (!mailchimp_is_configured()) return;


        if (isset($_POST['mailchimp_woocommerce_newsletter'])) {
            $subscribed = (bool)isset($_POST['mailchimp_woocommerce_newsletter']) && $_POST['mailchimp_woocommerce_newsletter'];
        } else {
            // if no status posted, get the status from existing MC users
            $user = new WP_User($user_id);
            $email = $user->user_email;

            $status = mailchimp_get_subscriber_status($email);

            $subscribed = $status === 'subscribed';
        }

        if (isset($_POST['mailchimp_woocommerce_newsletter']) && $_POST['mailchimp_woocommerce_newsletter']) {
            $gdpr_fields = isset($_POST['mailchimp_woocommerce_gdpr']) ?
                $_POST['mailchimp_woocommerce_gdpr'] : false;
        } else {
        	$gdpr_fields = null;
        }

        // update the user meta with the 'is_subscribed' form element
        update_user_meta($user_id, 'mailchimp_woocommerce_is_subscribed', $subscribed);

        // get user language
		$language = get_user_meta($user_id, 'locale', true);
		if (strpos($language, '_') !== false) {
			$languageArray = explode('_', $language);
			$language = $languageArray[0];
		}

        if ($subscribed) {
            $job = new MailChimp_WooCommerce_User_Submit($user_id, '1', null, $language, $gdpr_fields);
            mailchimp_handle_or_queue_live($job);
        }
    }

    /**
     * @param $user_id
     * @param $old_user_data
     */
    function handleUserUpdated($user_id, $old_user_data)
    {
        if (!mailchimp_is_configured()) return;

        // check if user_my_account_opt_in_save is processing on frontend.
        // or if it's happening through a force update rest api request
        if ( !is_admin() && !$this->force_user_update ) return;

        // only update this person if they were marked as subscribed before
        $is_subscribed = get_user_meta($user_id, 'mailchimp_woocommerce_is_subscribed', true) ?? 'transactional';
        $gdpr_fields = get_user_meta($user_id, 'mailchimp_woocommerce_gdpr_fields', true);

		// get user language
		$language = get_user_meta($user_id, 'locale', true);
		if (strpos($language, '_') !== false) {
			$languageArray = explode('_', $language);
			$language = $languageArray[0];
		}

        if ( ! $is_subscribed && mailchimp_submit_subscribed_only() ) {
            if ($old_user_data && isset($old_user_data->user_email)) {
	            mailchimp_debug('filter', "{$old_user_data->user_email} was blocked due to subscriber only settings");
            }
	        return;
        }

        $job = new MailChimp_WooCommerce_User_Submit(
            $user_id,
            $is_subscribed,
            $old_user_data,
			$language,
            !empty($gdpr_fields) ? $gdpr_fields : null
        );
        $job->prepend_to_queue = mailchimp_should_prepend_live_traffic_to_queue();
        // only send this update if the user actually has a boolean value.
        mailchimp_handle_or_queue_live($job);
    }

    /**
     * Delete all the options pointing to the pages, and re-start the sync process.
     * @param bool $only_products
     * @return bool
     */
    protected function syncProducts($only_products = false)
    {
        if (!$this->isAdmin()) return false;
        $this->removePointers(true, ($only_products ? false : true));
        \Mailchimp_Woocommerce_DB_Helpers::update_option('mailchimp-woocommerce-sync.orders.prevent', $only_products);
        MailChimp_WooCommerce_Process_Products::push();
        return true;
    }

    /**
     * @return bool|string
     */
    public function getCurrentUserEmail()
    {
        if (isset($this->user_email) && !empty($this->user_email)) {
            return $this->user_email = strtolower($this->user_email);
        }

        $user = wp_get_current_user();
        $email = ($user->ID > 0 && isset($user->user_email)) ? $user->user_email : $this->getEmailFromSession();

        return $this->user_email = strtolower($email);
    }

    /**
     * @param bool $force_live read straight from the live WC_Cart object instead of the session copy.
     *                         WooCommerce only writes the session copy on woocommerce_after_calculate_totals,
     *                         so during woocommerce_cart_item_removed the session still holds the
     *                         pre-removal contents and would make an emptied cart look populated.
     * @return bool|array
     */
    public function getCartItems($force_live = false)
    {
        if ($force_live) {
            if (!function_exists('WC') || !($woo = WC()) || !$woo->cart) {
                return $this->cart = false;
            }
            $cart_session = array();
            foreach ($woo->cart->get_cart() as $key => $values) {
                $cart_session[$key] = $values;
                unset($cart_session[$key]['data']); // Unset product object
            }
            return $this->cart = $cart_session;
        }

        if (!($this->cart = $this->getWooSession('cart', false))) {
			if (!function_exists('WC')) {
				$this->cart = false;
			} else if (WC()->cart) {
				$this->cart = WC()->cart->get_cart();
			} else {
				return false;
			}
        } else {
            $cart_session = array();
            foreach ( $this->cart as $key => $values ) {
                $cart_session[$key] = $values;
                unset($cart_session[$key]['data']); // Unset product object
            }
            return $this->cart = $cart_session;
        }

        return is_array($this->cart) ? $this->cart : false;
    }

	/**
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function handleCampaignTracking()
    {
        if (!mailchimp_allowed_to_use_cookie('mailchimp_user_email')) {
            return;
        }

        // set the landing site cookie if we don't have one.
        $this->setLandingSiteCookie();

        $cookie_duration = $this->getCookieDuration();

        // if we have a query string of the mc_cart_id in the URL, that means we are sending a campaign from MC.
        // The id is derived from the email, so it's only honored together with the cart's secret token,
        // which is only ever handed out in that cart's recovery link.
        if (isset($_GET['mc_cart_id'], $_GET['mc_cart_token']) && is_string($_GET['mc_cart_id']) && is_string($_GET['mc_cart_token']) && !isset($_GET['removed_item'])) {

            // try to pull the cart from the database.
            $cart = $this->getCart($_GET['mc_cart_id']);

            if ($cart && !empty($cart->token) && hash_equals((string) $cart->token, $_GET['mc_cart_token'])) {

                // set the current user email
                $this->user_email = trim(str_replace(' ','+', $cart->email));

                if (($current_email = $this->getEmailFromSession()) && $current_email !== $this->user_email) {
                    $this->previous_email = $current_email;
                    mailchimp_set_cookie('mailchimp_user_previous_email',$this->user_email, $cookie_duration, '/');
                }

                // cookie the current email, and the token so this device can keep updating the cart.
                mailchimp_set_cookie('mailchimp_user_email', $this->user_email, $cookie_duration, '/' );
                $this->setCartToken($cart->token);

                $cart_data = unserialize($cart->cart, array('allowed_classes' => false));

                if (!empty($cart_data)) {
                    // set the cart data.
                    $this->setWooSession('cart', $cart_data);

                    mailchimp_debug('carts', "manually setting cart data for {$this->user_email}", array(
                        'cart_id' => $_GET['mc_cart_id'],
                        'cart' => $cart->cart,
                    ));
                }
            }
        }

        if (isset($_GET['mc_eid']) && is_string($_GET['mc_eid'])) {
            mailchimp_set_cookie('mailchimp_email_id', trim($_GET['mc_eid']), $cookie_duration, '/' );
        }

        if (isset($_GET['mc_cid'])) {
            $campaign = sanitize_text_field( wp_unslash($_GET['mc_cid']));
            if ( function_exists('WC') && WC()->session && $campaign) {
                WC()->session->set( 'mc_cid', $campaign );
            }

            mailchimp_set_cookie('mailchimp_campaign_id', $campaign, $cookie_duration, '/' );
        }
    }

    function inject_mailchimp_attribution(WC_Order $order, array $params )
    {
        if ( ! apply_filters( 'mailchimp_woocommerce_inject_order_attribution', true, $order, $params ) ) {
			return;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
            return;
        }

        $session_entry = $params['session_entry'] ?? null;

        if ( empty($session_entry) ) {
            return;
        }
        parse_str( parse_url( $session_entry, PHP_URL_QUERY ), $query_params );

        $mc_cid = $query_params['mc_cid'] ?? WC()->session->get( 'mc_cid' ) ?? null;

        if ( empty( $mc_cid ) ) {
            return;
        }

        $prefix = '_wc_order_attribution_';

        if ( ! empty( $mc_cid ) ) {
            $order->update_meta_data( '_mailchimp_campaign_id', $mc_cid );

			// WooCommerce marks direct visits source_type=typein with placeholder UTM values such as (direct)/(none). Only typein, or an empty source_type with no real UTM values, may use the Mailchimp fallback (writing all four fields); any other source_type or a real UTM value is preserved untouched.
			$has_existing_utm = ! in_array( strtolower( trim( (string) $order->get_meta( $prefix . 'source_type' ) ) ), array( '', 'typein' ), true ) || ! empty( array_diff( array_map( function ( $value ) { return strtolower( trim( (string) $value ) ); }, array( $order->get_meta( $prefix . 'utm_campaign' ), $order->get_meta( $prefix . 'utm_source' ), $order->get_meta( $prefix . 'utm_medium' ) ) ), array( '', '(direct)', '(none)', '(not set)' ) ) );
			$wrote_fallback = false;

			if ( ! $has_existing_utm ) {
				$order->update_meta_data( $prefix . 'utm_campaign', $mc_cid );
				$wrote_fallback = true;
			}
            if ( ! $has_existing_utm ) {
				$order->update_meta_data( $prefix . 'utm_source', 'mailchimp' );
				$wrote_fallback = true;
			}
        

        if ( ! $has_existing_utm ) {
				$order->update_meta_data( $prefix . 'utm_medium', 'email' );
				$wrote_fallback = true;
			}

			if ( $wrote_fallback && ! $has_existing_utm ) {
				$order->update_meta_data( $prefix . 'source_type', 'utm' );
			}
		}

		$order->save_meta_data();
    }

    /**
     * @return bool
     * Checks if the current request is a WP REST API request.
     */
    function is_rest() {
        if (defined('REST_REQUEST') && REST_REQUEST
            || isset($_GET['rest_route'])
            && is_string($_GET['rest_route'])
            && strpos( $_GET['rest_route'] , '/', 0 ) === 0)
            return true;

        global $wp_rewrite;
        if ($wp_rewrite === null) $wp_rewrite = new WP_Rewrite();

        $rest_url = wp_parse_url( trailingslashit( rest_url( ) ) );
        $current_url = wp_parse_url( add_query_arg( array( ) ) );

        $current_url_path = $current_url['path'] ?? '/';
        $rest_url_path = $rest_url['path'] ?? '';

        return !empty($current_url_path) && !empty($rest_url_path) && strpos( (string) $current_url_path, (string) $rest_url_path, 0 ) === 0;
    }

    /**
     * Check if is request to our REST API.
     *
     * @return bool
     */
    protected function is_request_to_rest_api() {
        if ( empty( $_SERVER['REQUEST_URI'] ) ) {
            return false;
        }

        $rest_prefix = trailingslashit( rest_get_url_prefix() );
        $request_uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );

        // Check if the request is to the WC API endpoints.
        $woocommerce = ( false !== strpos( $request_uri, $rest_prefix . 'wc/' ) );

        // Allow third party plugins use our authentication methods.
        $third_party = ( false !== strpos( $request_uri, $rest_prefix . 'wc-' ) );

        return apply_filters( 'woocommerce_rest_is_request_to_rest_api', $woocommerce || $third_party );
    }

    /**
     * @return mixed|null
     */
    public function getLandingSiteCookie()
    {
        $cookie = $this->cookie('mailchimp_landing_site', false);

        if (empty($cookie)) {
            $cookie = $this->getWooSession('mailchimp_landing_site', false);
        }

        return $cookie;
    }

    /**
     * @return $this
     */
    public function setLandingSiteCookie()
    {
        // if we're not allowed to use this cookie, just return
        if (!mailchimp_allowed_to_use_cookie('mailchimp_landing_site')) {
            return $this;
        }

        if (isset($_GET['expire_landing_site'])) $this->expireLandingSiteCookie();

        // if we already have a cookie here, we need to skip it.
        if ($this->getLandingSiteCookie() != false) return $this;

        // grab the current landing url since it's a referral.
        $landing_site = home_url() . wp_unslash($_SERVER['REQUEST_URI']);

        // Catch all possible file requests to avoid false positives
        // We need to catch just real pages of the website
        // Catching images, videos and fonts file types
        preg_match("/^.*\.(ai|bmp|gif|ico|jpeg|jpg|png|ps|psd|svg|tif|tiff|fnt|fon|otf|ttf|3g2|3gp|avi|flv|h264|m4v|mkv|mov|mp4|mpg|mpeg|rm|swf|vob|wmv|aif|cda|mid|midi|mp3|mpa|ogg|wav|wma|wpl)$/i", $landing_site, $matches);

        if (!empty($landing_site) && !wp_doing_ajax() && ( count($matches) == 0 ) && !$this->is_rest() && mailchimp_landing_tracking_enabled() ) {
            mailchimp_set_cookie('mailchimp_landing_site', $landing_site, $this->getCookieDuration(), '/' );
            $this->setWooSession('mailchimp_landing_site', $landing_site);
        }

        return $this;
    }

    /**
     * @return array|bool|string
     */
    public function getReferer()
    {
        if (function_exists('wp_get_referer')) {
            return wp_get_referer();
        }
        if (!empty($_REQUEST['_wp_http_referer'])) {
            return wp_unslash($_REQUEST['_wp_http_referer']);
        } elseif (!empty($_SERVER['HTTP_REFERER'])) {
            return wp_unslash( $_SERVER['HTTP_REFERER']);
        }
        return false;
    }

    /**
     * @return $this
     */
    public function expireLandingSiteCookie()
    {
        if (!mailchimp_allowed_to_use_cookie('mailchimp_landing_site')) {
            return $this;
        }
        if ( !$this->is_rest() ) {
            mailchimp_set_cookie('mailchimp_landing_site', false, $this->getCookieDuration(), '/' );
            $this->setWooSession('mailchimp_landing_site', false);
        }

        return $this;
    }

    /**
     * @return bool
     */
    protected function getEmailFromSession()
    {
        return $this->cookie('mailchimp_user_email', false);
    }

    /**
     * @return bool
     */
    protected function getPreviousEmailFromSession()
    {
        if ($this->previous_email) {
            return $this->previous_email = strtolower($this->previous_email);
        }
        $email = $this->cookie('mailchimp_user_previous_email', false);
        return $email ? strtolower($email) : false;
    }

    /**
     * @param $key
     * @param null $default
     * @return mixed|null
     */
    public function getWooSession($key, $default = null)
    {
        if (!function_exists('WC')) return $default;

        if (!($woo = WC()) || empty($woo->session)) {
            return $default;
        }

        // not really sure why this would be the case, but if there is no session we can't get it anyway.
        if (!is_object($woo->session) || !method_exists($woo->session, 'get')) {
            return $default;
        }

        return $woo->session->get($key, $default);
    }

    /**
     * @param $key
     * @param $value
     * @return $this
     */
    public function setWooSession($key, $value)
    {
        if (!function_exists('WC')) return $this;

        if (!($woo = WC()) || empty($woo->session)) {
            return $this;
        }

        $woo->session->set($key, $value);

        return $this;
    }

    /**
     * @param $key
     * @return $this
     */
    public function removeWooSession($key)
    {
        if (!function_exists('WC')) return $this;

        if (!($woo = WC()) || empty($woo->session)) {
            return $this;
        }

        $woo->session->__unset($key);
        return $this;
    }

	/**
	 * @param $email
	 *
	 * @return bool
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function set_user_from_block_checkout($email)
    {
        if (!mailchimp_allowed_to_use_cookie('mailchimp_user_email')) {
            return false;
        }
        if (!empty($email)) {
            $cookie_duration = $this->getCookieDuration();
            $this->user_email = trim(str_replace(' ','+', $email));
            if (($current_email = $this->getEmailFromSession()) && $current_email !== $this->user_email) {
                $this->previous_email = $current_email;
                $this->force_cart_post = true;
                mailchimp_set_cookie('mailchimp_user_previous_email',$this->user_email, $cookie_duration, '/' );
            }
            mailchimp_set_cookie('mailchimp_user_email', $this->user_email, $cookie_duration, '/' );
            $this->getCartItems();
//            if (isset($_GET['mc_language'])) {
//                $this->user_language = $_GET['mc_language'];
//            }
            $this->handleCartUpdated();
            return true;
        }
        return false;
    }

	/**
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function set_user_by_email()
    {
        if (mailchimp_carts_disabled()) {
            $this->respondJSON(array('success' => false, 'message' => 'filter blocked due to carts being disabled'));
        }

        if ($this->is_admin) {
            $this->respondJSON(array('success' => false, 'message' => 'admin carts are not tracked.'));
        }

        if (!mailchimp_allowed_to_use_cookie('mailchimp_user_email')) {
            $this->respondJSON(array('success' => false, 'email' => false, 'message' => 'filter blocked due to cookie preferences'));
        }

        if ($this->doingAjax() && isset($_POST['email'])) {
            $cookie_duration = $this->getCookieDuration();

            $this->user_email = trim(str_replace(' ','+', $_POST['email']));

            if (($current_email = $this->getEmailFromSession()) && $current_email !== $this->user_email) {
                $this->previous_email = $current_email;
                $this->force_cart_post = true;
                mailchimp_set_cookie('mailchimp_user_previous_email',$this->user_email, $cookie_duration, '/' );
            }

            mailchimp_set_cookie('mailchimp_user_email', $this->user_email, $cookie_duration, '/' );

            $this->getCartItems();

            if (isset($_POST['mc_language'])) {
                $this->user_language = $_POST['mc_language'];
            }

            // the request may carry the newsletter checkbox state, but anyone can send one naming any address,
            // so it is not consent. The checkout records the checkbox when the order is placed (onOrderSave).

            $this->handleCartUpdated();

            $this->respondJSON(array(
                'success' => true,
                'email' => $this->user_email,
                'previous' => $this->previous_email,
                'cart' => $this->cart,
            ));
        }

        $this->respondJSON(array('success' => false, 'email' => false));
    }

    /**
     * @param string $time
     * @return int
     */
    protected function getCookieDuration($time = 'thirty_days')
    {
        $durations = array(
            'one_day' => 86400, 'seven_days' => 604800, 'fourteen_days' => 1209600, 'thirty_days' => 2419200,
        );

        if (!array_key_exists($time, $durations)) {
            $time = 'thirty_days';
        }

        return time() + $durations[$time];
    }

    /**
     * @param $key
     * @param bool $default
     * @return bool
     */
    protected function get($key, $default = false)
    {
        if (!isset($_REQUEST['mailchimp-woocommerce']) || !isset($_REQUEST['mailchimp-woocommerce'][$key])) {
            return $default;
        }
        return $_REQUEST['mailchimp-woocommerce'][$key];
    }

    /**
     * @param $uid
     * @return array|bool|null|object|void
     */
    protected function getCart($uid)
    {
        if (!$this->validated_cart_db) return false;

        global $wpdb;

        $table = "{$wpdb->prefix}mailchimp_carts";
        $statement = "SELECT * FROM $table WHERE id = %s";
        $sql = $wpdb->prepare($statement, $uid);

        if (($saved_cart = $wpdb->get_row($sql)) && !empty($saved_cart)) {
            return $saved_cart;
        }

        return false;
    }

	/**
	 * @param $uid
	 *
	 * @return bool
	 */
    protected function deleteCart($uid)
    {
        mailchimp_delete_job_by_id($uid, 'MailChimp_WooCommerce_Cart_Update');

        if (!$this->validated_cart_db) return false;

        global $wpdb;
        $table = "{$wpdb->prefix}mailchimp_carts";
        $sql = $wpdb->prepare("DELETE FROM $table WHERE id = %s", $uid);
        $wpdb->query($sql);

        return true;
    }

    /**
     * Whether this request may overwrite or delete the saved cart for $email.
     *
     * Cart records are keyed on the email, and the email arrives from the request or from a cookie the
     * browser sets itself, so it proves nothing. Ownership is proven by the cart's secret token (issued
     * to the browser that first saved the cart, and carried to other devices by the recovery link), or
     * by being logged in as the account that owns that email. An address nobody has saved a cart for yet
     * can be claimed by whoever uses it first - the same as typing an email into a guest checkout.
     *
     * @param string $email
     * @return bool
     */
    protected function canModifyCart($email)
    {
        if (empty($email)) {
            return false;
        }

        if ($this->currentUserOwnsEmail($email)) {
            return true;
        }

        // without the local table there is no record of who owns a cart, so don't touch anyone's.
        if (!$this->validated_cart_db) {
            return false;
        }

        if (!($saved = $this->getCart(mailchimp_hash_trim_lower($email)))) {
            return true;
        }

        $token = $this->getCartToken();

        return !empty($saved->token) && !empty($token) && hash_equals((string) $saved->token, $token);
    }

    /**
     * Whether the request is from a shopper logged in to the account that holds $email.
     *
     * @param string $email
     * @return bool
     */
    protected function currentUserOwnsEmail($email)
    {
        if (empty($email)) {
            return false;
        }

        $user = wp_get_current_user();

        return $user && $user->ID > 0 && !empty($user->user_email)
            && strtolower(trim($user->user_email)) === strtolower(trim($email));
    }

    /**
     * The token to store on the cart for $uid: keep the row's existing token so other devices holding
     * the recovery link stay valid, otherwise reuse this browser's token or mint a new one. Only call
     * this after canModifyCart() has passed.
     *
     * @param string $uid
     * @return string
     */
    protected function resolveCartToken($uid)
    {
        $saved = $this->getCart($uid);

        if ($saved && !empty($saved->token)) {
            $token = (string) $saved->token;
        } else if (!($token = $this->getCartToken())) {
            $token = wp_generate_password(32, false);
        }

        if ($token !== $this->getCartToken()) {
            $this->setCartToken($token);
        }

        return $token;
    }

    /**
     * @return string|null
     */
    protected function getCartToken()
    {
        if (!empty($this->cart_token)) {
            return $this->cart_token;
        }

        // same consent gate as the email cookie it pairs with.
        if ($this->is_admin || !mailchimp_allowed_to_use_cookie('mailchimp_user_email')) {
            return null;
        }

        $token = isset($_COOKIE['mailchimp_cart_token']) ? $_COOKIE['mailchimp_cart_token'] : null;

        return is_string($token) && preg_match('/^[A-Za-z0-9]{32}$/', $token) ? $token : null;
    }

    /**
     * @param string $token
     * @return $this
     */
    protected function setCartToken($token)
    {
        $this->cart_token = $token;

        if (mailchimp_allowed_to_use_cookie('mailchimp_user_email') && !headers_sent()) {
            // httponly - the browser's scripts never need it.
            mailchimp_set_cookie('mailchimp_cart_token', $token, $this->getCookieDuration(), '/', '', true, true);
        }

        return $this;
    }

    /**
     * @param $uid
     * @param $email
     * @param string $token the cart's ownership token, see resolveCartToken()
     * @return bool
     */
    protected function trackCart($uid, $email, $token)
    {
        if (!$this->validated_cart_db) return false;

        $hash = md5(strtolower($email));
        $transient_key = "mailchimp-woocommerce-cart-{$hash}";

        // let's set a transient here to block dup inserts
        if (get_transient($transient_key)) {
            return false;
        }

        // insert the transient
        set_transient($transient_key, true, 5);

        global $wpdb;

        // Some people don't want to see these logs when they're in debug mode
        $wpdb->suppress_errors();

        $table = "{$wpdb->prefix}mailchimp_carts";

        $statement = "SELECT * FROM $table WHERE id = %s";
        $sql = $wpdb->prepare($statement, $uid);

        $user_id = get_current_user_id();

        if (($saved_cart = $wpdb->get_row($sql)) && is_object($saved_cart)) {
            $statement = "UPDATE {$table} SET `cart` = '%s', `email` = '%s', `user_id` = %s, `token` = '%s' WHERE `id` = '%s'";
            $sql = $wpdb->prepare($statement, array(maybe_serialize($this->cart), $email, $user_id, $token, $uid));
            try {
                $wpdb->query($sql);
                delete_transient($transient_key);
            } catch (Exception $e) {
                return false;
            }
        } else {
            try {
                $wpdb->insert("{$wpdb->prefix}mailchimp_carts", array(
                    'id' => $uid,
                    'email' => $email,
                    'user_id' => (int) $user_id,
                    'cart'  => maybe_serialize($this->cart),
                    'token' => $token,
                    'created_at'   => gmdate('Y-m-d H:i:s', time()),
                ));
                delete_transient($transient_key);
            } catch (Exception $e) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param $data
     */
    protected function respondJSON($data)
    {
        header('Content-Type: application/json');
        echo json_encode($data);
        exit;
    }

    /**
     * @param null $obj_id
     * @return bool
     */
    public function mailchimp_process_single_job($obj_id = null) {
        try {
            // not sure why this is happening - but we need to prepare for it and return false when it does.
            if (empty($obj_id)) {
                return false;
            }
            // get job row from db
            global $wpdb;
            $current_action = current_action();
            $sql = $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mailchimp_jobs	WHERE obj_id = %s AND job LIKE %s", array($obj_id, "%{$current_action}%") );
            $job_row = $wpdb->get_row( $sql );

            if (is_null($job_row) || !is_object($job_row)) {
                if ($wpdb->last_error) {
                    mailchimp_debug('database error on mailchimp_jobs insert', $wpdb->last_error);
                }
                mailchimp_error('action_scheduler.process_job.fail','Job '.current_action().' not found at '.$wpdb->prefix.'_mailchimp_jobs database table :: obj_id '.$obj_id);
                return false;
            }
            // get variables
            $job = unserialize($job_row->job);

            $job_id = $job_row->id;

            // Explicitly pass even null for historical/invalid jobs: never stamp them with time().
            mailchimp_get_api()->executeCallback(
                function (MailChimp_WooCommerce_MailChimpApi $api) use ($job) {
                    return $job->handle();
                },
                $job instanceof Mailchimp_Woocommerce_Job && $job->is_live_event ? $job->get_notified_at() : null
            );

            // delete processed job
            $sql = $wpdb->prepare("DELETE FROM {$wpdb->prefix}mailchimp_jobs WHERE id = %s AND obj_id = %s", array($job_id, $obj_id));
            $wpdb->query($sql);

            return true;
        } catch (Exception $e) {
            $message = !empty($e->getMessage()) ? ' - ' . $e->getMessage() :'';

            mailchimp_debug('action_scheduler.process_job.fail', (isset($job) ? get_class($job) : '') . ' :: obj_id '.$obj_id . ' :: ' .get_class($e) . $message);
        }
        return false;
    }

	/**
	 * @throws MailChimp_WooCommerce_Error
	 * @throws MailChimp_WooCommerce_RateLimitError
	 * @throws MailChimp_WooCommerce_ServerError
	 */
    public function mailchimp_process_sync_manager()
    {
        $sync_stats_manager = new MailChimp_WooCommerce_Process_Full_Sync_Manager();
        $sync_stats_manager->handle();
    }

    /**
     * Display the Mailchimp checkbox on the admin page
     * @param $user
     */
    public function user_subscribed_profile( $user )
    {
        $admin = MailChimp_WooCommerce_Admin::instance();
        $admin->display_user_profile_info( $user );
    }

    /**
     * Update the user meta from the admin page
     * @param $user_id
     */
    public function user_update_subscribe_status( $user_id )
    {
    	$subscribed = isset($_POST['mailchimp_woocommerce_is_subscribed_radio']) ? $_POST['mailchimp_woocommerce_is_subscribed_radio'] : '';
        $gdpr_fields = isset($_POST['mailchimp_woocommerce_gdpr']) ? $_POST['mailchimp_woocommerce_gdpr'] : null;

        // set a site transient that will prevent overlapping updates from refreshing the page on the admin user view
        mailchimp_set_transient("updating_subscriber_status.{$user_id}", true, 300);

        mailchimp_log("profile", 'user_update_subscribe_status', array(
            'subscribed' => $subscribed,
            'user_id' => $user_id,
            'gdpr_fields' => $gdpr_fields,
        ));

	    $user = get_user_by('id', $user_id);

	    if ( $user && $user->user_email ) {
		    $email_hash = md5( strtolower( trim( $user->user_email ) ) );
		    $list_id = mailchimp_get_list_id();
		    $transient = "mailchimp-woocommerce-subscribed.{$list_id}.{$email_hash}";
		    \Mailchimp_Woocommerce_DB_Helpers::delete_transient( $transient );
	    }

        update_user_meta($user_id, 'mailchimp_woocommerce_is_subscribed', $subscribed);
        update_user_meta($user_id, 'mailchimp_woocommerce_gdpr_fields', $gdpr_fields);
        mailchimp_set_transient("mailchimp_woocommerce_gdpr_fields_{$user_id}", $gdpr_fields, 300);
    }
}


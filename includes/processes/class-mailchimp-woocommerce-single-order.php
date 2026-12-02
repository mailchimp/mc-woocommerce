<?php

/**
 * Created by Vextras.
 *
 * Name: Ryan Hungate
 * Email: ryan@vextras.com
 * Date: 7/15/16
 * Time: 11:42 AM
 */


class MailChimp_WooCommerce_Single_Order extends Mailchimp_Woocommerce_Job
{
    public $id;
    public $cart_session_id;
    public $landing_site;
    public $user_language;
    public $is_update = false;
    public $is_admin_save = false;
    public $is_full_sync = false;
    public $partially_refunded = false;
    public $gdpr_fields = false;
    protected $woo_order_number = false;
    protected $is_amazon_order = false;
    protected $is_privacy_restricted = false;
    /** @var bool */
    // this is going to be a flag to run different code paths without refactoring everything yet
    protected $using_new_audience_flow = true;

    /**
     * @var null|WC_Order|WC_Order_Refund
     */
    protected $woo_order = null;

    /**
     * MailChimp_WooCommerce_Single_Order constructor.
     *
     * @param null $id
     * @param null $cart_session_id
     * @param null $landing_site
     * @param null $user_language
     * @param null $gdpr_fields
     */
    public function __construct($id = null, $cart_session_id = null, $landing_site = null, $user_language = null, $gdpr_fields = null)
    {
        if (!empty($id)) $this->id = $id;
        if (!empty($cart_session_id)) $this->cart_session_id = $cart_session_id;
        if (!empty($landing_site)) $this->landing_site = $landing_site;
        if (!empty($user_language)) $this->user_language = $user_language;
        if (!empty($gdpr_fields)) $this->gdpr_fields = $gdpr_fields;
    }

    /**
     * @param null $id
     * @return MailChimp_WooCommerce_Single_Order
     */
    public function setId($id)
    {
        $this->id = $id;

        return $this;
    }

    /**
     * @param $is_full_sync
     *
     * @return $this
     */
    public function set_full_sync($is_full_sync)
    {
        $this->is_full_sync = $is_full_sync;

        return $this;
    }

    /**
     * @return false
     * @throws MailChimp_WooCommerce_Error
     * @throws MailChimp_WooCommerce_RateLimitError
     * @throws MailChimp_WooCommerce_ServerError
     */
    public function handle()
    {
        $this->process();

        // the job finished processing - the queue guard set in mailchimp_handle_or_queue() is no longer needed,
        // remove it right away instead of leaving the row in wp_options until it expires.
        if (!empty($this->id)) {
            delete_transient("mailchimp_order_being_processed_{$this->id}");
        }

        return false;
    }

    /**
     * @return false
     * @throws MailChimp_WooCommerce_Error
     * @throws MailChimp_WooCommerce_RateLimitError
     * @throws MailChimp_WooCommerce_ServerError
     */
    public function process()
    {
        if (!mailchimp_is_configured() || !($api = mailchimp_get_api())) {
            mailchimp_debug(get_called_class(), 'Mailchimp is not configured properly');
            $this->record_sync_event('skipped', 'not_configured');
            return false;
        }

        // make sure we tell the system this is a sync job and not a live job
        $api->setIsSyncing($this->is_full_sync);

        $store_id = mailchimp_get_store_id();

        // this will set the woo_order variable or return false.
        if (!($woo_order_number = $this->getRealOrderNumber())) {
            mailchimp_log('order_submit.failure', "There is no real order number to use for order ID {$this->id}.");
            $this->record_sync_event('failed', 'order_number_unavailable');
            return false;
        }

        $order_post_type_list = apply_filters( 'mailchimp_should_push_order_post_type_list', [
            'shop_order'
        ]);

        if ( ! in_array( $this->woo_order->get_type(), $order_post_type_list ) ) {
            mailchimp_log('filter', "Order {$woo_order_number} was skipped by the filter");
            $this->record_sync_event('skipped', 'order_type_filtered');
            return false;
        }

        $wordpress_user_id = $this->woo_order->get_user_id();
        $user = $wordpress_user_id ? get_user_by( 'ID', $wordpress_user_id ) : false;

        if ( $user ) {
            $restricted_roles = array('administrator');
            $allowed_roles = array();
            $allowed_roles = apply_filters('mailchimp_campaign_user_roles', $allowed_roles );
            if ( ( count( $allowed_roles ) && count( array_intersect( $allowed_roles, $user->roles ) ) === 0 ) || ( count( array_intersect( $restricted_roles, $user->roles ) ) !== 0 ) ) {
                mailchimp_log( 'order_process', "Order #{$woo_order_number} skipped, user #{$this->woo_order->get_user_id()} user role is not in the list" );
                $this->record_sync_event('skipped', 'user_role_filtered');
                return false;
            }
        }

        if ($this->is_full_sync) {
            $plugin_options = \Mailchimp_Woocommerce_DB_Helpers::get_option('mailchimp-woocommerce');
            $subscribe_setting = (string)$plugin_options['mailchimp_auto_subscribe'];
            $should_auto_subscribe = $subscribe_setting === '1';
            $only_sync_existing = $subscribe_setting === '2';
            try {
                if ($only_sync_existing) {
                    mailchimp_debug('logic', "checking if the member {$this->woo_order->get_billing_email()} exists first before pushing the order");
                    $member = $api->member(mailchimp_get_list_id(), $this->woo_order->get_billing_email());

                    if (!in_array($member['status'], ['transactional', 'subscribed', 'pending'])) {
                        mailchimp_log('order.customer.sync-only-existing', "Skipped {$this->woo_order->get_billing_email()} because it has status {$member['status']} in mailchimp");
                        $this->record_sync_event('skipped', 'existing_member_status');
                        return false;
                    }
                }
            } catch (\Exception $e) {
                mailchimp_log( 'order_process', "Order #{$woo_order_number} skipped, user #{$this->woo_order->get_user_id()} was not present in the audience." );
                $this->record_sync_event('failed', 'audience_lookup_failed');
                return false;
            }
        }

        $job = new MailChimp_WooCommerce_Transform_Orders();
        $job->setSyncing($this->is_full_sync);

        try {
            $call = $api->getStoreOrder($store_id, $woo_order_number, true) ? 'updateStoreOrder' : 'addStoreOrder';
        } catch (Exception $e) {
            if ($e instanceof MailChimp_WooCommerce_RateLimitError) {
                sleep(2);
                mailchimp_error('order_submit.error', mailchimp_error_trace($e, "RateLimited :: #{$this->id}"));
                $this->retry();
                $this->record_sync_event('retrying', 'rate_limit_lookup');
            }
            $call = 'addStoreOrder';
        }

        $new_order = $call === 'addStoreOrder';

        if (!$this->is_admin_save && $new_order && $this->is_update === true) {
            mailchimp_log('order_submit.filter', "Order ID {$this->id} was new, but skipping because this job was supposed to be an update.");
            $this->record_sync_event('skipped', 'update_without_remote_order');
            return false;
        }

        // if we already pushed this order into the system, we need to unset it now just in case there
        // was another campaign that had been sent and this was only an order update.
        if (!$new_order) {
            $this->landing_site = null;
        }

        // if this is not currently in mailchimp - and we have the saved GDPR fields from
        // we can use the post meta for gdpr fields that were saved during checkout.
        if (!$this->is_full_sync && $new_order && empty($this->gdpr_fields)) {
            $this->gdpr_fields = $this->woo_order->get_meta('mailchimp_woocommerce_gdpr_fields');
            mailchimp_debug('order_submit', "GDPR fields are not set on a new order so we are pulling them from order meta", [
                'order_id' => $this->id,
                'gdpr_fields' => $this->gdpr_fields
            ]);
        }

        $email = null;

        try {
            $has_doi_enabled = !$this->is_full_sync && mailchimp_list_has_double_optin();
        } catch (\Exception $e) {
            $has_doi_enabled = false;
        }

        // will either add or update the order
        $order_submitted = false;
        try {
            // transform the order
            $order = $job->transform($this->woo_order);
            // all subscriber logic has now been changed

            $original_woo_status = $order->getOriginalWooStatus();

            // don't allow this to happen.
            if ($original_woo_status === 'checkout-draft') {
                mailchimp_debug('filter', "Order {$woo_order_number} is in draft status and can not be submitted");
                $this->record_sync_event('skipped', 'draft');
                return false;
            }

            // if the order is new, and has been flagged as a status that should not be pushed over to
            // Mailchimp - just ignore it and log it.
            if ($new_order && $order->shouldIgnoreIfNotInMailchimp()) {
                mailchimp_debug('filter', "order {$woo_order_number} is in {$original_woo_status} status, and is being skipped for now.");
                $this->record_sync_event('skipped', 'new_status_ignored');
                return false;
            }

            // see if we need to prevent this order from being submitted.
            $email = $order->getCustomer()->getEmailAddress();
            // see if we have a bad email

            $sms_consent_enabled = mailchimp_sms_consent_enabled();
            if (!$sms_consent_enabled && $this->shouldSkipOrder($email, $order->getId())) {
                return false;
            }

            // let's use this or not use this based on the status.
            if ($order->getCustomer()->getOptInStatus()) {
                $api->useAutoDoi($has_doi_enabled);
            }

            $current_status = null;

            // for live traffic, if the customer was not opted in, and we should only submit subscribers: return false
            if (!$this->is_full_sync && (!$order->getCustomer()->getOptInStatus() && mailchimp_submit_subscribed_only())) {
                mailchimp_debug('filter', "#{$woo_order_number} was blocked due to subscriber only settings and current mailchimp status was {$current_status}");
                $this->record_sync_event('skipped', 'subscribers_only');
                return false;
            }

            // will be the same as the customer id. an md5'd hash of a lowercased email.
            $this->cart_session_id = $order->getCustomer()->getId();

            if ($original_woo_status !== 'pending') {
                // delete the AC cart record.
                $deleted_abandoned_cart = !empty($this->cart_session_id) && $api->deleteCartByID($store_id, $this->cart_session_id);
            }

            // skip amazon orders and skip privacy protected orders.
            if ($order->isFlaggedAsAmazonOrder()) {
                mailchimp_log('validation.amazon', "Order #{$woo_order_number} was placed through Amazon. Skipping!");
                $this->record_sync_event('skipped', 'amazon_order');
                return false;
            } elseif ($order->isFlaggedAsPrivacyProtected()) {
                mailchimp_log('validation.gdpr', "Order #{$woo_order_number} is GDPR restricted. Skipping!");
                $this->record_sync_event('skipped', 'privacy_restricted');
                return false;
            }

            if ($new_order) {
                // if single sync and
                // if the order is in failed or cancelled status - and it's brand new, we shouldn't submit it.
                if (!$this->is_full_sync && in_array($order->getFinancialStatus(), array('failed', 'cancelled')) || $original_woo_status === 'pending') {
                    mailchimp_log('order_submit', "#{$order->getId()} has a financial status of {$order->getFinancialStatus()} and was skipped.");
                    $this->record_sync_event('skipped', 'new_financial_status');
                    return false;
                }
                // if full sync and
                // if the original woocommerce status is actually pending, we need to skip these on new orders because
                // it is probably happening due to 3rd party payment processing and it's still pending. These orders
                // don't always make it over because someone could be cancelling out of the payment there.
                if ($this->is_full_sync && !in_array(strtolower($order->getFinancialStatus()), array('processing', 'completed', 'paid'))) {
                    mailchimp_log('order_submit', "#{$order->getId()} has a financial status of {$order->getFinancialStatus()} and was skipped.");
                    $this->record_sync_event('skipped', 'initial_financial_status');
                    return false;
                }
            }

            // if this is not a full sync
            // if the order is brand new, and we already have a paid status,
            // we need to double up the post to force the confirmation + the invoice.
            if (!$this->is_full_sync && $new_order && $order->getFinancialStatus() === 'paid') {
                $order->setFinancialStatus('pending');
                $order->confirmAndPay(true);
            }

            // if we're overriding this we need to set it here.
            if ($this->partially_refunded) {
                $order->setFinancialStatus('partially_refunded');
            }

            $log = "$call :: #{$order->getId()} :: email: {$email}";

            // only do this stuff on new orders
            // apply the landing site if we have one.
            if ( $new_order && ! empty( $this->landing_site ) ) {
                $log .= ' :: landing site ' . $this->landing_site;
                $order->setLandingSite($this->landing_site);
            }

            if ($this->is_full_sync) {
                $line_items = $order->items();

                // if we don't have any line items, we need to create the mailchimp product
                // with a price of 1.00 and we'll use the inventory quantity to adjust correctly.
                if (empty($line_items) || !count($line_items)) {

                    // this will create an empty product placeholder, or return the pre populated version if already
                    // sent to Mailchimp.
                    $product = $api->createEmptyLineItemProductPlaceholder();

                    $line_item = new MailChimp_WooCommerce_LineItem();
                    $line_item->setId($product->getId());
                    $line_item->setPrice(1);
                    $line_item->setProductId($product->getId());
                    $line_item->setProductVariantId($product->getId());
                    $line_item->setQuantity((int) $order->getOrderTotal());

                    $order->addItem($line_item);

                    mailchimp_log('order_submit.error', "Order {$order->getId()} does not have any line items, so we are using 'empty_line_item_placeholder' instead.");
                }
            }

            mailchimp_debug('order_submit', " #{$woo_order_number}", $order->toArray());

            $status_if_new = $order->getCustomer()->getOptInStatus() ? 'subscribed' : 'transactional';

            // if we're using the new audience flow the contact needs to be created or updated first.
            if ($this->using_new_audience_flow && !$this->is_full_sync) {
                mailchimp_member_data_update($email, $this->user_language, 'order', $status_if_new, $order, $this->gdpr_fields, true);
                // Sync SMS consent if available
                $user_id = $this->woo_order ? $this->woo_order->get_user_id() : null;
                mailchimp_member_sms_update($email, $this->id, $user_id, 'order', $status_if_new);
            }

            try {
                // update or create
                $api_response = $api->$call($store_id, $order, false);
            } catch (Exception $e) {
                // if for whatever reason we get a product not found error, we need to iterate
                // through the order items, and use a "create mode only" on each product
                // then re-submit the order once they're in the database again.
                if (mailchimp_string_contains($e->getMessage(), 'product with the provided ID')) {
                    $api->handleProductsMissingFromAPI($order);
                    // make another attempt again to add the order.
                    $api_response = $api->$call($store_id, $order, false);
                } else {
                    throw $e;
                }
            }

            if (empty($api_response)) {
                mailchimp_error('order_submit.failure', "$call :: #{$order->getId()} :: email: {$email} produced a blank response from MailChimp");
                $this->record_sync_event('failed', 'empty_response');
                return false;
            }

            $order_submitted = true;
            $this->record_sync_event('synced', $new_order ? 'order_created' : 'order_updated');

            if (isset($deleted_abandoned_cart) && $deleted_abandoned_cart) {
                $log .= " :: abandoned cart deleted [{$this->cart_session_id}]";
            }

            // log the campaign id if we have this value from the API response.
            if ( $new_order && $api_response instanceof MailChimp_WooCommerce_Order ) {
                if (($campaign_id = $api_response->getCampaignId()) && !empty($campaign_id)) {
                    $log .= " :: campaign id {$campaign_id}";
                }
            }

            // Maybe sync subscriber to set correct member.language
            if (!$this->is_full_sync && !$this->using_new_audience_flow) {
                mailchimp_member_data_update($email, $this->user_language, 'order', $status_if_new, $order, $this->gdpr_fields, true);

                // Sync SMS consent if available
                $user_id = $this->woo_order ? $this->woo_order->get_user_id() : null;
                mailchimp_member_sms_update($email, $this->id, $user_id, 'order', $status_if_new);
            }

            // increment the sync counter
            mailchimp_register_synced_resource('orders');

            mailchimp_log('order_submit.success', $log);

            if ($new_order && $this->is_full_sync) {
                // Mailchimp needs a status name here, not a boolean (issue #1475).
                $wants_subscribed = (isset($should_auto_subscribe) && $should_auto_subscribe) || $order->getCustomer()->getOptInStatus();
                $status_if_new = $wants_subscribed ? 'subscribed' : 'transactional';
                // a historical order is not new consent: only_if_new sends this as status_if_new, so a
                // contact already in the audience (unsubscribed included) keeps the status they have.
                mailchimp_member_data_update($email, $this->user_language, 'order', $status_if_new, $order, $this->gdpr_fields, false, true);
            }

            return $api_response;
        } catch (MailChimp_WooCommerce_RateLimitError $e) {
            sleep(3);
            mailchimp_error('order_submit.error', mailchimp_error_trace($e, "RateLimited :: #{$this->id}"));
            $this->applyRateLimitedScenario();
            $this->record_sync_event('retrying', $order_submitted ? 'follow_up_error' : 'rate_limited');
            throw $e;
        } catch (MailChimp_WooCommerce_ServerError $e) {
            mailchimp_error('order_submit.error', mailchimp_error_trace($e, "{$call} :: #{$this->id}"));
            $this->record_sync_event('failed', $order_submitted ? 'follow_up_error' : 'server_error');
            throw $e;
        } catch (MailChimp_WooCommerce_Error $e) {
            mailchimp_error('order_submit.error', mailchimp_error_trace($e, "{$call} :: #{$this->id}"));
            $this->record_sync_event('failed', $order_submitted ? 'follow_up_error' : 'api_error');
            throw $e;
        } catch (Exception $e) {
            $message = strtolower($e->getMessage());
            mailchimp_error('order_submit.tracing_error', $e);
            // this can happen when a customer changes their email.
            if (isset($order) && strpos($message, 'not be changed')) {
                try {
                    mailchimp_log('order_submit.deleting_customer', "#{$order->getId()} :: email: {$email}");
                    // delete the customer before adding it again.
                    $api->deleteCustomer($store_id, $order->getCustomer()->getId());
                    // update or create
                    $api_response = $api->$call($store_id, $order, false);
                    $order_submitted = !empty($api_response);
                    $log = "Deleted Customer :: $call :: #{$order->getId()} :: email: {$email}";
                    mailchimp_log('order_submit.success', $log);
                    $this->record_sync_event($api_response ? 'synced' : 'failed', $api_response ? 'customer_recovered' : 'empty_response');
                    // if we're adding a new order and the session id is here, we need to delete the AC cart record.
                    if (!empty($this->cart_session_id)) {
                        $api->deleteCartByID($store_id, $this->cart_session_id);
                    }
                    return $api_response;
                } catch (Exception $e) {
                    mailchimp_error('order_submit.error', mailchimp_error_trace($e, 'deleting-customer-re-add :: #'.$this->id));
                }
            }
            $this->record_sync_event('failed', $order_submitted ? 'follow_up_error' : 'unexpected_error');
            throw $e;
        }
    }

    protected function record_sync_event($outcome, $reason)
    {
        $order_id = $this->woo_order ? $this->woo_order->get_id() : $this->id;
        $order_status = $this->woo_order ? $this->woo_order->get_status() : null;
        MailChimp_WooCommerce_Order_Sync_History::record($order_id, $outcome, $reason, $this->is_full_sync, $order_status);
    }

    /**
     * @return bool|string
     */
    public function getRealOrderNumber()
    {
        try {
            $this->woo_order = null;
            $this->woo_order_number = false;
            if (empty($this->id)) {
                return false;
            }
            if ( !($woo = MailChimp_WooCommerce_HPOS::get_order($this->id)) ) {
                mailchimp_log('order_sync.failure', "Order #{$this->id}. Can’t submit order without a valid ID");
                return false;
            }
            $this->woo_order = $woo;
            return $this->woo_order_number = $this->woo_order->get_order_number();
        } catch (Exception $e) {
            $this->woo_order = null;
            $this->woo_order_number = false;
            mailchimp_error('order_sync.failure', mailchimp_error_trace($e, "{$this->id} could not be loaded"));
            return false;
        }
    }

    /**
     * @param $email
     * @param $order_id
     * @return bool
     */
    protected function shouldSkipOrder($email, $order_id)
    {
        if (!is_email($email)) {
            mailchimp_log('validation.bad_email', "Order #{$order_id} has an invalid email address. Skipping!");
            $this->record_sync_event('skipped', 'bad_email');
            return true;
        }

        // make sure we can submit this order to MailChimp or skip it.
        if (mailchimp_email_is_amazon($email)) {
            mailchimp_log('validation.amazon', "Order #{$order_id} was placed through Amazon. Skipping!");
            $this->record_sync_event('skipped', 'amazon_order');
            return true;
        }

        if (mailchimp_email_is_privacy_protected($email)) {
            mailchimp_log('validation.gdpr', "Order #{$order_id} is GDPR restricted. Skipping!");
            $this->record_sync_event('skipped', 'privacy_restricted');
            return true;
        }

        return false;
    }
}

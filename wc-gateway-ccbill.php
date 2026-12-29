<?php

/**
 * Plugin Name: CCBill Payment Gateway for WooCommerce
 * Plugin URI: https://ccbill.com/doc/ccbill-woocommerce-module
 * Description: Accept CCBill payments on your WooCommerce website.
 * Version: 3.2.1
 * Author: CCBill
 * Author URI: http://www.ccbill.com/
 * License: GPLv2 or later
 *
 * @package WordPress
 * @author CCBill
 * @since 1.0.0
 */
 
 
 use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
 //use CCBill\WC_Gateway_CCBill\WC_Gateway_CCBill_Blocks;
 
 if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly
 
/* Defined minimums and constants */

define( 'WC_CCBILL_MAIN_FILE', __FILE__ );
define( 'WC_CCBILL_PLUGIN_URL', untrailingslashit( plugin_dir_url( __FILE__ ) ) );

add_action( 'plugins_loaded', 'wc_gateway_ccbill_init', 0 );

function wc_gateway_ccbill_init(){

  if (! class_exists('WC_Payment_Gateway') ) {
    return;
  }
  
  load_plugin_textdomain('wc-gateway-ccbill', false, dirname( plugin_basename( __FILE__ ) ) . '/languages');

  class WC_Gateway_CCBill extends WC_Payment_Gateway {

    var $notify_url;
    
    var $liveurl;
    var $testurl;
    var $loading_icon;
    var $baseurl_flex;
    var $oauth_token_url;
    var $transaction_url;
    var $priceVarName;
    var $periodVarName;
    var $account_no;
    var $sub_account_no;
    var $sub_account_no_recurring;
    var $plugin_base_url;
    
    var $integration_method; // Form or Advanced
    var $account_no_advanced;
    var $sub_account_token_generation;
    var $sub_account_charge_nonrecurring;
    var $sub_account_charge_recurring;
    var $frontend_username;
    var $frontend_password;
    var $backend_username;
    var $backend_password;
    
    // var $currency_code;
    // var $test_mode;
    var $form_name;
    var $is_flexform;
    var $datalink_username;
    var $datalink_password;
    var $salt;
    var $markVirtualOrdersCompleteWhenPaid;
    var $debug;
    var $ccbill_currency_codes;
    // var $paymentaction;
    // var $identity_token;
    var $log;
    var $supports_classicforms_integration;
    var $supports_flexforms_integration;
    var $supports_advanced_integration;
    var $advanced_integration;
    var $paymentaction;
    // var $test_mode;

    var $enforce_ipn_token;

    // Whether the notification being handled carried this store's IPN token.
    var $ipn_token_valid = false;
    var $force_ipv4;

    // Set while the gateway itself is driving a subscription status change, so the
    // woocommerce_subscription_status_updated handler does not act on its own writes.
    private $suppress_status_handler = false;

    // WooCommerce constructs gateway objects more than once per request (main registry,
    // Blocks integration).  Guard so the subscription-status hook is only registered by
    // the first instance; otherwise every status change is handled twice.
    private static $status_hook_registered = false;

    // Same double-construction guard for the opt-in force-IPv4 cURL hook.
    private static $ipv4_hook_registered = false;
    
    /**
     * Constructor for the gateway.
     *
     * @access public
     * @return void
     */
    public function __construct() {
      
      // The ID has to be set before $this->get_option will work, since get_option relies on the ID being set
      $this->id   = 'wc_gateway_ccbill';
      
      $this->supports_classicforms_integration = array(
        'products'
      );
      
      // NOTE on suspend/resume for FlexForms:
      // CCBill has no pause primitive, so suspend is implemented as a CCBill-side
      // cancellation (suspendCCBillSubscription) and resume as a
      // chargeByPreviousTransactionId call that creates a new, linked CCBill
      // subscription (resumeCCBillSubscription).  subscription_suspension is also
      // required by WC Subscriptions' renewal-day housekeeping, which moves the
      // subscription to on-hold before creating the renewal order;
      // subscription_reactivation is required for the on-hold -> active
      // transition (Reactivate action / status dropdown) to be offered at all.
      $this->supports_flexforms_integration = array(
        'products',
        'subscriptions',
        'subscription_cancellation',
        'subscription_suspension',
        'subscription_reactivation',
      );
              
      $this->supports_advanced_integration = array(
        'products', 
        'refunds',
        'tokenization',
        'subscriptions',
        'multiple_subscriptions',
        'subscription_cancellation', 
        'subscription_reactivation',
        'subscription_suspension', 
        'subscription_amount_changes',
        'subscription_date_changes',
        /*
        'subscription_payment_method_change_admin',
        'subscription_payment_method_change_customer',
        'subscription_payment_method_change',
        */
      );
      
      $this->ccbill_currency_codes = array( 
          'USD' => '840',
          'EUR' => '978',
          'AUD' => '036',
          'CAD' => '124',
          'GBP' => '826',
          'JPY' => '392');
          
      $this->icon = WC_CCBILL_PLUGIN_URL . '/assets/images/icons/ccbill-50.png';
      $this->loading_icon = WC_CCBILL_PLUGIN_URL . '/assets/images/icons/loading-icon.gif';
      
      
      $this->liveurl           = 'https://bill.ccbill.com/jpost/signup.cgi';
      $this->testurl           = 'https://bill.ccbill.com/jpost/signup.cgi';
      $this->baseurl_flex      = 'https://api.ccbill.com/wap-frontflex/flexforms/';
      $this->oauth_token_url   = 'https://api.ccbill.com/ccbill-auth/oauth/token';
      $this->transaction_url   = 'https://api.ccbill.com/transactions';
      // $this->method_title      = 'CCBill';
      // $this->method_description = 'Pay with your credit card using CCBill';
      $this->method_title       = __('CCBill Payments for WooCommerce', 'woocommerce-payment-gateway-ccbill');
      $this->method_description = __('Pay with your credit card using CCBill', 'woocommerce-payment-gateway-ccbill');
      $this->notify_url        = WC()->api_request_url( 'WC_Gateway_CCBill' );
      $this->priceVarName      = 'formPrice';
      $this->periodVarName     = 'formPeriod';

      // Load the settings.
      $this->init_form_fields();
      $this->init_settings();

      // Define user set variables
      $this->title              = $this->get_option( 'title' );
      $this->description        = $this->get_option( 'description' );
      $this->account_no         = $this->get_option( 'account_no' );
      $this->sub_account_no     = $this->get_option( 'sub_account_no' );
      $this->sub_account_no_recurring = $this->get_option( 'sub_account_no_recurring' );
      
      $this->plugin_base_url = untrailingslashit( plugin_dir_url( __FILE__ ) ) . '/';
      
      $this->integration_method               = $this->get_option( 'integration_method' );
      $this->advanced_integration             = $this->integration_method == 'advanced';
      $this->account_no_advanced              = $this->get_option( 'account_no_advanced' );
      $this->sub_account_token_generation     = $this->get_option( 'sub_account_token_generation' );
      $this->sub_account_charge_nonrecurring  = $this->get_option( 'sub_account_charge_nonrecurring' );
      $this->sub_account_charge_recurring     = $this->get_option( 'sub_account_charge_recurring' );
      $this->frontend_username                = $this->get_option( 'frontend_username' );
      $this->frontend_password                = $this->get_option( 'frontend_password' );
      $this->backend_username                 = $this->get_option( 'backend_username' );
      $this->backend_password                 = $this->get_option( 'backend_password' );      
      
      $this->datalink_username                = $this->get_option( 'datalink_username' );
      $this->datalink_password                = $this->get_option( 'datalink_password' );
      
      // FlexForms supports subscriptions if datalink username and password are provided
      if (isset($this->datalink_username) && !is_null($this->datalink_username) && strlen(trim($this->datalink_username)) > 0 && isset($this->datalink_password) && !is_null($this->datalink_password) && strlen(trim($this->datalink_password)) > 0)
        $this->supports_flexforms_integration[] = 'subscriptions';
      
      // $this->test_mode          = $this->get_option( 'test_mode' );
      $this->has_fields         = $this->advanced_integration; // was false with previous method
      
      /* translators: Proceed to Checkout button label */
      $order_button_text_default = $this->advanced_integration ? "Pay now with CCBill" : "Proceed to Checkout";
      $this->order_button_text = __( $order_button_text_default, 'woocommerce-payment-gateway-ccbill' );
      
      // $this->currency_code      = $this->get_option( 'currency_code' );
      $this->form_name          = $this->get_option( 'form_name' );
      $this->is_flexform        = $this->get_option( 'is_flexform' ) != 'no';
      $this->salt               = $this->get_option( 'salt' );
      $this->debug              = $this->get_option( 'debug' );
      $this->markVirtualOrdersCompleteWhenPaid = $this->get_option( 'markVirtualOrdersCompleteWhenPaid' );
      $this->enforce_ipn_token   = $this->get_option( 'enforce_ipn_token' ) === 'yes';
      $this->force_ipv4          = $this->get_option( 'force_ipv4' ) === 'yes';

      if($this->is_flexform){
        $this->liveurl = $this->baseurl_flex . $this->form_name;
        $this->priceVarName   = 'initialPrice';
        $this->periodVarName  = 'initialPeriod';
      }// end if

      $this->paymentaction    = $this->get_option( 'paymentaction', 'sale' );

      // Logs
      $this->log = new WC_Logger();
      
      $this->supports = $this->advanced_integration
                      ? $this->supports_advanced_integration : 
                        ($this->is_flexform ? $this->supports_flexforms_integration : $this->supports_classicforms_integration);

      // Actions ---------------------------------------------------      
        
      // Payment listener/API webhook
      // woocommerce_api_wc_gateway_ccbill
       add_action( 'woocommerce_api_' . $this->id, array( $this, 'check_ccbill_response' ) );

      // Opt-in experiment for the intermittent hung connections to api.ccbill.com
      // (cURL 28, 0 bytes received): resolve CCBill hosts over IPv4 only.
      if ( $this->force_ipv4 && ! self::$ipv4_hook_registered ) {
          self::$ipv4_hook_registered = true;
          add_action( 'http_api_curl', array( $this, 'force_ipv4_for_ccbill' ), 10, 3 );
      }


      if ( version_compare( WOOCOMMERCE_VERSION, '2.0.0', '>=' ) ) {
        
        // Save Settings
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
        
        // Scheduled subscription payment.  Registered in every mode: whether this
        // plugin charges a renewal is decided per subscription (a stored payment
        // token means it was created through the Advanced API), not by the mode
        // the store happens to be in today.
        add_action( 'woocommerce_scheduled_subscription_payment_' . $this->id, array( $this, 'scheduled_subscription_payment' ), 10, 2 );

        if ($this->advanced_integration) {
            
            add_action( 'woocommerce_subscriptions_changed_failing_payment_method_' . $this->id, array( $this, 'update_failing_payment_method' ), 10, 2 );
        }
        
        if ( ! self::$status_hook_registered ) {
        self::$status_hook_registered = true;
        add_action( 'woocommerce_subscription_status_updated', function( $subscription, $newStatus, $oldStatus ) {

          $this->logMessage("woocommerce_subscription_status_updated hit.  new status = " . $newStatus . "; old status = " . $oldStatus);

          // Ignore status changes this gateway is making itself.
          if ( $this->suppress_status_handler ) {
            $this->logMessage("woocommerce_subscription_status_updated | change originated from this gateway.  Exiting.");
            return;
          }

          // This hook fires for every subscription on the site, not just ours.
          if ( $subscription->get_payment_method() !== $this->id ) {
            $this->logMessage("woocommerce_subscription_status_updated | subscription " . $subscription->get_id() . " uses payment method '" . $subscription->get_payment_method() . "', not this gateway.  Exiting.");
            return;
          }

          $cancellationStatuses = array( 'cancelled', 'pending-cancel', 'pending-cancellation', 'expired' );

          if ( in_array( $newStatus, $cancellationStatuses, true ) ) {

            // If we suspended this subscription earlier, CCBill has already been told
            // to stop billing; cancelling again would just log a -2 error.
            if ( $subscription->get_meta( '_ccbill_prev_subscription_id' ) ) {
              $this->logMessage("woocommerce_subscription_status_updated | subscription " . $subscription->get_id() . " was suspended, so CCBill billing is already cancelled.  Clearing suspend markers.");
              $subscription->delete_meta_data( '_ccbill_prev_subscription_id' );
              $subscription->delete_meta_data( '_ccbill_resume_error' );
              $subscription->delete_meta_data( '_ccbill_resume_ambiguous' );
              $subscription->save();
              return;
            }

            $this->logMessage("woocommerce_subscription_status_updated | triggering cancellation of subscription " . $subscription->get_id());
            $this->triggerCCBillCancellation($subscription);
            return;
          }

          // Suspend / resume are only meaningful for FlexForms, where CCBill drives
          // the billing schedule itself.  In advanced mode this gateway initiates every
          // charge, so an on-hold subscription simply stops being charged locally.
          // A subscription with a stored payment token is charged by this gateway
          // whatever the store's current mode, so it is treated the same way.
          if ( $this->advanced_integration || ! $this->is_flexform || $subscription->get_meta( '_ccbill_payment_token' ) ) {
            $this->logMessage("woocommerce_subscription_status_updated | not a FlexForms subscription; no CCBill-side action needed for status '" . $newStatus . "'.  Exiting.");
            return;
          }

          if ( $newStatus === 'on-hold' ) {

            // WC Subscriptions parks a subscription on-hold as part of its own renewal
            // housekeeping.  Only an admin/customer-initiated hold is a real suspend.
            if ( $this->isScheduledRenewalContext() ) {
              $this->logMessage("woocommerce_subscription_status_updated | on-hold set during scheduled renewal processing, not an explicit suspend.  Exiting.");
              return;
            }

            $this->logMessage("woocommerce_subscription_status_updated | suspending subscription " . $subscription->get_id() . " at CCBill.");
            $this->suspendCCBillSubscription( $subscription );
            return;
          }

          if ( $newStatus === 'active' && $subscription->get_meta( '_ccbill_prev_subscription_id' ) ) {
            $this->logMessage("woocommerce_subscription_status_updated | reactivating subscription " . $subscription->get_id() . " at CCBill.");
            $this->resumeCCBillSubscription( $subscription );
            return;
          }

          $this->logMessage("woocommerce_subscription_status_updated | this status is not one we handle.  Exiting.");
        }, 10, 3 );
        }// end if status hook not yet registered
        
      } else {
        add_action( 'woocommerce_update_options_payment_gateways', array( $this, 'process_admin_options' ) );
      }

      if ( ! $this->is_valid_for_use() ) {
        $this->enabled = false; 
      }
      
      add_action( 'wp_enqueue_scripts', array( $this, 'payment_scripts' ) );
    }

    /**
     * Check if this gateway is enabled and available in the user's country
     *
     * @access public
     * @return bool
     */
    function is_valid_for_use() {
      
      if ( ! in_array( get_woocommerce_currency(), apply_filters( 'woocommerce_wc_gateway_ccbill_supported_currencies', array_keys($this->ccbill_currency_codes) ) ) ) {
        return false;
      }

      return true;
    }
    
    public function getCCBillDatalinkUrl ($action, $ccbillSubscriptionId) {

        $encodedDatalinkUsername = urlencode(html_entity_decode($this->datalink_username));
        $encodedDatalinkPassword = urlencode(html_entity_decode($this->datalink_password));

        $url = 'https://datalink.ccbill.com/utils/subscriptionManagement.cgi?username=' . $encodedDatalinkUsername . '&password=' . $encodedDatalinkPassword . '&clientAccnum=' . $this->account_no . '&action=' . $action . '&subscriptionId=' . $ccbillSubscriptionId;

        return $url;
    }

    /**
     * Return a copy of a datalink URL with the username/password query params
     * masked so it is safe to write to the log.
     */
    private function getRedactedDatalinkUrl ($url) {
        return preg_replace(
            '/([?&](?:username|password)=)[^&]*/i',
            '$1[REDACTED]',
            $url
        );
    }

    /**
     * True when DataLink credentials are configured.  DataLink is required for
     * FlexForms subscription management (suspend / resume / cancel at CCBill);
     * advanced-integration installs may legitimately leave it blank.
     */
    public function hasDatalinkCredentials () {
        return ! empty( trim( (string) $this->datalink_username ) )
            && ! empty( trim( (string) $this->datalink_password ) );
    }

    /**
     * Per-install shared secret for IPN URLs.  Generated once, stored in its own
     * option so it survives settings saves and plugin updates.
     */
    public function get_ipn_token () {

        $token = get_option( 'wc_gateway_ccbill_ipn_token' );

        if ( empty( $token ) ) {
            $token = bin2hex( random_bytes( 16 ) );
            update_option( 'wc_gateway_ccbill_ipn_token', $token, false );
        }

        return $token;
    }

    /**
     * Subaccount numbers are compared zero-padded to CCBill's four digits.
     */
    private function normalize_subaccount( $subAccount ) {

        $digits = preg_replace( '/\D/', '', (string) $subAccount );

        return $digits === '' ? '' : str_pad( $digits, 4, '0', STR_PAD_LEFT );
    }

    /**
     * The FlexForms subaccounts whose notifications must be seen carrying the
     * token before the requirement is switched on automatically.  The recurring
     * subaccount only counts where subscriptions can actually be sold.
     */
    public function get_ipn_token_required_subaccounts() {

        $subAccounts = array( $this->normalize_subaccount( $this->sub_account_no ) );

        if ( class_exists( 'WC_Subscriptions' ) ) {
            $subAccounts[] = $this->normalize_subaccount( $this->sub_account_no_recurring );
        }

        return array_values( array_unique( array_filter( $subAccounts, 'strlen' ) ) );
    }

    /**
     * Subaccounts a token-carrying notification has arrived from, as
     * subaccount => unix time first seen.
     */
    public function get_ipn_token_seen_subaccounts() {

        $seen = get_option( 'wc_gateway_ccbill_ipn_token_seen', array() );

        return is_array( $seen ) ? $seen : array();
    }

    /**
     * Called for a notification that carried a valid token.  Stores upgraded
     * from a version without the token have webhook URLs at CCBill that lack
     * it, so requiring it outright would drop their sales (CCBill does not
     * redeliver).  Instead the requirement arms itself once every FlexForms
     * subaccount has been seen sending the token.  This happens once: a
     * merchant who switches it off again afterwards is left alone.
     */
    private function record_ipn_token_seen() {

        if ( $this->enforce_ipn_token || $this->advanced_integration ) {
            return;
        }

        $subAccount = $this->normalize_subaccount( isset( $_REQUEST['clientSubacc'] ) ? sanitize_text_field( $_REQUEST['clientSubacc'] ) : '' );

        if ( $subAccount === '' ) {
            return;
        }

        $seen = $this->get_ipn_token_seen_subaccounts();

        if ( ! isset( $seen[ $subAccount ] ) ) {
            $seen[ $subAccount ] = time();
            update_option( 'wc_gateway_ccbill_ipn_token_seen', $seen, false );
            $this->logMessage( 'ccbill | IPN Response | first notification carrying the IPN token received from subaccount ' . $subAccount . '.' );
        }

        if ( get_option( 'wc_gateway_ccbill_ipn_token_armed' ) ) {
            return;
        }

        $required = $this->get_ipn_token_required_subaccounts();

        if ( empty( $required ) ) {
            return;
        }

        foreach ( $required as $requiredSubAccount ) {
            if ( ! isset( $seen[ $requiredSubAccount ] ) ) {
                return;
            }
        }

        $this->update_option( 'enforce_ipn_token', 'yes' );
        $this->enforce_ipn_token = true;
        update_option( 'wc_gateway_ccbill_ipn_token_armed', time(), false );

        $this->logMessage( 'ccbill | IPN Response | the IPN token has now been received from every configured subaccount (' . implode( ', ', $required ) . ').  The token requirement has been switched ON automatically.' );
    }

    /**
     * A notification was refused for lacking the token.  CCBill does not
     * redeliver, so if it was genuine the sale is lost unless the merchant
     * hears about it - remember when, for the admin notice.  Written at most
     * hourly so forged posts cannot be used to hammer the options table.
     */
    private function flag_ipn_token_rejection() {

        if ( $this->advanced_integration ) {
            return;
        }

        if ( time() - (int) get_option( 'wc_gateway_ccbill_ipn_token_rejected_at' ) > HOUR_IN_SECONDS ) {
            update_option( 'wc_gateway_ccbill_ipn_token_rejected_at', time(), false );
        }
    }

    /**
     * Whether the current visitor has shown that an order is theirs: the
     * request carries the order's key (CCBill echoes it back on the customer's
     * return), they are logged in as its customer, or it is the order their
     * checkout session is paying for.
     */
    private function visitor_owns_order( $order ) {

        $postedKey = isset( $_REQUEST['wc_orderkey'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['wc_orderkey'] ) ) : '';

        if ( $postedKey !== '' && hash_equals( (string) $order->get_order_key(), $postedKey ) ) {
            return true;
        }

        if ( is_user_logged_in() && (int) $order->get_customer_id() > 0 && (int) $order->get_customer_id() === get_current_user_id() ) {
            return true;
        }

        if ( function_exists( 'WC' ) && WC()->session ) {
            foreach ( array( 'order_awaiting_payment', 'store_api_draft_order' ) as $sessionKey ) {
                if ( (int) WC()->session->get( $sessionKey ) === (int) $order->get_id() ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a sale notification provably came from CCBill.
     *
     * Everything else a sale notification carries (order ID, order key, price,
     * the dynamic-pricing formDigest) is in the customer's own redirect to the
     * payment form, so none of it authenticates the sender.  Two values are
     * never shown to the customer:
     *
     *  - this store's IPN token, when the URL configured at CCBill carries it;
     *  - CCBill's response digest, md5( subscriptionId . '1' . salt ), sent as
     *    dynamicPricingValidationDigest on webhooks and responseDigest on the
     *    legacy Approval Post (formula confirmed against a live sale
     *    2026-12-28).  It cannot be computed without the Salt and is tied to
     *    one CCBill transaction.
     *
     * With neither, the notification is refused: no Salt and no token fails
     * closed, whatever the stored settings say.
     */
    private function sale_notification_is_authentic( $ccbillId ) {

        if ( $this->ipn_token_valid ) {
            return true;
        }

        if ( trim( (string) $this->salt ) === '' ) {
            $this->logMessage( 'ccbill | sale_notification_is_authentic | no IPN token on the request and no Salt configured: cannot authenticate.' );
            return false;
        }

        $postedDigest = '';

        foreach ( array( 'dynamicPricingValidationDigest', 'responseDigest' ) as $digestKey ) {
            $value = (string) $this->getPostValue( $digestKey );
            if ( $value !== '' ) {
                $postedDigest = strtolower( $value );
                break;
            }
        }

        if ( $postedDigest === '' ) {
            $this->logMessage( 'ccbill | sale_notification_is_authentic | no IPN token and no response digest on the request.' );
            return false;
        }

        $candidateIds = array_unique( array_filter( array( (string) $ccbillId, (string) $this->getPostValue( 'subscriptionId' ) ), 'strlen' ) );

        foreach ( $candidateIds as $candidateId ) {
            if ( hash_equals( md5( $candidateId . '1' . $this->salt ), $postedDigest ) ) {
                return true;
            }
        }

        $this->logMessage( 'ccbill | sale_notification_is_authentic | response digest does not match the Salt in the plugin settings.' );
        return false;
    }

    /**
     * The IPN URL to configure at CCBill, carrying the shared-secret token.
     * One URL works for all webhook events - routing uses the eventType field
     * in the payload.
     */
    public function get_tokenized_ipn_url () {
        return add_query_arg( 'wc_ipn_token', $this->get_ipn_token(), WC()->api_request_url( 'WC_Gateway_CCBill' ) );
    }

    /**
     * Record an IPN rejection on an order or subscription.  CCBill retries failed
     * posts, so each distinct reason is noted once, not once per retry.
     */
    private function record_ipn_rejection ( $wcObject, $reason ) {

        if ( ! $wcObject ) {
            return;
        }

        if ( $wcObject->get_meta( '_ccbill_ipn_rejected' ) === $reason ) {
            return;
        }

        $wcObject->add_order_note( sprintf(
            /* translators: %s: reason the CCBill notification was rejected */
            __( 'CCBill notification received but REJECTED: %s', 'woocommerce-payment-gateway-ccbill' ),
            $reason
        ) );
        $wcObject->update_meta_data( '_ccbill_ipn_rejected', $reason );
        $wcObject->save();
    }

    /**
     * Build a request URL for CCBill's billing API (bill.ccbill.com/jpost/billingApi.cgi).
     * This is a different endpoint from DataLink's subscriptionManagement.cgi but uses
     * the same DataLink Services Suite credentials.
     *
     * @param string $action  billingApi action name
     * @param array  $params  additional query parameters
     */
    public function getCCBillBillingApiUrl ($action, $params = array()) {

        $baseParams = array(
            'action'   => $action,
            'username' => html_entity_decode( $this->datalink_username ),
            'password' => html_entity_decode( $this->datalink_password ),
        );

        return 'https://bill.ccbill.com/jpost/billingApi.cgi?' . http_build_query( array_merge( $baseParams, $params ) );
    }

    /**
     * Parse a CCBill billingApi.cgi CSV response.
     *
     * In practice the endpoint answers in the same two-row header format as
     * DataLink responses:
     *
     *   "approved","subscriptionId"
     *   "1","0126230201000014535"
     *
     * The docs also describe a single-row positional form, which is kept as a
     * fallback:  approved: "1","<subId>"  denied: "0","<denialId>","<code>","<text>"
     * error: "-1"
     *
     * @return array {approved:bool, subscriptionId:string, declineCode:string, declineText:string, raw:string}
     */
    public function parseCCBillBillingApiResult ($body) {

        $result = array(
            'approved'       => false,
            'subscriptionId' => '',
            'declineCode'    => '',
            'declineText'    => '',
            'raw'            => trim( (string) $body ),
        );

        $rows = array_values( array_filter(
            array_map( 'trim', explode( "\n", trim( (string) $body ) ) ),
            'strlen'
        ) );

        if ( empty( $rows ) ) {
            return $result;
        }

        $parseRow = function ( $row ) {
            return array_map(
                function ( $field ) { return trim( trim( $field ), '"' ); },
                explode( ',', $row )
            );
        };

        if ( count( $rows ) >= 2 ) {
            // Header-row format: row 0 = field names, row 1 = values.
            $keys   = $parseRow( $rows[0] );
            $values = $parseRow( $rows[1] );
            $assoc  = array();
            foreach ( $keys as $i => $key ) {
                $assoc[ $key ] = isset( $values[ $i ] ) ? $values[ $i ] : '';
            }

            $result['approved']       = isset( $assoc['approved'] ) && $assoc['approved'] === '1';
            $result['subscriptionId'] = isset( $assoc['subscriptionId'] ) ? $assoc['subscriptionId'] : '';
            $result['declineCode']    = isset( $assoc['declineCode'] ) ? $assoc['declineCode'] : '';
            $result['declineText']    = isset( $assoc['declineText'] ) ? $assoc['declineText'] : '';
            return $result;
        }

        // Single-row positional fallback.
        $fields = $parseRow( $rows[0] );

        $result['approved'] = isset( $fields[0] ) && $fields[0] === '1';

        if ( $result['approved'] ) {
            $result['subscriptionId'] = isset( $fields[1] ) ? $fields[1] : '';
        } else {
            // Denied responses carry denialId in [1]; -1 error responses have nothing further.
            $result['declineCode'] = isset( $fields[2] ) ? $fields[2] : '';
            $result['declineText'] = isset( $fields[3] ) ? $fields[3] : '';
        }

        return $result;
    }

    /**
     * True when the current request is WC Subscriptions' own scheduled renewal
     * housekeeping, which moves a subscription to on-hold before creating the
     * renewal order.  We must not treat that as an admin-initiated suspend.
     */
    private function isScheduledRenewalContext () {
        return did_action( 'woocommerce_scheduled_subscription_payment' ) > 0
            || did_action( 'woocommerce_scheduled_subscription_payment_' . $this->id ) > 0
            || did_action( 'woocommerce_scheduled_subscription_payment_retry' ) > 0
            || ( function_exists( 'wcs_is_scheduled_action_context' ) && wcs_is_scheduled_action_context() );
    }

    /**
     * Convert a subscription's billing period/interval into whole days, which is
     * the only unit CCBill's billing API accepts.
     */
    private function getSubscriptionIntervalInDays ( $subscription ) {

        $period   = $subscription->get_billing_period();
        $interval = max( 1, (int) $subscription->get_billing_interval() );

        switch ( $period ) {
            case 'day':   $daysPerPeriod = 1;   break;
            case 'week':  $daysPerPeriod = 7;   break;
            case 'month': $daysPerPeriod = 30;  break;
            case 'year':  $daysPerPeriod = 365; break;
            default:      $daysPerPeriod = 30;  break;
        }

        return $daysPerPeriod * $interval;
    }
    
    public function triggerCCBillCancellation ( $subscription ) {
      
      $this->logMessage("triggerCCBillCancellation hit.  Retrieving CCBill subscription ID...");      
      
      // Get the subscription and meta data
      $ccbillSubscriptionId = $subscription->get_meta( '_ccbill_subscription_id' );
      $ccbillSyncing = $subscription->get_meta( '_ccbill_syncing' );
      
      // If the order status is currently being updated by CCBill, leave it alone
      if ($ccbillSyncing != null && $ccbillSyncing > 0) {
        $this->logMessage("CCBill Sync in progress.  Exiting.");
        return;
      }

      // DataLink is only required for FlexForms subscriptions.  In any other
      // configuration a CCBill-side cancellation is best-effort - skip quietly
      // rather than issuing a request with empty credentials.
      if ( ! $this->hasDatalinkCredentials() ) {
        $this->logMessage("triggerCCBillCancellation | DataLink credentials are not configured.  Skipping CCBill-side cancellation.");
        return false;
      }

      $this->logMessage("triggerCCBillCancellation | ccbill subscription ID: $ccbillSubscriptionId");

      // A subscription that was never paid has nothing to cancel at CCBill.
      if ( empty( $ccbillSubscriptionId ) ) {
        $this->logMessage("triggerCCBillCancellation | no CCBill subscription ID is stored.  Skipping CCBill-side cancellation.");
        return false;
      }

      $url = $this->getCCBillDatalinkUrl('cancelSubscription', $ccbillSubscriptionId);

      $this->logMessage("triggerCCBillCancellation hit.  Issuing request: " . $this->getRedactedDatalinkUrl($url));

      $response = wp_remote_get( $url, array( 'timeout' => 30 ) );

      // Check for errors
      if ( is_wp_error( $response ) ) {
          $error_message = $response->get_error_message();
          $this->logMessage("triggerCCBillCancellation | Something went wrong: $error_message");
          return false;
      } else {
          // Request was successful, retrieve the body and decode if it's JSON
          $body = wp_remote_retrieve_body( $response );
          $this->logMessage("triggerCCBillCancellation | Request was successful: $body");
          
          $resultValues = $this->parseCCBillDataLinkResult($body);
          
          return isset( $resultValues["results"] ) && $resultValues["results"] == "1";
      }
    }
    
    public function ccbillSubscriptionIsActive ( $subscription ) {
      
      $this->logMessage("ccbillSubscriptionIsActive hit.  Retrieving CCBill subscription ID...");      
      
      // Get the subscription and meta data
      $ccbillSubscriptionId = $subscription->get_meta( '_ccbill_subscription_id' );
      $ccbillSyncing = $subscription->get_meta( '_ccbill_syncing' );
      
      // If the order status is currently being updated by CCBill, leave it alone
      if ($ccbillSyncing != null && $ccbillSyncing > 0) {
        $this->logMessage("CCBill Sync in progress.  Exiting.");     
        return;
      }
      
      // Without DataLink credentials the remote status cannot be verified.
      // Callers treat false as "not verifiable" and reject - which is only
      // reachable in a misconfigured FlexForms-subscriptions store or an
      // anomalous IPN, both of which should be rejected anyway.
      if ( ! $this->hasDatalinkCredentials() ) {
        $this->logMessage("ccbillSubscriptionIsActive | DataLink credentials are not configured.  Cannot verify remote subscription status.");
        return false;
      }

      $this->logMessage("ccbillSubscriptionIsActive | ccbill subscription ID: $ccbillSubscriptionId");

      $url = $this->getCCBillDatalinkUrl('viewSubscriptionStatus', $ccbillSubscriptionId);

      $this->logMessage("ccbillSubscriptionIsActive hit.  Issuing request: " . $this->getRedactedDatalinkUrl($url));

      $response = wp_remote_get( $url, array( 'timeout' => 30 ) );

      // Check for errors
      if ( is_wp_error( $response ) ) {
          $error_message = $response->get_error_message();
          $this->logMessage("ccbillSubscriptionIsActive | Something went wrong: $error_message");
          return false;
      } else {
          // Request was successful, retrieve the body and decode if it's JSON
          $body = wp_remote_retrieve_body( $response );
          $this->logMessage("ccbillSubscriptionIsActive | Request was successful: $body");
          
          $resultValues = $this->parseCCBillDataLinkResult($body);
          
          $this->logMessage("ccbillSubscriptionIsActive | Result data: " . json_encode($resultValues));
          
          return isset( $resultValues['subscriptionStatus'] )
              && ( $resultValues['subscriptionStatus'] == "1" || $resultValues['subscriptionStatus'] == "2" );
      }
    }
    
    public function parseCCBillDataLinkResult ($body) {

      $rows = array_values( array_filter(
          array_map( 'trim', explode( "\n", (string) $body ) ),
          'strlen'
      ) );

      // Error responses (bad credentials, malformed request) can be a single
      // row or empty - there are no key/value pairs to extract.
      if ( count( $rows ) < 2 ) {
          return [];
      }

      $keys = explode(",", $rows[0]);
      $values = explode(",", $rows[1]);

      $resultValues = [];

      for ($i = 0; $i < count($keys); $i++) {
          $resultValues[trim($keys[$i], "\"")] = isset( $values[$i] ) ? trim($values[$i], "\"") : '';
      }

      return $resultValues;
    }

    /**
     * Ask DataLink for a subscription's current status at CCBill.
     *
     * Unlike ccbillSubscriptionIsActive(), this distinguishes "CCBill says it is
     * inactive" from "we could not get an answer", which matters when we are
     * verifying whether an ambiguous cancellation actually landed.
     *
     * @return string 'active' | 'inactive' | 'unknown'
     */
    public function getCCBillSubscriptionStatus ( $subscription ) {

        return $this->getCCBillSubscriptionStatusById( $subscription->get_meta( '_ccbill_subscription_id' ) );
    }

    /**
     * Same as getCCBillSubscriptionStatus(), for a CCBill subscription ID that
     * is not (yet) stored on a WooCommerce subscription.
     *
     * @param bool $cancelledIsInactive when false, a subscription whose billing
     *                                  is cancelled but whose paid-through period
     *                                  is still running counts as active
     * @return string 'active' | 'inactive' | 'unknown'
     */
    public function getCCBillSubscriptionStatusById ( $ccbillSubscriptionId, $cancelledIsInactive = true ) {

        if ( empty( $ccbillSubscriptionId ) || ! $this->hasDatalinkCredentials() ) {
            return 'unknown';
        }

        $url = $this->getCCBillDatalinkUrl( 'viewSubscriptionStatus', $ccbillSubscriptionId );

        $this->logMessage( 'getCCBillSubscriptionStatus | issuing request: ' . $this->getRedactedDatalinkUrl( $url ) );

        $response = wp_remote_get( $url, array( 'timeout' => 30 ) );

        if ( is_wp_error( $response ) ) {
            $this->logMessage( 'getCCBillSubscriptionStatus | request failed: ' . $response->get_error_message() );
            return 'unknown';
        }

        $body         = wp_remote_retrieve_body( $response );
        $resultValues = $this->parseCCBillDataLinkResult( $body );

        $this->logMessage( 'getCCBillSubscriptionStatus | response: ' . json_encode( $resultValues ) );

        if ( ! isset( $resultValues['subscriptionStatus'] ) || $resultValues['subscriptionStatus'] === '' ) {
            return 'unknown';
        }

        // subscriptionStatus reflects ACCESS, not billing: a cancelled
        // subscription keeps status 1 until its paid-through date passes (the
        // same semantics as "Active=Y" in the CCBill admin).  A set cancelDate
        // means rebilling is already cancelled, which is what callers here are
        // asking about.  (Live-observed 2026-10-15: webAdmin cancel returned
        // subscriptionStatus 1 with cancelDate populated.)
        $cancelDate = isset( $resultValues['cancelDate'] ) ? $resultValues['cancelDate'] : '';
        if ( $cancelledIsInactive && ltrim( $cancelDate, '0' ) !== '' ) {
            return 'inactive';
        }

        return ( $resultValues['subscriptionStatus'] == '1' || $resultValues['subscriptionStatus'] == '2' )
            ? 'active'
            : 'inactive';
    }

    /**
     * Suspend a subscription at CCBill.
     *
     * CCBill has no pause primitive, so a suspend is implemented as a cancellation
     * at CCBill plus a record of the cancelled subscription ID.  Resuming later
     * calls chargeByPreviousTransactionId against that stored ID, which creates a
     * new CCBill subscription linked to the old one in CCBill's admin.
     *
     * @return bool true when CCBill was successfully told to stop billing
     */
    public function suspendCCBillSubscription ( $subscription ) {

        // Idempotency: if the suspend marker is already present this subscription is
        // suspended (or a suspend is mid-flight); do not cancel at CCBill again or
        // risk a failed redundant cancel wiping the resume marker.
        if ( $subscription->get_meta( '_ccbill_prev_subscription_id' ) ) {
            $this->logMessage( 'suspendCCBillSubscription | subscription ' . $subscription->get_id() . ' is already suspended.  Exiting.' );
            return true;
        }

        $ccbillSubscriptionId = $subscription->get_meta( '_ccbill_subscription_id' );

        if ( empty( $ccbillSubscriptionId ) ) {
            $this->logMessage( 'suspendCCBillSubscription | subscription ' . $subscription->get_id() . ' has no CCBill subscription ID.  Nothing to suspend.' );
            return false;
        }

        if ( ! $this->hasDatalinkCredentials() ) {
            $this->logMessage( 'suspendCCBillSubscription | DataLink credentials are not configured.  Suspension is local only; CCBill will continue to bill.' );
            $subscription->add_order_note( __( 'Suspended in WooCommerce only. DataLink credentials are not configured, so CCBill was not told to stop billing and will continue to charge this subscription.', 'woocommerce-payment-gateway-ccbill' ) );
            return false;
        }

        // Record which CCBill subscription we are suspending before we cancel it, so
        // resume can charge against it and so our own cancellation IPN is recognised.
        $subscription->update_meta_data( '_ccbill_prev_subscription_id', $ccbillSubscriptionId );
        $subscription->save();

        $this->logMessage( 'suspendCCBillSubscription | cancelling CCBill subscription ' . $ccbillSubscriptionId . ' to suspend WC subscription ' . $subscription->get_id() );

        $cancelled = $this->triggerCCBillCancellation( $subscription );

        if ( ! $cancelled ) {
            // The cancel request failed at our end, but it may still have reached
            // CCBill (a timeout after the request was received, for example).  We
            // know the subscription ID, so DataLink can answer definitively.
            $remoteStatus = $this->getCCBillSubscriptionStatus( $subscription );

            if ( $remoteStatus === 'inactive' ) {
                $this->logMessage( 'suspendCCBillSubscription | cancel request errored but DataLink confirms subscription ' . $ccbillSubscriptionId . ' is inactive at CCBill.  Treating suspend as successful.' );
                $cancelled = true;
            } else {
                $this->logMessage( 'suspendCCBillSubscription | cancel request errored and DataLink reports status "' . $remoteStatus . '" for ' . $ccbillSubscriptionId . '.' );
            }
        }

        if ( ! $cancelled ) {
            $this->logMessage( 'suspendCCBillSubscription | CCBill cancellation failed for subscription ' . $subscription->get_id() . '.  Clearing suspend markers.' );
            $subscription->delete_meta_data( '_ccbill_prev_subscription_id' );
            $subscription->save();
            $subscription->add_order_note( __( 'Suspended in WooCommerce, but CCBill did not accept the cancellation request. CCBill may continue to bill this subscription.', 'woocommerce-payment-gateway-ccbill' ) );
            return false;
        }

        $subscription->add_order_note( sprintf(
            /* translators: %s: CCBill subscription ID */
            __( 'Suspended. CCBill subscription %s cancelled; billing will resume under a new linked CCBill subscription if this subscription is reactivated.', 'woocommerce-payment-gateway-ccbill' ),
            $ccbillSubscriptionId
        ) );

        return true;
    }

    /**
     * Resume a subscription previously suspended by suspendCCBillSubscription().
     *
     * Calls chargeByPreviousTransactionId against the stored (cancelled) CCBill
     * subscription ID, which bills the customer immediately and creates a new
     * CCBill subscription for the ongoing schedule.
     *
     * @return bool true when a new CCBill subscription was created
     */
    public function resumeCCBillSubscription ( $subscription ) {

        $previousSubscriptionId = $subscription->get_meta( '_ccbill_prev_subscription_id' );

        if ( empty( $previousSubscriptionId ) ) {
            // Not suspended by us — nothing to reactivate at CCBill.
            return false;
        }

        // A previous reactivation attempt timed out, so CCBill may have created a
        // subscription and charged the customer without us learning its ID.  Refuse
        // to charge again until a human has checked; retrying blind double-charges.
        if ( $subscription->get_meta( '_ccbill_resume_ambiguous' ) ) {
            $this->logMessage( 'resumeCCBillSubscription | previous attempt was ambiguous (timeout).  Refusing to retry automatically for subscription ' . $subscription->get_id() );
            $this->recordResumeFailure( $subscription, __( 'A previous reactivation attempt timed out, so CCBill may already have created a new subscription and charged the customer. Check the CCBill admin transaction list for a subscription created around the time of that attempt. If one exists: put its ID in the _ccbill_subscription_id custom field, delete the _ccbill_prev_subscription_id, _ccbill_resume_error and _ccbill_resume_ambiguous fields, then set the subscription to Active. If none exists: delete the _ccbill_resume_ambiguous field and reactivate again.', 'woocommerce-payment-gateway-ccbill' ) );
            return false;
        }

        if ( ! $this->hasDatalinkCredentials() ) {
            $this->recordResumeFailure( $subscription, __( 'DataLink credentials are not configured.', 'woocommerce-payment-gateway-ccbill' ) );
            return false;
        }

        $intervalInDays = $this->getSubscriptionIntervalInDays( $subscription );
        $amount         = number_format( (float) $subscription->get_total(), 2, '.', '' );
        $currencyCode   = $this->get_ccbill_currency_code( $subscription->get_currency() );
        $newSubacc      = ! empty( $this->sub_account_no_recurring ) ? $this->sub_account_no_recurring : $this->sub_account_no;

        $url = $this->getCCBillBillingApiUrl( 'chargeByPreviousTransactionId', array(
            'subscriptionId'       => $previousSubscriptionId,
            'clientAccnum'         => $this->account_no,
            'newClientAccnum'      => $this->account_no,
            'newClientSubacc'      => $newSubacc,
            'sharedAuthentication' => 1,
            'initialPrice'         => $amount,
            'initialPeriod'        => $intervalInDays,
            'recurringPrice'       => $amount,
            'recurringPeriod'      => $intervalInDays,
            'rebills'              => 99,
            'currencyCode'         => $currencyCode,
        ) );

        $this->logMessage( 'resumeCCBillSubscription | issuing request: ' . $this->getRedactedDatalinkUrl( $url ) );

        // This call can legitimately take up to 60s; keep PHP from killing the
        // admin request mid-flight (the charge would land but the page would 500).
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 120 );
        }

        $response = wp_remote_get( $url, array( 'timeout' => 60 ) );

        if ( is_wp_error( $response ) ) {

            $errorMessage = $response->get_error_message();
            $this->logMessage( 'resumeCCBillSubscription | request failed: ' . $errorMessage );

            // A timeout is ambiguous: the request may have reached CCBill and created
            // a subscription whose ID we never received.  Flag it so the next resume
            // attempt is blocked until a human reconciles against the CCBill admin.
            // Connection/DNS failures are unambiguous - the request never got there.
            if ( stripos( $errorMessage, 'timed out' ) !== false || stripos( $errorMessage, 'timeout' ) !== false ) {
                $subscription->update_meta_data( '_ccbill_resume_ambiguous', gmdate( 'Y-m-d H:i:s' ) . ' UTC' );
                $subscription->save();
                $this->recordResumeFailure( $subscription, sprintf(
                    /* translators: %s: network error message */
                    __( '%s. IMPORTANT: CCBill may still have created a new subscription and charged the customer. Check the CCBill admin transaction list before reactivating again - automatic retry is now blocked for this subscription until the _ccbill_resume_ambiguous custom field is removed.', 'woocommerce-payment-gateway-ccbill' ),
                    $errorMessage
                ) );
            } else {
                $this->recordResumeFailure( $subscription, $errorMessage );
            }

            return false;
        }

        $body   = wp_remote_retrieve_body( $response );
        $result = $this->parseCCBillBillingApiResult( $body );

        $this->logMessage( 'resumeCCBillSubscription | response: ' . $body . '; parsed: ' . json_encode( $result ) );

        if ( ! $result['approved'] || empty( $result['subscriptionId'] ) ) {
            $reason = ! empty( $result['declineText'] ) ? $result['declineText']
                    : ( ! empty( $result['declineCode'] ) ? 'decline code ' . $result['declineCode'] : 'CCBill response: ' . $result['raw'] );
            $this->recordResumeFailure( $subscription, $reason );
            return false;
        }

        // Point the subscription at the new CCBill subscription and clear suspend state.
        $subscription->update_meta_data( '_ccbill_subscription_id', $result['subscriptionId'] );
        $subscription->delete_meta_data( '_ccbill_prev_subscription_id' );
        $subscription->delete_meta_data( '_ccbill_resume_error' );
        $subscription->delete_meta_data( '_ccbill_resume_ambiguous' );
        $subscription->save();

        $subscription->add_order_note( sprintf(
            /* translators: 1: new CCBill subscription ID, 2: previous CCBill subscription ID */
            __( 'Reactivated. New CCBill subscription %1$s created from previous subscription %2$s; the customer has been charged for the current billing period.', 'woocommerce-payment-gateway-ccbill' ),
            $result['subscriptionId'],
            $previousSubscriptionId
        ) );

        $this->logMessage( 'resumeCCBillSubscription | subscription ' . $subscription->get_id() . ' reactivated as CCBill subscription ' . $result['subscriptionId'] );

        return true;
    }

    /**
     * Roll a failed reactivation back to on-hold and leave a trail for the admin.
     */
    private function recordResumeFailure ( $subscription, $reason ) {

        $this->logMessage( 'resumeCCBillSubscription | reactivation failed for subscription ' . $subscription->get_id() . ': ' . $reason );

        $subscription->update_meta_data( '_ccbill_resume_error', $reason );
        $subscription->save();

        $subscription->add_order_note( sprintf(
            /* translators: %s: failure reason returned by CCBill */
            __( 'Reactivation failed: %s. The subscription has been returned to On hold and CCBill is not billing it.', 'woocommerce-payment-gateway-ccbill' ),
            $reason
        ) );

        // Put the subscription back on hold without re-entering our own handler.
        if ( $subscription->get_status() !== 'on-hold' ) {
            $this->suppress_status_handler = true;
            try {
                $subscription->update_status( 'on-hold', __( 'CCBill reactivation failed.', 'woocommerce-payment-gateway-ccbill' ) );
            } catch ( Exception $ex ) {
                $this->logMessage( 'resumeCCBillSubscription | could not revert subscription to on-hold: ' . $ex->getMessage() );
            } finally {
                $this->suppress_status_handler = false;
            }
        }
    }

    /**
     * Refund the most recent transaction on a CCBill subscription via DataLink
     * (refundTransaction takes a subscriptionId, not a transactionId; with no
     * amount it refunds the latest transaction in full and cancels/expires the
     * subscription).  Used when a rebill arrives for a subscription we believe
     * we suspended.
     *
     * @return bool
     */
    public function refundCCBillTransaction ( $ccbillSubscriptionId ) {

        if ( ! $this->hasDatalinkCredentials() ) {
            $this->logMessage( 'refundCCBillTransaction | DataLink credentials are not configured.  Cannot refund the latest transaction on ' . $ccbillSubscriptionId );
            return false;
        }

        $url = $this->getCCBillDatalinkUrl( 'refundTransaction', $ccbillSubscriptionId );

        $this->logMessage( 'refundCCBillTransaction | issuing request: ' . $this->getRedactedDatalinkUrl( $url ) );

        $response = wp_remote_get( $url, array( 'timeout' => 30 ) );

        if ( is_wp_error( $response ) ) {
            $this->logMessage( 'refundCCBillTransaction | request failed: ' . $response->get_error_message() );
            return false;
        }

        $body = wp_remote_retrieve_body( $response );
        $this->logMessage( 'refundCCBillTransaction | response: ' . $body );

        $resultValues = $this->parseCCBillDataLinkResult( $body );

        return isset( $resultValues['results'] ) && $resultValues['results'] === '1';
    }

    /**
     * Admin Panel Options
     * - Options for bits like 'title' and availability on a country-by-country basis
     *
     * @since 1.0.0
     */
    public function admin_options() {

      ?>
      <h3><?php esc_html_e( 'CCBill Official', 'woocommerce-payment-gateway-ccbill' ); ?></h3>
      <p><?php esc_html_e( 'The CCBill Official plugin allows your customers to check out using CCBill.  The CCBill Official plugin offers two methods of integration: Flex Forms and Advanced.', 'woocommerce-payment-gateway-ccbill' ); ?></p>
      <p><strong>FlexForms</strong> <?php esc_html_e( 'integration is the simplest to set up.  When selected, your customers are taken to a CCBill-hosted form during checkout and returned to your website once payment is complete.  FlexForms can support subscriptions using WooSubscriptions if a Datalink username and password are provided.', 'woocommerce-payment-gateway-ccbill' ); ?></p>
      <p><strong>Advanced</strong> <?php esc_html_e( 'integration provides a more streamlined checkout experience and supports subscriptions using WooSubscriptions by default.  CCBill is integrated invisibly, and your customers never leave your website.  Advanced is the preferred method for subscriptions.', 'woocommerce-payment-gateway-ccbill' ); ?></p>
      <p><strong>Note:</strong> <?php esc_html_e( 'While both Flex Forms and Advanced methods support subscriptions (using WooSubscriptions), switching from one integration method to the other can cause problems if subscriptions are already active.  Please contact CCBill support if this is necessary.', 'woocommerce-payment-gateway-ccbill' ); ?></p>

      <?php if ( $this->is_valid_for_use() ) : ?>

        <table class="form-table">
            <?php
              // Generate the HTML For the settings form.
              $this->generate_settings_html();
            ?>
            
            <script type="text/javascript">
              const ccbillFieldPrefix = 'woocommerce_wc_gateway_ccbill_';
              
              function getCcbillInputElement(elementId) {
                return document.getElementById(ccbillFieldPrefix + elementId);
              }
              
              const isFlexFormCheckbox = getCcbillInputElement('is_flexform');
              var isFlexForm = isFlexFormCheckbox.checked;
              
              const integrationMethodSelect = getCcbillInputElement('integration_method');
              const clientAccountNumberFormsTextField = getCcbillInputElement('account_no');
              const clientAccountNumberAdvancedTextField = getCcbillInputElement('account_no_advanced');
              const clientSubAccountNumberFormsTextField = getCcbillInputElement('sub_account_no');
              const clientSubAccountNumberFormsRecurringTextField = getCcbillInputElement('sub_account_no_recurring');
              const clientSubAccountNumberForTokenGenerationTextField = getCcbillInputElement('sub_account_token_generation');
              const clientSubAccountNumberForNonRecurringTextField = getCcbillInputElement('sub_account_charge_nonrecurring');
              const clientSubAccountNumberForRecurringTextField = getCcbillInputElement('sub_account_charge_recurring');
              const frontendUsernameTextField = getCcbillInputElement('frontend_username');
              const frontendPasswordTextField = getCcbillInputElement('frontend_password');
              const backendUsernameTextField = getCcbillInputElement('backend_username');
              const backendPasswordTextField = getCcbillInputElement('backend_password');
              const formNameTextField = getCcbillInputElement('form_name');
              const datalinkUsernameTextField = getCcbillInputElement( 'datalink_username' );
              const datalinkPasswordTextField = getCcbillInputElement( 'datalink_password' );
              const saltTextField = getCcbillInputElement('salt');
              const enforceIpnTokenCheckbox = getCcbillInputElement('enforce_ipn_token');
              
              const advancedMethodFields = [
                clientAccountNumberAdvancedTextField,
                clientSubAccountNumberForTokenGenerationTextField,
                clientSubAccountNumberForNonRecurringTextField,
                clientSubAccountNumberForRecurringTextField,
                frontendUsernameTextField,
                frontendPasswordTextField,
                backendUsernameTextField,
                backendPasswordTextField
              ];
              
              const formsMethodFields = [
                clientAccountNumberFormsTextField,
                isFlexFormCheckbox,
                formNameTextField,
                clientSubAccountNumberFormsTextField,
                clientSubAccountNumberFormsRecurringTextField,
                datalinkUsernameTextField,
                datalinkPasswordTextField,
                saltTextField,
                enforceIpnTokenCheckbox
              ];
              
              function setFieldRowVisibility(inputElement, isVisible) {
                
                if (isVisible) {
                  inputElement.closest('tr').style.display = '';
                }
                else {
                  inputElement.closest('tr').style.display = 'none';
                }                
              }
              
              function setFieldRowsVisibility(inputElements, isVisible) {
                
                inputElements.forEach(function(inputElement, index) {
                  setFieldRowVisibility(inputElement, isVisible);
                });
              }
              
              function updateCcbillFormVisibility(selectedValue)
              {
                if (selectedValue == "forms") {
                  setFieldRowsVisibility(advancedMethodFields, false);
                  setFieldRowsVisibility(formsMethodFields, true);
                  
                  if (isFlexFormCheckbox.checked) {
                    integrationMethodSelect.options[0].textContent = "Flex Forms";
                    setFieldRowVisibility(isFlexFormCheckbox, false);
                    formNameTextField.labels[0].innerHTML = 'FlexForm ID <span class="woocommerce-help-tip" data-tip="The ID of the CCBill FlexForm used to collect payment" aria-label="The ID of the CCBill FlexForm used to collect payment"></span>';
                    // var formNameLabel = document.querySelector("label[for='" + ccbillFieldPrefix + "form_name']");
                    // formNameLabel.innerHTML('FlexForm ID <span class="woocommerce-help-tip" data-tip="The ID of the CCBill FlexForm used to collect payment"></span>');
                  }
                  else {
                    integrationMethodSelect.options[0].textContent = "Forms";
                  }
                }
                else {
                  setFieldRowsVisibility(advancedMethodFields, true);
                  setFieldRowsVisibility(formsMethodFields, false);
                }
                
                // Update the integration method dropdown to FlexForms unless the isFlexForm box is not checked
                if (isFlexFormCheckbox.checked) {
                    integrationMethodSelect.options[0].textContent = "Flex Forms";
                }
                
                var consoleMessage = (selectedValue == "forms" ? (isFlexFormCheckbox.checked ? "Flex" : "Classic") + " Forms" : "Advanced") + " integration selected.";
                
                console.log(consoleMessage);
              }
              
              integrationMethodSelect.addEventListener('change', (event) => {
                const selectedValue = event.target.value;
                updateCcbillFormVisibility(selectedValue);
                console.log('Selected value:', selectedValue);
                // Perform other actions with the selected value
              });
              
              updateCcbillFormVisibility(integrationMethodSelect.value);
              
            </script>

            <?php if ($this->is_flexform == true) : ?>
            <script type="text/javascript">
            /*
                isFlexForm = true;
                isFlexFormCheckbox.closest('tr').style.display = 'none';
                // .parentElement.parentElement.parentElement.parentElement.style.display = 'none';
                // var formNameLabel = jQuery("label[for='" + ccbillFieldPrefix + "form_name']");
                var formNameLabel = document.querySelector("label[for='" + ccbillFieldPrefix + "form_name']");
                // formNameLabel.html('FlexForm ID <span class="woocommerce-help-tip" data-tip="The ID of the CCBill FlexForm used to collect payment"></span>');
                formNameLabel.innerHTML = 'FlexForm ID <span class="woocommerce-help-tip" data-tip="The ID of the CCBill FlexForm used to collect payment"></span>';
                */
            </script>
            <?php endif; ?>

        </table><!--/.form-table-->

      <?php else : ?>
        <div class="inline error"><p><strong><?php esc_html_e( 'Gateway Disabled', 'woocommerce-payment-gateway-ccbill' ); ?></strong>: <?php esc_html_e( 'CCBill does not support your store currency.  CCBill supports the following currencies: ' . array_keys($this->ccbill_currency_codes), 'woocommerce-payment-gateway-ccbill' ); ?></p></div>
      <?php
        endif;
    }
        
    public function get_year_options() {
      
      $currentYear = date("Y");
      
      $output = "";
      
      for ($i = 0; $i < 15; $i++) {
        $yearValue = $currentYear + $i;
        $output .= "<option value=\"$yearValue\">$yearValue</option>\r\n";
      }
      
      return $output;
    }
    
    function get_user_ip()
    {
        // Get real visitor IP behind CloudFlare network
        if (isset($_SERVER["HTTP_CF_CONNECTING_IP"])) {
                  $_SERVER['REMOTE_ADDR'] = $_SERVER["HTTP_CF_CONNECTING_IP"];
                  $_SERVER['HTTP_CLIENT_IP'] = $_SERVER["HTTP_CF_CONNECTING_IP"];
        }
        $client  = @$_SERVER['HTTP_CLIENT_IP'];
        $forward = @$_SERVER['HTTP_X_FORWARDED_FOR'];
        $remote  = $_SERVER['REMOTE_ADDR'];
    
        if(filter_var($client, FILTER_VALIDATE_IP))
        {
            $ip = $client;
        }
        elseif(filter_var($forward, FILTER_VALIDATE_IP))
        {
            $ip = $forward;
        }
        else
        {
            $ip = $remote;
        }
    
        return $ip;
    }
    
    public function get_store_ccbill_currency_code() { 
      
      // Get the store currency
      $wooCurrency = get_woocommerce_currency();
      
      return $this->get_ccbill_currency_code($wooCurrency);
    }
    
    public function get_ccbill_currency_code($wooCurrency) {
      
      // Return the CCBill currency code for the store currency, if it exists
      if (array_key_exists($wooCurrency, $this->ccbill_currency_codes)) {
        return $this->ccbill_currency_codes[$wooCurrency];
      }
      return null;
    }
    
    public function get_recurring_cart_items() {
        $recurring_items = array();
        
        if ( ! WC()->cart ) {
            return $recurring_items; // Return empty array if cart is not initialized
        }
        
        foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
            $product = $cart_item['data'];
        
            // Check if the product is a subscription product type
            if ( $product->is_type( 'subscription' ) || $product->is_type( 'variable-subscription' ) ) {
                $recurring_items[ $cart_item_key ] = $cart_item;
            }
        }
        
        return $recurring_items;
    }
    
    public function get_cart_recurring_item_count() {
      
        if ( ! $this->cart_contains_recurring_items() )
            return 0;
      
        // Get the cart
        $cart = WC()->cart;
        
        if ( !isset( $cart) )
            return 0;
        
        $recurringItems = $this->get_recurring_cart_items();
        
        return count($recurringItems);        
    }
    
    public function cart_contains_recurring_items() {

        // Return false if the WooSubscriptions plugin is not active.
        // Note: class_exists, not is_plugin_active - the latter is an admin-only
        // function that is not defined on frontend requests (this method runs on
        // the checkout page via payment_fields), and it also breaks if the plugin
        // directory is renamed.
        if ( ! class_exists( 'WC_Subscriptions_Cart' ) )
            return false;

        return WC_Subscriptions_Cart::cart_contains_subscription();
    }
    
    public function get_order_subscription_initial_period_days( $orderId )
    {
        // Without WooSubscriptions there are no subscriptions on any order
        if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) )
            return 0;

        $subscriptions = wcs_get_subscriptions_for_order( $orderId );
        
        // If there is no subscription, return zero
        if ( count( array_values( $subscriptions ) ) == 0 )
            return 0;
            
        $subscription = array_values( $subscriptions )[0];        
        $trialEndDate = $subscription->get_date( 'next_payment' );
        $trialPeriodInDays = $this->get_days_from_present($trialEndDate);
                        
        return $trialPeriodInDays;
    }
    
    public function get_days_from_present ( $date ) {

        $currentDate = date_create( date("Y-m-d") );
        $targetDate = date_create( $date );

        $diff = date_diff( $currentDate, $targetDate, true );

        // ->days is the TOTAL day count of the interval.  format("%d") is only
        // the leftover-days component after whole months are extracted, so it
        // undercounts any span of a month or more (e.g. Jan 15 -> Feb 15 is
        // "1 month 0 days": %d gives 0, ->days gives 31).
        return $diff->days;
    }
    
    public function payment_scripts() {
      
        // Token script are only used on cart and checkout pages
        if( ! is_cart() && ! is_checkout() && ! isset( $_GET[ 'pay_for_order' ] ) ) { 
          return;
        }
        
        // If our payment gateway is disabled or required fields are not yet, exit now
        if ( 'no' === $this->enabled  ||
              empty( $this->frontend_username ) ||
              empty( $this->frontend_password ) ||
              ! is_ssl()) {
          return;
        }
        
        wp_enqueue_script( 'ccbill_advanced_widget_js', 'https://js.ccbill.com/v1.9.0/ccbill-advanced-widget.js' );
      
    }
    
    /**
     * Output payment form: CCBill Advanced Widget
     * Note: without this function, the module displays the payment method description
     */
    public function payment_fields() {
      
        $recurringItemCount = 0;
      
        if ($this->cart_contains_recurring_items()) {
          
            // Fill in recurring data
            $recurringItemCount = $this->get_cart_recurring_item_count();
            // $cart = WC()->cart->get_cart();
          
            if(WC_Subscriptions_Cart::cart_contains_subscription()) {
                // echo('<br/>this cart contains a subscription');
            }
        }
      
        // If the advanced method is not used, echo the description and exit
        if ( !$this->advanced_integration ) {
          echo wpautop( wp_kses_post( $this->description) );
          
          // echo wpautop( wp_kses_post( 'The cart contains ' . $recurringItemCount . ' recurring items.' ) );
          
          // echo json_encode($cart);
          
          return;
        }          
       
        // Get the OAuth token for the front end
        $authToken = $this->get_oauth_token_frontend();
        $authTokenUsername = esc_js( $this->frontend_username );
        $authTokenPassword = esc_js( $this->frontend_password );
        $currencyCode = $this->get_store_ccbill_currency_code();
        $userIpAddress = $this->get_user_ip();        
      
        ?>
        <script>
            window.ccbillDebug = <?php echo ($this->debug == true ? "true" : "false"); ?>;
        
            function ccbillDebugLog(message) {
                if (window.ccbillDebug == true)
                    console.log(message);
            }
        </script>
        
        <style>
          label {
            /* display:block; */
          }
        </style>
        <div id="ccbill-payment-form"></div>
        <input type="hidden" name="ccbill_token" id="ccbill_token" data-ccbill="ccbill_token" />
        <input type="hidden" name="email" id="email" data-ccbill="email" />
        <input type="hidden" name="firstName" id="firstName" data-ccbill="firstName" />
        <input type="hidden" name="lastName" id="lastName" data-ccbill="lastName" />
        <input type="hidden" name="address1" id="address1" data-ccbill="address1" />
        <input type="hidden" name="address2" id="address2" data-ccbill="address2" />
        <input type="hidden" name="city" id="city" data-ccbill="city" />
        <input type="hidden" name="country" id="country" data-ccbill="country" />
        <input type="hidden" name="state" id="state" data-ccbill="state" />
        <input type="hidden" name="postalCode" id="postalCode" data-ccbill="postalCode" />
        <input type="hidden" name="phoneNumber" id="phoneNumber" data-ccbill="phoneNumber" />
        <input type="hidden" name="ipAddress" id="ipAddress" data-ccbill="ipAddress" value="<?php echo esc_js( $userIpAddress ); ?>" />
        <input type="hidden" name="currencyCode" id="currencyCode" data-ccbill="currencyCode" value="<?php echo esc_js( $currencyCode ); ?>" />
        
        <label for="nameOnCard">Name on Card</label><br/>
        <input type="text" id="nameOnCard" data-ccbill="nameOnCard" /><br/>
        
        <label for="cardNumber">Card Number</label><br/>
        <input type="text" id="cardNumber" data-ccbill="cardNumber" /><br/>
        
        <label for="expMonth">Expiration</label><br/>
        <select id="expMonth" data-ccbill="expMonth">
          <option value="chooseOne" selected>Select Month</option>
          <option value="01">01 - January</option>
          <option value="02">02 - February</option>
          <option value="03">03 - March</option>
          <option value="04">04 - April</option>
          <option value="05">05 - May</option>
          <option value="06">06 - June</option>
          <option value="07">07 - July</option>
          <option value="08">08 - August</option>
          <option value="09">09 - September</option>
          <option value="10">10 - October</option>
          <option value="11">11 - November</option>
          <option value="12">12 - December</option>
        </select>
        
        <select id="expYear" data-ccbill="expYear">
          <option value="chooseOne" selected>Select Year</option>
          <?php echo $this->get_year_options() ?>
        </select><br/>
        
        <label for="cvv2">CVV</label><br/>
        <input type="text" id="cvv2" data-ccbill="cvv2" />
        
        <style>
            #payment-processing {
                position: fixed;
                top: 50%;
                left: 50%;
                transform: translate(-50%, -50%);
                background-color: white;
                padding: 20px;
                border-radius: 10px;
                z-index: 9999;
                font-size: 20px; 
                margin: 80px; 
                box-shadow: 0 0 10px rgba(0, 0, 0, 0.1); 
                text-align: center; 
                display: none;
            }
            #payment-processing.active {
              display: block;
            }
        </style>
        
        <script>
        
        ccbillDebugLog('script loading...');
        
        var oauthToken = '<?php echo $authToken; ?>';
        
        var applicationId = '<?php echo $authTokenUsername; ?>';
        var clientAccnum = '<?php echo $this->account_no_advanced; ?>';
        var clientSubacc = '<?php echo $this->sub_account_token_generation; ?>';
        var clearPaymentInfo = null;
        var clearCustomerInfo = null;
        var timeToLive = null;
        var numberOfUse = null;
        
        var widget = new ccbill.CCBillAdvancedWidget(applicationId);
        
        var loadingElementCreated = false;
          
        function getPaymentToken() {
                    
          if (window.gettingToken || window.getPaymentTokenDisabled)
              return;
          else
              window.gettingToken = true;
              
          ccbillDebugLog('Disabling checkout button');
          document.getElementById('place_order').classList.add('disabled');
          document.getElementById('place_order').disabled = true;
          ccbillDebugLog('Checkout button disabled');
           
          // Set CCBill form fields from billing fields
          try {
            
            ccbillDebugLog('Setting CCBill form fields...');
            
            var billingFieldPrefix = 'billing_';
            
            var testField = document.getElementById(billingFieldPrefix + 'first_name') ;
            
            // Use a different field prefix if this is blocks checkout
            if (testField == null) {
              ccbillDebugLog("testField is null: ");
              billingFieldPrefix = 'billing-';
              document.getElementById('email').value = document.getElementById('email').value;
            }
            else {
              ccbillDebugLog("testField is not null: ");// JSON.stringify(testField));
              document.getElementById('email').value = document.getElementById('billing_email').value;
            }
            
            // Set field data
            document.getElementById('firstName').value   = document.getElementById(billingFieldPrefix + 'first_name').value;
            document.getElementById('lastName').value    = document.getElementById(billingFieldPrefix + 'last_name').value;
            document.getElementById('address1').value    = document.getElementById(billingFieldPrefix + 'address_1').value;
            document.getElementById('address2').value    = document.getElementById(billingFieldPrefix + 'address_2').value;
            document.getElementById('city').value        = document.getElementById(billingFieldPrefix + 'city').value;
            document.getElementById('country').value     = document.getElementById(billingFieldPrefix + 'country').value;
            document.getElementById('state').value       = document.getElementById(billingFieldPrefix + 'state').value;
            document.getElementById('postalCode').value  = document.getElementById(billingFieldPrefix + 'postcode').value;
            document.getElementById('phoneNumber').value = document.getElementById(billingFieldPrefix + 'phone').value;
            
            ccbillDebugLog('Form fields set.');
            
          }
          catch(ex){
            ccbillDebugLog('An error occurred while setting the form fields: ' + ex);
          }
          
          try {
            ccbillDebugLog('Retrieving a payment token...');
              
              const result = widget.createPaymentToken(oauthToken, clientAccnum, clientSubacc);
              result.then(
                  (data) => {
                      ccbillDebugLog("Payment token received successfully");
                       // Assign the token value to the form field
                       document.getElementById('ccbill_token').value = data.paymentTokenId;
                      return data.json();
                  },
                  (error) => {
                      ccbillDebugLog("An error occurred while retrieving the payment token");
                      document.getElementById('place_order').classList.remove('disabled');
                      document.getElementById('place_order').disabled = false;
                      return error.json();
                  }).then(json => {       
                       // Assign the token value to the form field
                       document.getElementById('ccbill_token').value = json.paymentTokenId; 
                       
                       successCallback(json);
                  }).catch((error) => {
                  console.error("An error occurred while retrieving the payment token (2): [" + error + "]");
                  document.getElementById('place_order').classList.remove('disabled');
                  document.getElementById('place_order').disabled = false;
              });
              ccbillDebugLog(`Payment token generation complete`);
          } catch (error) {
              const errors = [];
              
              error.forEach(function(item) {
                const msg = item.message.split(".");
                errors.push(msg[1]);
              });
              
              console.error(`An error occurred while retrieving the payment token ` + JSON.stringify(errors));
              alert("ERROR: Unable to generate Payment Token: " + JSON.stringify(errors));
          }
          
          document.getElementById('payment-processing').classList.remove('active');
          
          // TODO: remove this after troubleshooting
          window.gettingToken = false;
          return false;
          
        }
        
        var successCallback = function( data ) {
          
          ccbillDebugLog("Success callback.  Data: " + JSON.stringify(data));
          
          window.getPaymentTokenDisabled = true;
          
          ccbillDebugLog("Submitting form for payment");
          
          // Submit the form 
          window.checkoutForm.submit();
        }
        
        // window.formInitialized = false;
        // window.gettingToken = false;
        
        jQuery( function( $ ){
        
          if (!window.formInitialized) {
            window.formInitialized = true;
            ccbillDebugLog('Initializing form...');
            const checkoutForm = $( 'form.woocommerce-checkout' );
            ccbillDebugLog('Checkut Forms count: ' + checkoutForm.length);
            checkoutForm.on( 'checkout_place_order', getPaymentToken );
            
            window.checkoutForm = checkoutForm;
          }
        
        });
        
        ccbillDebugLog("Script loaded.")
        
        </script>
        <div id="payment-processing"><b>PLEASE WAIT</b><br>Processing your payment ...</div>
        <?php 
    } // end payment_fields
    
    public function validate_fields() {
      
      // Some fields are only required for advanced integration and not for forms
      if( $this->integration_method == 'advanced' ) {
        
        // The billing token should be automatically provided for advanced integration,
        // but check it here anyway.
        if( empty( $_POST[ 'ccbill_token' ]  ) ) {
          wc_add_notice( 'Error: Billing token not provided.', 'error' );
          return false;
        }
        if( empty( $_POST[ 'ipAddress' ] ) ) {
          wc_add_notice( 'IP Address was not captured successfully.', 'error' );
          return false;
        }
      }
      
      return true;
     
    }

    /**
     * Initialize Gateway Settings Form Fields
     *
     * @access public
     * @return void
     */
    function init_form_fields() {
      
      $this->form_fields = array(
        'enabled' => array(
          /* translators: Checkbox title to enable or disable the plugin */
          'title'   => __( 'Enable/Disable', 'woocommerce-payment-gateway-ccbill' ),
          'type'    => 'checkbox',
          /* translators: Checkbox label to enable or disable the plugin */
          'label'   => __( 'Enable CCBill', 'woocommerce-payment-gateway-ccbill' ),
          'default' => 'yes'
        ),
        'title' => array(
          /* translators: Plugin title that customers will see when checking out */
          'title'       => __( 'Title', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: Description of the plugin title */
          'description' => __( 'This is the title your customers will see during checkout.' ),
          /* translators: Plugin title default value */
          'default'     => __( 'CCBill', 'woocommerce-payment-gateway-ccbill' ),
          'desc_tip'    => true,
        ),
        'description' => array(
          /* translators: Plugin description that customers will see when checking out */
          'title'       => __( 'Description', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'textarea',
          /* translators: Description of the plugin description */
          'description' => __( 'This is the description your customers will see during checkout.', 'woocommerce-payment-gateway-ccbill' ),
          /* translators: Plugin description default value */
          'default'     => __( 'Pay with your credit card via CCBill.', 'woocommerce-payment-gateway-ccbill' )
        ),
        /*
        'currency_code' => array(
          / * translators: The title for the currency form name field * /
          'title'       => __( 'Currency', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'select',
          / * translators: The description for the currency form name field * /
          'description' => __( 'The currency in which payments will be made.', 'woocommerce-payment-gateway-ccbill' ),
          'options'     => $this->ccbill_currency_codes,
          'desc_tip'    => true
        ),
        */
        'integration_method' => array(
          /* translators: The title for the integration method form name field */
          'title'       => __( 'Integration Method', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'select',
          /* translators: The description for the integration method form name field */
          'description' => __( 'Select Forms integration for the simplest approach, or Advanced integration for additional subscript management features.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => 'forms',
          'options'     => array( 'forms' => 'Forms',
                                  'advanced' => 'Advanced'),
          'desc_tip'    => true
        ),
        'account_no' => array(
          /* translators: The title for the CCBill client account number field */
          'title'       => __( 'Client Account Number', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client account number field */
          'description' => __( 'Please enter your six-digit CCBill client account number; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXXXX'
        ),
        'sub_account_no' => array(
          /* translators: The title for the CCBill client subaccount number field */
          'title'       => __( 'Client SubAccount Number for Non-Recurring Purchases', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client subaccount number field */
          'description' => __( 'Please enter your four-digit CCBill client sub account number used for non-recurring purchases; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXX'
        ),
        'sub_account_no_recurring' => array(
          /* translators: The title for the CCBill client subaccount number field */
          'title'       => __( 'Client SubAccount Number for Recurring Purchases', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client subaccount number field */
          'description' => __( 'Please enter your four-digit CCBill client sub account number used for recurring purchases; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXX'
        ),
        'account_no_advanced' => array(
          /* translators: The title for the CCBill client account number field */
          'title'       => __( 'Client Account Number', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client account number field */
          'description' => __( 'Please enter your six-digit CCBill client account number; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXXXX'
        ),
        'sub_account_token_generation' => array(
          /* translators: The title for the CCBill client subaccount number field used for payment token generation */
          'title'       => __( 'Client SubAccount Number for Token Generation', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client subaccount number field */
          'description' => __( 'Please enter your four-digit CCBill client sub account number used for token generation; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXX'
        ),
        'sub_account_charge_nonrecurring' => array(
          /* translators: The title for the CCBill client subaccount number field */
          'title'       => __( 'Client SubAccount Number for Non-Recurring Purchases', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client subaccount number field */
          'description' => __( 'Please enter your four-digit CCBill client sub account number used for non-recurring purchases; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXX'
        ),
        'sub_account_charge_recurring' => array(
          /* translators: The title for the CCBill client subaccount number field */
          'title'       => __( 'Client SubAccount Number for Recurring Purchases', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill client subaccount number field */
          'description' => __( 'Please enter your four-digit CCBill client sub account number used for recurring (subscription) purchases; this is needed in order to take payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXX'
        ),
        'frontend_username' => array(
          /* translators: The title for the frontend_username form name field */
          'title'       => __( 'Frontend Username', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the frontend_username form name field */
          'description' => __( 'The front end username used to create charges via CCBill.  This credential must be obtained from CCBill client support.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => ''
        ),
        'frontend_password' => array(
          /* translators: The title for the frontend_password form name field */
          'title'       => __( 'Frontend Password', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the frontend_password form name field */
          'description' => __( 'The front end password used to create charges via CCBill.  This credential must be obtained from CCBill client support.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => ''
        ),
        'backend_username' => array(
          /* translators: The title for the backend_username form name field */
          'title'       => __( 'Backend Username', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the backend_username form name field */
          'description' => __( 'The back end username used to create charges via CCBill.  This credential must be obtained from CCBill client support.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => ''
        ),
        'backend_password' => array(
          /* translators: The title for the backend_password form name field */
          'title'       => __( 'Backend Password', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the backend_password form name field */
          'description' => __( 'The back end password used to create charges via CCBill.  This credential must be obtained from CCBill client support.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => ''
        ),
        'form_name' => array(
          /* translators: The title for the CCBill form name field */
          'title'       => __( 'Form Name', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill form name field */
          'description' => __( 'The name of the CCBill form used to collect payment', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => 'XXXcc'
        ),
        'datalink_username' => array(
          /* translators: The title for the CCBill datalink_username field */
          'title'       => __( 'Datalink Username', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill datalink_username field */
          'description' => __( 'required for using subscriptions with FlexForms', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          // 'desc_tip'    => true,
          'placeholder' => 'XXXXXXXX'
        ),
        'datalink_password' => array(
          /* translators: The title for the CCBill datalink_password field */
          'title'       => __( 'Datalink Password', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the CCBill datalink_password field */
          'description' => __( 'required for using subscriptions with FlexForms', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          /// 'desc_tip'    => true,
          'placeholder' => 'XXXXXXXX'
        ),
        'is_flexform' => array(
          /* translators: The title for the CCBill is_flexform field */
          'title'       => __( 'Flex Form', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'checkbox',
          /* translators: The label for the CCBill is_flexform field */
          'label'       => __( 'Check this box if the form name provided is a CCBill FlexForm', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => 'yes',
          'desc_tip'    => true,
          /* translators: The description for the CCBill is_flexform field */
          'description' => __( 'Check this box if the form name provided is a CCBill FlexForm', 'woocommerce-payment-gateway-ccbill' ),
        ),
        'salt' => array(
          /* translators: The title for the salt form name field */
          'title'       => __( 'Salt', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'text',
          /* translators: The description for the salt form name field */
          'description' => __( 'The salt value is used by CCBill to verify the hash and can be obtained in one of two ways: (1) Contact client support and receive the salt value, OR (2) Create your own salt value (up to 32 alphanumeric characters) and provide it to client support. When a Salt is set, payment notifications must carry a matching security digest (formDigest) or they are rejected; leave it empty only if digests are not configured on the CCBill account.', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => '',
          'desc_tip'    => true,
          'placeholder' => ''
        ),
        // New installs require the token from the start.  A store that already
        // has saved settings keeps it off until it arms itself (see
        // record_ipn_token_seen), because its URLs at CCBill may lack the token.
        'enforce_ipn_token' => array(
          /* translators: The title for the IPN token enforcement field */
          'title'       => __( 'IPN Security Token', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'checkbox',
          /* translators: The label for the IPN token enforcement field */
          'label'       => __( 'Require the secret token on payment notifications', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => is_array( get_option( $this->get_option_key(), null ) ) ? 'no' : 'yes',
          /* translators: %s: the IPN URL including the secret token */
          'description' => sprintf( __( 'Rejects CCBill notifications that do not carry this store\'s secret token. Sale notifications are always verified against the Salt as well; the token additionally authenticates renewal and cancellation notifications. In the CCBill admin, set the Webhook URL (and any Background Post URL) on EACH subaccount to: <code>%s</code> &mdash; a single URL may be used for all events (they are routed by the eventType field CCBill sends). If this box is unticked, it is ticked automatically once a notification carrying the token has arrived from every FlexForms subaccount. Customer return/redirect URLs are not affected by this setting.', 'woocommerce-payment-gateway-ccbill' ), esc_html( $this->get_tokenized_ipn_url() ) ),
        ),
        /*
        'test_mode' => array(
          / * translators: The title for the test_mode field * /
          'title'       => __( 'Test Mode', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'checkbox',
          / * translators: The description for the test_mode  field * /
          'description' => __( 'Enable sandbox/test mode', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => 'no',
          'desc_tip'    => true,
          'placeholder' => ''
        ),
        */
        'markVirtualOrdersCompleteWhenPaid' => array(
          /* translators: The title for the debug log field */
          'title'       => __( 'Virtual Orders', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'checkbox',
          /* translators: The label for the debug log field */
          'label'       => __( 'Mark Virtual Orders Complete When Paid', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => 'yes',
          /* translators: The description for the debug log field */
          'description' => sprintf( __( 'Automatically mark an order as <i>Completed</i> when paid if the order contains only virtual items', 'woocommerce-payment-gateway-ccbill' ), sanitize_file_name( wp_hash( 'ccbill' ) ) ),
        ),
        'debug' => array(
          /* translators: The title for the debug log field */
          'title'       => __( 'Debug Log', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'checkbox',
          /* translators: The label for the debug log field */
          'label'       => __( 'Enable logging', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => 'no',
          /* translators: The description for the debug log field */
          'description' => sprintf( __( 'Log CCBill events, such as IPN requests, inside <code>woocommerce/logs/ccbill-%s.txt</code>', 'woocommerce-payment-gateway-ccbill' ), sanitize_file_name( wp_hash( 'ccbill' ) ) ),
        ),
        /*
        Hidden from the UI 2026-10: the force-IPv4 experiment did not prevent the
        intermittent CCBill timeouts (a 504 "stream timeout" arrived from CCBill's
        own edge with IPv4 forced, so the stall is on their side).  The setting
        still works if 'force_ipv4' is set to 'yes' in the stored gateway options,
        and the field can be restored here if it earns its keep later.
        'force_ipv4' => array(
          / * translators: The title for the force IPv4 field * /
          'title'       => __( 'Force IPv4 for CCBill Requests', 'woocommerce-payment-gateway-ccbill' ),
          'type'        => 'checkbox',
          / * translators: The label for the force IPv4 field * /
          'label'       => __( 'Resolve CCBill API hosts over IPv4 only', 'woocommerce-payment-gateway-ccbill' ),
          'default'     => 'no',
          / * translators: The description for the force IPv4 field * /
          'description' => __( 'Troubleshooting option: if checkout intermittently fails with timeout errors ("0 bytes received") in the debug log, enabling this may help on hosts where IPv6 connections to CCBill hang. Only affects requests to ccbill.com.', 'woocommerce-payment-gateway-ccbill' ),
        )
        */
      );
    }

    /*
        Generate an MD5 hash given the following parameters:
        - formattedInitialPrice: a decimal value with two places 
          representing the initial price (price charged now)
        - initialPeriodInDays: an integer representing the initial period in days 
          (set to 2 for non-recurring and between 2 and 365 for recurring)
        - currencyCode: an integer representing the 3-digit currency code to be used for the transaction
          (ccbill currency codes -- USD=840, EUR=978, GBP=826, CAD=124, AUD=036, JPY=392)
        - Encyrption Key (Salt): a unique encryption key created by the CCBill Merchant Support team
    */
    function get_digest($formattedInitialPrice, $initialPeriodInDays, $formattedRecurringPrice, $recurringPeriodInDays, $numRebills, $currencyCode, $salt) {

        $stringToHash = '';

        if ($formattedRecurringPrice && $formattedRecurringPrice != '0.00')
        {
            $stringToHash = '' . $formattedInitialPrice
                               . $initialPeriodInDays
                               . $formattedRecurringPrice
                               . $recurringPeriodInDays
                               . $numRebills
                               . $currencyCode
                               . $salt;
        }
        else {
            $stringToHash = '' . $formattedInitialPrice
                               . $initialPeriodInDays
                               . $currencyCode
                               . $salt;
        }
        
        return md5($stringToHash);

    }
    
    function get_period_in_days($number, $unit) {
    
      if (!$number || !$unit)
          return 0;
      if ($unit == 'day')
          return $number;
      if ($unit == 'week')
          return $number * 7;
      if ($unit == 'month')
          return $number * 30;
      if ($unit == 'year')
          return $number * 365;
    }

    /**
     * Process the payment and return the result
     *
     * @access public
     * @param int $order_id
     * @return array
     */
    function process_payment( $order_id ) {

        if ($this->advanced_integration)
            return $this->process_payment_advanced_integration( $order_id );
        else
            return $this->process_payment_forms_integration( $order_id );

    }    
    
    function process_payment_forms_integration( $order_id ) {
      
        global $woocommerce;            
        global $wp;
        
        $this->logMessage('process_payment_forms_integration 1');
        
        $orderPay = false;
        
        if ( isset($wp->query_vars['order-pay']) && absint($wp->query_vars['order-pay']) > 0 ) {
          $orderPay = 1;
          $order_id = absint($wp->query_vars['order-pay']); // The order ID
        }
        
        
        $this->logMessage('process_payment_forms_integration 1.1');
  
        //$order = new WC_Order( $order_id );
        $order = wc_get_order( $order_id );
        $orderItems = $order->get_items();
        
        $orderTotal = $order->get_total();
        $initialPeriodInDays = 2;// 4; // Use the default of 2 for non-recurring purchases
        $salt = $this->salt;
        $currencyCode = $this->get_ccbill_currency_code($order->get_currency());
        $recurringItemCount = $this->get_cart_recurring_item_count();
        $recurringTotal = 0;
        $recurringTotalFormatted = "";
        $recurringPeriodInDays = 0;
        $numRebills = 99;
        $wRecurringTotal = null;
        
        $this->logMessage('process_payment_forms_integration 2');
        
        // Forms checkout only supports one subscription at a time
        if ( $recurringItemCount > 0 ) {
          
          $this->logMessage('process_payment_forms_integration 3: cart contains recurring items');
          
            $subscriptions = [];
          
            if (function_exists('wcs_get_subscriptions_for_order')) {
              $subscriptions = wcs_get_subscriptions_for_order( $order_id );
            }
            
            if ( empty( $subscriptions ) )
            {
                $this->logMessage('Error: Subscriptions were indicated but none were found in order ' . $order->id);
                wc_add_notice( __( 'Payment error: the subscription for this order could not be found.', 'woocommerce-payment-gateway-ccbill' ), 'error' );
                return array( 'result' => 'failure' );
            }
            
            $subscription = array_values( $subscriptions )[0];
          
            $trialEndDate = $subscription->get_date( 'next_payment' );
            
            $this->logMessage('process_payment_forms_integration 4');
          
            //$recurringTotal = $subscription->get_total();
            // $orderTotal = WC_Subscriptions_Order::get_total_initial_payment( $order );
            $orderTotal = $order->get_total();
            $recurringTotal = WC_Subscriptions_Order::get_recurring_total( $order );
              
            $trialStartTime = $subscription->get_time( 'start' );
            $trialEndTime = $subscription->get_time( 'trial_end' );
            
            $trialLength = wcs_estimate_periods_between( $trialStartTime, $trialEndTime, $subscription->get_trial_period() );
            
            
            $this->logMessage('process_payment_forms_integration 5');
            
            // $initialUnit = WC_Subscriptions_Order::get_subscription_trial_period( $order );
            $initialUnit = $subscription->get_trial_period();
            // $initialNumber = WC_Subscriptions_Order::get_subscription_trial_length( $order );
            $initialNumber = $trialLength;
            // $recurringUnit = WC_Subscriptions_Order::get_subscription_period( $order );
            $recurringUnit = $subscription->get_billing_period();
            // $recurringNumber = WC_Subscriptions_Order::get_subscription_interval( $order );
            $recurringNumber = $subscription->get_billing_interval();
            
            $initialPeriodInDays = $this->get_order_subscription_initial_period_days($order_id); 
            $recurringPeriodInDays = $this->get_period_in_days($recurringNumber, $recurringUnit);
            
            // If the initial period is zero (ex: no free trial), set the initial period to the recurring period
            if ($initialPeriodInDays == 0) {
                $initialPeriodInDays = $recurringPeriodInDays;
            }
            
            $numRebills = 99;
            
                 
            // $trialPeriodInDays = $this->get_days_from_present($trialEndDate);
            
            $wRecurringTotal = '' . number_format($recurringTotal, 2, '.', '');
            
            $subscriptionValues = '$trialEndDate = ' . $trialEndDate . '; '
                                . '$orderTotal = ' . $orderTotal . '; '
                                . '$recurringTotal = ' . $recurringTotal . '; '
                                . '$trialStartTime = ' . $trialStartTime . '; '
                                . '$trialEndTime = ' . $trialEndTime . '; '
                                . '$trialLength = ' . $trialLength . '; '
                                . '$initialUnit = ' . $initialUnit . '; '
                                . '$initialNumber = ' . $initialNumber . '; '
                                . '$recurringUnit = ' . $recurringUnit . '; '
                                . '$recurringNumber = ' . $recurringNumber . '; '
                                . '$initialPeriodInDays = ' . $initialPeriodInDays . '; '
                                . '$recurringPeriodInDays = ' . $recurringPeriodInDays . '; ';
            
            $this->logMessage('process_payment_forms_integration Subscription Values: ' . $subscriptionValues);
            
        }
        
        $this->logMessage('process_payment_forms_integration : after recurring items');
        
        // A zero total is only valid as a free trial: there must be a recurring
        // component for CCBill to bill after the trial.  CCBill's hosted form
        // still collects card details for a 0.00 initial price.
        // NOTE: process_payment() must always return an array - WooCommerce's
        // Store API bridge fatals on a null return.
        if ( !($orderTotal > 0) && !($recurringTotal > 0) ) {
            wc_add_notice( 'Minimum initial price not met.  Initial Price: ' . $orderTotal, 'error' );
            return array( 'result' => 'failure' );
        }
          
        $wTotal = '' . number_format($orderTotal, 2, '.', '');
        
        $fullTotal = $orderTotal + $recurringTotal;
        $wFullTotal = number_format($fullTotal, 2, '.', '');
  
        // Create the hash
        $myHash = $this->get_digest($wTotal, $initialPeriodInDays, $wRecurringTotal, $recurringPeriodInDays, $numRebills, $currencyCode, $salt);
       
        $ccbill_addr = $this->liveurl . '?';
        
        $fd_email = isset($_REQUEST['billing_email']) ? sanitize_email($_REQUEST['billing_email']) : '';
        
        // If this is classic checkout (vs blocks), get the field values using the classic method
        if ($fd_email != '')
        {
          $fd_customer_fname = isset($_REQUEST['billing_first_name']) ? sanitize_text_field($_REQUEST['billing_first_name']) : '';
          $fd_customer_lname = isset($_REQUEST['billing_last_name']) ? sanitize_text_field($_REQUEST['billing_last_name']) : '';
          $fd_zipcode = isset($_REQUEST['billing_postcode']) ? sanitize_text_field($_REQUEST['billing_postcode']) : '';
          $fd_country = isset($_REQUEST['billing_country']) ? sanitize_text_field($_REQUEST['billing_country']) : '';
          $fd_city = isset($_REQUEST['billing_city']) ? sanitize_text_field($_REQUEST['billing_city']) : '';
          $fd_state = isset($_REQUEST['billing_state']) ? sanitize_text_field($_REQUEST['billing_state']) : '';
          $fd_address1 = isset($_REQUEST['billing_address_1']) ? sanitize_text_field($_REQUEST['billing_address_1']) : '';
        }
        
        // Otherwise, get field values using the blocks method
        if ($fd_email == '')
        {
          $fd_email = $order->get_billing_email();
          
          $fd_customer_fname = $order->get_billing_first_name();
          $fd_customer_lname = $order->get_billing_last_name();
          $fd_address1       = $order->get_billing_address_1();
          $fd_state          = $order->get_billing_state();
          $fd_city           = $order->get_billing_city();
          $fd_zipcode        = $order->get_billing_postcode();
          $fd_country        = $order->get_billing_country();
          
        }
        
        // Default country to US if not set
        if ($fd_country == '')
          $fd_country = 'US';
          
        $subAccountToCharge = $recurringTotal > 0 ? $this->sub_account_no_recurring : $this->sub_account_no;
  
        $ccbill_args  = 'clientSubacc='   .   $subAccountToCharge
                      . '&' . $this->priceVarName . '='      . $wTotal
                      . '&' . $this->periodVarName . '='     . $initialPeriodInDays;
                      
        if ( ! $this->is_flexform) {
            $ccbill_args .= '&formName=' . $this->form_name
                          . '&clientAccnum=' . $this->account_no;
        }
                      
        if ($recurringTotal)
        {
            $ccbill_args .= '&recurringPrice=' . $wRecurringTotal
                          . '&recurringPeriod=' . $recurringPeriodInDays
                          . '&numRebills=' . $numRebills;
                          /*
                          . '&initialUnit=' . $initialUnit
                          . '&initialNumber=' . $initialNumber
                          . '&recurringUnit=' . $recurringUnit
                          . '&recurringNumber=' . $recurringNumber
                          . '&trialExpirationDate=' . $trialExpirationDate;
                          */
        }
  
        $ccbill_args .= '&currencyCode='   . $currencyCode
                      . '&customer_fname=' . $fd_customer_fname
                      . '&customer_lname=' . $fd_customer_lname
                      . '&email='          . $fd_email
                      . '&zipcode='        . $fd_zipcode
                      . '&country='        . $fd_country
                      . '&city='           . $fd_city
                      . '&state='          . $fd_state
                      . '&address1='       . $fd_address1
                      . '&wc_orderid='     . $order_id
                      . '&wc_orderkey='    . rawurlencode( $order->get_order_key() )
                      //. '&referingDestURL='. $this->base_url . '/' . 'finish'
                      . '&orderPay=' . $orderPay
                      . '&formDigest='     . $myHash;

        // CCBill echoes wc_orderkey back on the payment notification.  Mark the
        // order so the notification handler can insist on it: the digest is a
        // hash of price and period only, so without the key a digest captured
        // from one checkout could be replayed against another order of the
        // same price.  Orders placed before this marker existed are exempt.
        $order->update_meta_data( '_ccbill_order_key_bound', 'yes' );
        $order->save();

        return array(
          'result' 	     => 'success',
          'redirect'     => $this->liveurl . '?' . $ccbill_args
        );
        
    }// end process_payment_forms_integration
    
    
    function process_payment_advanced_integration( $order_id ) {
      
        global $woocommerce;
        
        global $wp;
        
        $orderPay = false;
        
        if ( isset($wp->query_vars['order-pay']) && absint($wp->query_vars['order-pay']) > 0 ) {
          $orderPay = 1;
          $order_id = absint($wp->query_vars['order-pay']); // The order ID
        }
        
        $this->logMessage( 'process_payment_advanced_integration POST data: ' . json_encode( $_POST ) );
        
        //$order = new WC_Order( $order_id );
        $order = wc_get_order( $order_id );
        
        $paymentToken = $this->getPostValue('ccbill_token') ?? '';
        
        $this->logMessage( 'process_payment_advanced_integration Payment Token: ' . $paymentToken );
                
        if ( empty( $paymentToken ) ) {
            wc_add_notice( __( 'Payment error: no payment token provided.', 'woocommerce-payment-gateway-ccbill' ), 'error' );
            return array( 'result' => 'failure' );
        }

        $orderTotal = $order->get_total();

        // A zero total is only valid as a free trial.  Mirror the blocks handler:
        // nothing is charged now; the widget's 3DS authorization subscription ID
        // becomes the CCBill subscription, and the payment token is stored on the
        // WC subscription for the first paid renewal.
        if ( !($orderTotal > 0) ) {

            $subscriptions = function_exists( 'wcs_get_subscriptions_for_order' )
                ? wcs_get_subscriptions_for_order( $order_id )
                : array();

            $ccbillAuthSubscriptionId = $this->getPostValue( 'subscriptionid' );

            if ( empty( $subscriptions ) || empty( $ccbillAuthSubscriptionId ) ) {
                $this->logMessage( 'process_payment_advanced_integration | zero-total order ' . $order_id . ' has no subscription or no auth subscription ID.  Failing.' );
                wc_add_notice( __( 'Minimum initial price not met.', 'woocommerce-payment-gateway-ccbill' ), 'error' );
                return array( 'result' => 'failure' );
            }

            $this->logMessage( 'process_payment_advanced_integration | zero-total free trial.  Completing order ' . $order_id . ' with auth subscription ' . $ccbillAuthSubscriptionId );

            foreach ( $subscriptions as $tSubscription ) {
                $tSubscription->update_meta_data( '_ccbill_payment_token', $paymentToken );
                $tSubscription->update_meta_data( '_ccbill_subscription_id', $ccbillAuthSubscriptionId );
                $tSubscription->save();
            }

            $order->payment_complete( $ccbillAuthSubscriptionId );
            $order->update_meta_data( '_ccbill_transaction_id', $ccbillAuthSubscriptionId );
            $order->update_meta_data( '_ccbill_subscription_id', $ccbillAuthSubscriptionId );
            $order->save();

            if ( $this->markVirtualOrdersCompleteWhenPaid && $this->order_contains_only_virtual_products( $order_id ) )
                $order->update_status( 'completed' );

            if ( WC()->cart ) {
                WC()->cart->empty_cart();
            }

            return array(
                'result'   => 'success',
                'redirect' => $this->get_return_url( $order ),
            );
        }

        $wooCurrency = $order->get_currency();
        $ccbillCurrencyCode = $this->get_ccbill_currency_code( $wooCurrency );
        
        $periodInDays = 2;
        $isRecurringCharge = false;
        $subscription = null;
        
        if (function_exists('wcs_get_subscription')) {
          $subscription = wcs_get_subscription( $order_id );
        }
        
        // Save the payment token to each created subscription
        $subscriptions = [];
        
        if (function_exists('wcs_get_subscriptions_for_order')) { 
          $subscriptions = wcs_get_subscriptions_for_order( $order, array( 'order_type' => 'parent' ) );
        }
        
        
                
        $this->logMessage( 'process_payment_advanced_integration | subscriptions for order: ' . json_encode($subscriptions) );
        
        // Save the payment token to each subscription
        foreach ( $subscriptions as $tSubscription ) {
          $this->logMessage( 'process_payment_advanced_integration | adding meta data to subscription ' . $tSubscription->id . ': ' . json_encode($tSubscription) );
            //update_post_meta($tSubscription->id, '_payment_token', $paymentToken);
            $tSubscription->update_meta_data( '_ccbill_payment_token', $paymentToken );
            $tSubscription->save();
        }
        
        if ( $subscription ) {
            $nextPaymentDate = $subscription->get_date( 'next_payment' );
            $periodInDays = $this->get_days_from_present( $nextPaymentDate );
        }
        
        $charge = $this->api_charge( $orderTotal, $periodInDays, $isRecurringCharge, $ccbillCurrencyCode, $paymentToken, $order, $subscription );
        
        
        $this->logMessage( 'api_charge complete.  charge: ' . json_encode($charge) );
        
        if ( is_wp_error( $charge ) || empty( $charge['subscriptionId'] ) ) {

            if ( is_wp_error( $charge ) ) {
                $this->logMessage( 'payment declined.  charge is_wp_error.  code: ' . $charge->get_error_code() . '; message: ' . $charge->get_error_message() );

                // An ambiguous timeout means the charge MAY have gone through - warn
                // the customer off an immediate retry instead of implying a decline.
                if ( $charge->get_error_code() === 'ccbill_ambiguous_timeout' ) {
                    wc_add_notice( __( 'We could not confirm whether your payment was processed. Please do not submit your payment again. Wait a few minutes, then refresh this page - if the problem persists, contact us before retrying.', 'woocommerce-payment-gateway-ccbill' ), 'error' );
                }
                else {
                    wc_add_notice( $this->get_charge_error_notice( $charge ), 'error' );
                }
            }
            else {
                if ( ! empty( $charge['declineText'] ) )
                  wc_add_notice( $charge['declineText'], 'error' );
                else if ( ! empty( $charge['generalMessage'] ) )
                  wc_add_notice( $charge['generalMessage'], 'error' );
                else
                  wc_add_notice( __( 'Payment declined', 'woocommerce-payment-gateway-ccbill' ), 'error' );
                $this->logMessage( 'payment declined.  is_wp_error: ' . is_wp_error( $charge ) . '; subscriptionId: ' . ( isset( $charge['subscriptionId'] ) ? $charge['subscriptionId'] : '' ) );
            }

            return array( 'result' => 'failure' );
        }
        
        // On success, complete order and save token on subscription
        $order->payment_complete( $charge['subscriptionId'] );
        $order->update_meta_data( '_ccbill_transaction_id', $charge['subscriptionId'] );
        $order->update_meta_data( '_ccbill_subscription_id', $charge['subscriptionId'] );
        $order->save();

        if ($this->markVirtualOrdersCompleteWhenPaid && $this->order_contains_only_virtual_products( $order_id ))
          $order->update_status( 'completed' );
        
        //$order->add_order_note( 'CCBill Transaction ID' . $charge['transactionId'], true );
        WC()->cart->empty_cart();
        
        return [
            'result'   => 'success',
            'redirect' => $this->get_return_url( $order ),
        ];
        
    }// end process_payment_advanced_integration
    
    /**
     * Handle a scheduled subscription renewal payment.
     *
     * @param float               $amount amount in order currency
     * @param WC_Order_Subscription $renewal_order   the renewal order object
     */
     // TODO: Test
     public function scheduled_subscription_payment( $amount, $renewal_order ) {
       
       if ( is_numeric( $renewal_order ) ) {
          $this->logMessage( 'scheduled_subscription_payment.  amount: ' . $amount . '; renewal order was specified as numeric: ' . $renewal_order );
           $renewal_order = wc_get_order( $renewal_order );
       }
       if ( ! $renewal_order instanceof WC_Order ) {
           $this->logMessage( 'scheduled_subscription_payment.  amount: ' . $amount . '; renewal order: is not an instance of WC_Order.  Exiting with error.' );
           return;
       }
       
         $this->logMessage( 'scheduled_subscription_payment.  rewnewal_order is apparently an instance of WC_Order even though it won\'t serialize correctly here.  amount: ' . $amount . '; renewal order ID: ' . $renewal_order->get_id() . '; renewal order: ' . json_encode($renewal_order) );
         
         $subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order );
         
         $this->logMessage( 'scheduled_subscription_payment.  subscriptions for renewal order: ' . json_encode($subscriptions) );
         
         $subscription = $subscriptions ? array_shift( $subscriptions ) : null;
         
         $renewalOrderId = $renewal_order->get_id();
         $customerId = $renewal_order->get_customer_id(); // may be 0 for guest
         $renewalOrderTotal = $renewal_order->get_total();
         $subscriptionId = $subscription->get_id();
         $this->logMessage( 'scheduled_subscription_payment.  rewnewal_order ID: ' . $renewalOrderId . '; customer_id: ' . $customerId . '; renewalOrderTotal: ' . $renewalOrderTotal . '; subscriptionId: ' . $subscriptionId );

         // No stored payment token but a CCBill subscription ID: this is a
         // FlexForms subscription.  CCBill bills it on its own schedule and
         // reports the rebill by notification, which pays this renewal order.
         // Leave the order pending rather than failing it.
         if ( ! $subscription->get_meta( '_ccbill_payment_token' ) && $subscription->get_meta( '_ccbill_subscription_id' ) ) {
            $this->logMessage( 'scheduled_subscription_payment.  subscription ' . $subscriptionId . ' is billed by CCBill (FlexForms); waiting for the rebill notification.  Exiting.' );
            return;
         }
         
         // Check to see if there is a charge in progress for this order
         $ccbillCharging = $renewal_order->get_meta( '_ccbill_charging' );
         $ccbillCharged = $renewal_order->get_meta( '_ccbill_charged' );
         $ccbillTransactionId = $renewal_order->get_meta( '_ccbill_transaction_id' );
         
          // If a charge is already in progress, stop here
          if ($ccbillCharging != null && $ccbillCharging > 0) {
            $this->logMessage("A duplicate CCBill charge of " . $renewalOrderTotal . " for order " . $renewalOrderId . " is  in progress.  Exiting.");     
            return;
          }  
          
           // If a charge is already in progress, stop here
           if ($ccbillCharged != null && $ccbillCharged > 0) {
             $this->logMessage("Order " . $renewalOrderId . " has already been charged 1.  Exiting.");     
             return;
           }    
         
          // If a charge is already in complete, stop here
          if ($ccbillTransactionId != null) {
            $this->logMessage("Order " . $renewalOrderId . " has already been charged 2.  Exiting.");
            return;
          }

          // The renewal hook has been seen firing twice back-to-back for the
          // same subscription, and a charge attempt can stay in flight for
          // minutes while it reconciles a timeout.  The flags above only cover
          // the same renewal order, so also refuse while an attempt on this
          // subscription is still running, and for a short cool-down after one
          // finishes (long enough to swallow the duplicate run, short enough
          // not to block a deliberate manual retry).
          $attemptStartedAt  = (int) $subscription->get_meta( '_ccbill_last_renewal_attempt' );
          $attemptFinishedAt = (int) $subscription->get_meta( '_ccbill_last_renewal_attempt_finished' );
          $attemptInFlight   = $attemptStartedAt > 0 && $attemptFinishedAt < $attemptStartedAt && ( time() - $attemptStartedAt ) < 10 * MINUTE_IN_SECONDS;
          $inCoolDown        = $attemptFinishedAt > 0 && ( time() - $attemptFinishedAt ) < MINUTE_IN_SECONDS;

          if ( $attemptInFlight || $inCoolDown ) {
            $reason = $attemptInFlight
                ? sprintf( 'a renewal charge for subscription %d started %ds ago and has not finished', $subscriptionId, time() - $attemptStartedAt )
                : sprintf( 'a renewal charge for subscription %d finished %ds ago', $subscriptionId, time() - $attemptFinishedAt );
            $this->logMessage( 'scheduled_subscription_payment.  ' . $reason . '; skipping this run.' );
            $renewal_order->add_order_note( sprintf(
                /* translators: %s: why the attempt was skipped */
                __( 'CCBill renewal charge skipped: %s. Wait a minute before retrying.', 'woocommerce-payment-gateway-ccbill' ),
                $reason
            ) );
            return;
          }

         try {

            $this->logMessage("Updating renewal order " . $renewalOrderId . " meta to indicate a charge is in progress.");

            // Set the charging flag to indicate we are attempting to charge this subscription
            $renewal_order->update_meta_data( '_ccbill_charging', 1 );
            $renewal_order->update_meta_data( '_ccbill_syncing', 1 );
            $renewal_order->save();

            $subscription->update_meta_data( '_ccbill_last_renewal_attempt', time() );
            $subscription->save();

            $this->logMessage( 'scheduled_subscription_payment.  1 subscription: ' . json_encode($subscription)  );

            $tokenId = $subscription->get_meta( '_ccbill_payment_token' );

            $this->logMessage( 'scheduled_subscription_payment.  tokenId from subscription: ' . $tokenId  );

            if ( empty( $tokenId ) ) {
                $this->logMessage( 'scheduled_subscription_payment.  subscription ' . $subscriptionId . ' has no stored CCBill payment token; a renewal cannot be charged through the Advanced API.' );
                $renewal_order->update_status( 'failed',
                    __( 'CCBill renewal failed: this subscription has no stored CCBill payment token, so it cannot be renewed through the Advanced API. If it was created with FlexForms, CCBill bills it directly and reports the rebill by notification.', 'woocommerce-payment-gateway-ccbill' ) );
                return;
            }

            $paymentToken = $tokenId;
            // Get the CCBill currency code
            $wooCurrency = $renewal_order->get_currency();
            $ccbillCurrencyCode = $this->get_ccbill_currency_code( $wooCurrency );
            
            $nextPaymentDate = $subscription->get_date( 'next_payment' );
            
            $periodInDays = $this->get_days_from_present( $nextPaymentDate );
            
            $this->logMessage( 'charging subscription payment' );
            
            // A subscription payment is a recurring charge
            $isRecurringCharge = true;
            
            $charge = $this->api_charge( $amount, $periodInDays, $isRecurringCharge, $ccbillCurrencyCode, $paymentToken, $renewal_order, $subscription );
            
            $this->logMessage( 'charge: ' . json_encode($charge) );
            
            if ( is_wp_error( $charge ) || empty( $charge['subscriptionId'] ) ) {
                if ( is_wp_error( $charge ) ) {
                    $errorMessage = $charge->get_error_message();
                } else {
                    // Non-error array with no subscriptionId — surface declineText/generalMessage if present
                    $errorMessage = ! empty( $charge['declineText'] ) ? $charge['declineText']
                                  : ( ! empty( $charge['generalMessage'] ) ? $charge['generalMessage']
                                      : __( 'No subscription ID returned from CCBill', 'woocommerce-payment-gateway-ccbill' ) );
                }
                $renewal_order->update_status( 'failed',
                    sprintf( __( 'CCBill renewal failed: %s', 'woocommerce-payment-gateway-ccbill' ), $errorMessage ) );
                $this->logMessage( 'charge error: ' . $errorMessage );
                return;
            }
           
            $renewal_order->payment_complete( $charge['subscriptionId'] );
            $renewal_order->add_order_note( __( 'Automatic subscription renewal payment via CCBill.', 'woocommerce-payment-gateway-ccbill' ) );
            $renewal_order->update_meta_data( '_ccbill_charged', 1 );
            $renewal_order->update_meta_data( '_ccbill_transaction_id', $charge['subscriptionId'] );
            $renewal_order->update_meta_data( '_ccbill_subscription_id', $charge['subscriptionId'] );
            $renewal_order->save();
            
            if ($this->markVirtualOrdersCompleteWhenPaid && $this->order_contains_only_virtual_products( $renewalOrderId ))
             $renewal_order->update_status( 'completed' );             
           
         } catch (Exception $ex) {
           
         } finally {
           // Delete the meta tags when we're done
           $renewal_order->delete_meta_data( '_ccbill_charging', 1 );
           $renewal_order->delete_meta_data( '_ccbill_syncing', 1 );
           $renewal_order->save();

           $subscription->update_meta_data( '_ccbill_last_renewal_attempt_finished', time() );
           $subscription->save();
           
           $this->logMessage("Meta charging information removed from rewnewal order " . $renewalOrderId . ".");  
         }
         
     }
     
     function logMessage ($message) {
       if ( 'yes' == $this->debug && isset($this->log) )
          error_log($message);
     }
     
    /**
     * Call CCBill RESTful Transaction API to charge a token.
     *
     * @return array|WP_Error on success, WP_Error on failure
     */
    /**
     * Look up the previous charge on a payment token.
     * GET /transactions/payment-tokens/{token} returns clientAccnum, clientSubacc
     * and subscriptionId when the token has been successfully charged.
     *
     * @return array|WP_Error ['subscriptionId' => string ('' when no charge found)] or WP_Error when indeterminate
     */
    public function api_lookup_payment_token( $paymentToken, $ccbillCurrencyCode, $authToken ) {

        $url = $this->transaction_url . '/payment-tokens/' . $paymentToken . '?currencyCode=' . rawurlencode( $ccbillCurrencyCode );

        $this->logMessage( 'api_lookup_payment_token | GET ' . $url );

        $response = wp_remote_get( $url, [
            'timeout' => 30,
            'headers' => [
                'Cache-Control' => 'no-cache',
                'Authorization' => 'Bearer ' . $authToken,
                'Accept'        => 'application/vnd.mcn.transaction-service.api.v.1+json',
            ],
        ] );

        if ( is_wp_error( $response ) ) {
            $this->logMessage( 'api_lookup_payment_token | request failed: ' . $response->get_error_message() );
            return $response;
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );

        $this->logMessage( 'api_lookup_payment_token | HTTP ' . $code . '; body: ' . $body );

        // 404 = no charge exists for this token: a definitive negative.
        if ( $code == 404 ) {
            return [ 'subscriptionIds' => [], 'records' => [] ];
        }

        if ( $code != 200 ) {
            return new WP_Error( 'ccbill_lookup_failed', 'Payment token lookup returned HTTP ' . $code );
        }

        $data = json_decode( $body, true );

        if ( ! is_array( $data ) ) {
            return new WP_Error( 'ccbill_lookup_failed', 'Payment token lookup returned an unparseable body' );
        }

        // In production the endpoint returns a JSON ARRAY of charge records, one
        // per successful charge ever made on the token, oldest first:
        //   [{"clientAccnum":947111,"clientSubacc":22,"subscriptionId":"..."}, ...]
        // Declined charges are not listed.  CCBill's spec describes a bare
        // object, so accept that shape too.
        $rawRecords = isset( $data['subscriptionId'] ) ? array( $data ) : $data;

        $subscriptionIds = array();
        $records         = array();

        foreach ( $rawRecords as $record ) {
            if ( is_array( $record ) && ! empty( $record['subscriptionId'] ) ) {
                $subscriptionIds[] = (string) $record['subscriptionId'];
                $records[]         = array(
                    'subscriptionId' => (string) $record['subscriptionId'],
                    'clientSubacc'   => isset( $record['clientSubacc'] ) ? (int) $record['clientSubacc'] : null,
                );
            }
        }

        return [ 'subscriptionIds' => $subscriptionIds, 'records' => $records ];
    }

    /**
     * CCBill subscription IDs appear zero-padded to 19 digits in webhooks
     * ("0126288401000032063") and unpadded in API responses ("126288401000032063").
     * Compare them in one form.
     */
    private function normalize_ccbill_id( $ccbillId ) {
        return ltrim( trim( (string) $ccbillId ), '0' );
    }

    /**
     * Has this CCBill subscription/transaction ID already been recorded on any
     * order?  Used to tell whether the ID returned by a payment-token lookup
     * belongs to an earlier successful charge (renewal tokens are reused) or to
     * the charge we are trying to reconcile.
     *
     * The transaction ID is queried through the 'transaction_id' argument rather
     * than as '_transaction_id' meta: with HPOS it lives in a wc_orders column,
     * so a meta query never matches it.
     */
    public function ccbill_subscription_already_recorded( $ccbillSubscriptionId, $excludeOrderId = 0 ) {

        $normalized = $this->normalize_ccbill_id( $ccbillSubscriptionId );

        if ( '' === $normalized ) {
            return false;
        }

        $variants = array_unique( array(
            (string) $ccbillSubscriptionId,
            $normalized,
            str_pad( $normalized, 19, '0', STR_PAD_LEFT ),
        ) );

        $baseArgs = [
            'limit'  => 1,
            'type'   => 'shop_order',
            'status' => array_keys( wc_get_order_statuses() ),
            'return' => 'ids',
        ];

        if ( $excludeOrderId > 0 ) {
            $baseArgs['exclude'] = array( (int) $excludeOrderId );
        }

        foreach ( $variants as $variant ) {

            $found = wc_get_orders( array_merge( $baseArgs, [ 'transaction_id' => $variant ] ) );

            if ( ! empty( $found ) ) {
                $this->logMessage( 'ccbill_subscription_already_recorded | ' . $ccbillSubscriptionId . ' already recorded on order ' . $found[0] . ' as its transaction ID' );
                return true;
            }

            $found = wc_get_orders( array_merge( $baseArgs, [
                'meta_query' => [
                    'relation' => 'OR',
                    [ 'key' => '_ccbill_transaction_id', 'value' => $variant ],
                    [ 'key' => '_ccbill_subscription_id', 'value' => $variant ],
                ],
            ] ) );

            if ( ! empty( $found ) ) {
                $this->logMessage( 'ccbill_subscription_already_recorded | ' . $ccbillSubscriptionId . ' already recorded on order ' . $found[0] . ' in CCBill meta' );
                return true;
            }
        }

        return false;
    }

    /**
     * Every CCBill charge ID already attached to this order, its subscription,
     * and the subscription's parent/renewal orders.  Lookups on a reused
     * renewal token list all of these, and none of them can be the charge we
     * are reconciling.  Returned normalized (see normalize_ccbill_id).
     */
    private function get_known_ccbill_charge_ids( $order, $subscription ) {

        $orders = array();
        $ids    = array();

        if ( $order ) {
            $orders[ $order->get_id() ] = $order;
        }

        if ( ! $subscription && $order && function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
            $subscriptions = wcs_get_subscriptions_for_renewal_order( $order );
            if ( is_array( $subscriptions ) && ! empty( $subscriptions ) ) {
                $subscription = reset( $subscriptions );
            }
        }

        if ( $subscription && method_exists( $subscription, 'get_related_orders' ) ) {

            $ids[] = $subscription->get_meta( '_ccbill_subscription_id' );

            $related = $subscription->get_related_orders( 'all', 'any' );

            if ( is_array( $related ) ) {
                foreach ( $related as $relatedOrder ) {
                    if ( $relatedOrder instanceof WC_Order ) {
                        $orders[ $relatedOrder->get_id() ] = $relatedOrder;
                    }
                }
            }
        }

        foreach ( $orders as $knownOrder ) {
            $ids[] = $knownOrder->get_transaction_id();
            $ids[] = $knownOrder->get_meta( '_ccbill_transaction_id' );
            $ids[] = $knownOrder->get_meta( '_ccbill_subscription_id' );
        }

        $ids = array_filter( array_map( array( $this, 'normalize_ccbill_id' ), $ids ) );

        return array_values( array_unique( $ids ) );
    }

    /**
     * Build a charge-response array in the same shape api_charge() returns on a
     * normal approval, for charges recovered via post-timeout reconciliation.
     */
    private function build_recovered_charge_response( $ccbillSubscriptionId ) {
        return [
            'subscriptionId'       => $ccbillSubscriptionId,
            'transactionId'        => '',
            'declineCode'          => '',
            'declineText'          => '',
            'denialId'             => '',
            'approved'             => '1',
            'paymentUniqueId'      => '',
            'sessionId'            => '',
            'newPaymentTokenId'    => '',
            'recoveredFromTimeout' => '1',
        ];
    }

    /**
     * Decide the outcome of a charge whose response we never received.
     *
     * @return array|string|WP_Error recovered charge-response array,
     *                               the string 'not_charged' when CCBill has no
     *                               charge on the token, or WP_Error when we
     *                               still cannot tell.
     */
    /**
     * Seconds after a charge request STARTS before "no charge on the token" can
     * be trusted.  Charges that got CCBill's HTTP 504 "stream timeout" (sent at
     * +30s) have been observed completing server-side up to 125s after the
     * request began.
     */
    const CHARGE_SETTLE_WINDOW = 180;

    /**
     * Longest a customer-facing checkout request will keep probing before
     * handing back an ambiguous result (the order is marked and verified again
     * on the next attempt).  Background renewals wait out the full window.
     */
    const CHECKOUT_RECONCILE_WAIT = 75;

    private function reconcile_ambiguous_charge( $paymentToken, $ccbillCurrencyCode, $authToken, $order, $chargeStartedAt, $clientSubacc = '', $knownSubscriptionIds = array(), $maxWaitSeconds = null ) {

        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 300 );
        }

        if ( null === $maxWaitSeconds ) {
            $maxWaitSeconds = self::CHARGE_SETTLE_WINDOW + 30;
        }

        $ambiguousError = new WP_Error(
            'ccbill_ambiguous_timeout',
            __( 'The payment request timed out and the charge could not be verified. The payment may or may not have been processed.', 'woocommerce-payment-gateway-ccbill' )
        );

        $knownSubscriptionIds = array_map( array( $this, 'normalize_ccbill_id' ), (array) $knownSubscriptionIds );
        $probeStartedAt       = time();
        $backoff              = array( 3, 5, 8, 10, 10 );
        $probe                = 0;

        // A charge we abandoned may still be in flight, so "no charge found" is
        // only trustworthy once CHARGE_SETTLE_WINDOW has passed since the charge
        // request STARTED - not since we gave up on it.  Probe on a backoff until
        // the token shows a new charge, the lookup fails, the window elapses, or
        // this request has waited as long as it is allowed to.
        while ( true ) {

            $waitSeconds = isset( $backoff[ $probe ] ) ? $backoff[ $probe ] : 15;
            $probe++;

            if ( ( time() - $probeStartedAt ) + $waitSeconds > $maxWaitSeconds ) {
                $this->logMessage( 'reconcile_ambiguous_charge | waited ' . ( time() - $probeStartedAt ) . 's of the ' . $maxWaitSeconds . 's allowed in this request without a verdict; leaving the charge marked as ambiguous.' );
                return $ambiguousError;
            }

            sleep( $waitSeconds );

            $lookup = $this->api_lookup_payment_token( $paymentToken, $ccbillCurrencyCode, $authToken );

            if ( is_wp_error( $lookup ) ) {
                return $ambiguousError;
            }

            // Renewal tokens are reused, so the lookup lists every past charge on
            // the token.  A record is ours only if it was made on the subaccount
            // we charged AND is not already attached to this subscription's
            // orders or recorded anywhere else.  Newest first: the list is
            // chronological.
            $foundSubscriptionId = '';

            foreach ( array_reverse( $lookup['records'] ) as $record ) {

                $candidateId = $record['subscriptionId'];

                if ( '' !== (string) $clientSubacc && null !== $record['clientSubacc'] && (int) $clientSubacc !== $record['clientSubacc'] ) {
                    $this->logMessage( 'reconcile_ambiguous_charge | ignoring ' . $candidateId . ': made on subaccount ' . $record['clientSubacc'] . ', this charge went to ' . (int) $clientSubacc );
                    continue;
                }

                if ( in_array( $this->normalize_ccbill_id( $candidateId ), $knownSubscriptionIds, true ) ) {
                    $this->logMessage( 'reconcile_ambiguous_charge | ignoring ' . $candidateId . ': already attached to this subscription\'s orders' );
                    continue;
                }

                if ( $this->ccbill_subscription_already_recorded( $candidateId ) ) {
                    continue;
                }

                $foundSubscriptionId = $candidateId;
                break;
            }

            if ( ! empty( $foundSubscriptionId ) ) {

                $this->logMessage( 'reconcile_ambiguous_charge | RECOVERED: timed-out charge completed at CCBill as subscription ' . $foundSubscriptionId . ' (' . ( time() - $chargeStartedAt ) . 's after the charge request began)' );

                if ( $order ) {
                    $order->add_order_note( sprintf(
                        /* translators: %s: CCBill subscription ID */
                        __( 'The charge request to CCBill timed out, but CCBill confirmed the charge succeeded (subscription %s). The order has been completed without charging again.', 'woocommerce-payment-gateway-ccbill' ),
                        $foundSubscriptionId
                    ) );
                }

                return $this->build_recovered_charge_response( $foundSubscriptionId );
            }

            if ( ( time() - $chargeStartedAt ) >= self::CHARGE_SETTLE_WINDOW ) {
                break;
            }
        }

        $this->logMessage( 'reconcile_ambiguous_charge | CCBill reports no new charge on this token ' . ( time() - $chargeStartedAt ) . 's after the charge request began; treating as not charged.' );
        return 'not_charged';
    }

    /**
     * Shared resolution for a charge whose outcome is unknown: a client-side
     * timeout, or a gateway-level 5xx with no parseable body.  Returns the
     * approval array when reconciliation finds the charge landed at CCBill; a
     * WP_Error ('ccbill_ambiguous_timeout') when the outcome is still unknown,
     * in which case the order is marked so the next attempt resolves this token
     * before charging anything new; or the string 'not_charged' when CCBill
     * confirmed no charge exists and a normal failure is safe.
     */
    private function resolve_ambiguous_charge( $paymentToken, $ccbillCurrencyCode, $authToken, $order, $chargeStartedAt, $failureDescription, $clientSubacc = '', $knownSubscriptionIds = array(), $maxWaitSeconds = null ) {

        $reconciled = $this->reconcile_ambiguous_charge( $paymentToken, $ccbillCurrencyCode, $authToken, $order, $chargeStartedAt, $clientSubacc, $knownSubscriptionIds, $maxWaitSeconds );

        if ( is_wp_error( $reconciled ) && $order ) {
            $order->update_meta_data( '_ccbill_ambiguous_token', $paymentToken );
            $order->update_meta_data( '_ccbill_ambiguous_time', $chargeStartedAt );
            $order->save();
            $order->add_order_note( sprintf(
                /* translators: %s: description of the failed charge request */
                __( 'The charge request to CCBill failed (%s) and the outcome could not be verified. No further charge will be attempted until this is resolved; the next payment attempt will verify this charge first.', 'woocommerce-payment-gateway-ccbill' ),
                $failureDescription
            ) );
        }

        return $reconciled;
    }

    public function api_charge( $amount, $periodInDays, $isRecurringCharge, $ccbillCurrencyCode, $paymentToken, $order, $subscription ) {

        // Get OAuth access token
        $authToken = $this->get_oauth_token_backend();
        
        // Return an error if the auth token was not generated correctly
        if ( is_wp_error( $authToken ) ) {
            $this->logMessage( 'api_charge | failed to obtain backend OAuth token.  code: ' . $authToken->get_error_code() . '; message: ' . $authToken->get_error_message() );
            return new WP_Error(
                'ccbill_oauth_error',
                __( 'Unable to authenticate with CCBill. Please contact the site administrator to verify the gateway\'s Backend API credentials.', 'woocommerce-payment-gateway-ccbill' )
            );
        }
        
        // Use the recurring account for rebills and the non-recurring account for initial charges
        $clientSubacc = $isRecurringCharge ? $this->sub_account_charge_recurring : $this->sub_account_charge_nonrecurring;

        // Reconciliation inputs: charges already attached to this subscription
        // (a reused renewal token lists all of them), and how long this request
        // may spend verifying.  Renewals run in the background and wait out the
        // full settle window; a customer at checkout gets an ambiguous result
        // sooner and the order is verified again on the next attempt.
        $knownChargeIds       = $this->get_known_ccbill_charge_ids( $order, $subscription );
        $reconcileWaitSeconds = $isRecurringCharge ? null : self::CHECKOUT_RECONCILE_WAIT;

        // PRE-CHARGE RECONCILIATION: if an earlier attempt to charge this order
        // ended ambiguously (timeout with the verification also failing), resolve
        // that attempt before charging anything, or we may double-charge.
        $ambiguousToken = $order ? $order->get_meta( '_ccbill_ambiguous_token' ) : '';

        if ( ! empty( $ambiguousToken ) ) {

            $this->logMessage( 'api_charge | order ' . $order->get_id() . ' has an unresolved ambiguous charge on token ' . $ambiguousToken . '.  Verifying before charging.' );

            // Reuse the reconciliation probe loop, anchored to the ORIGINAL
            // attempt's start time: a customer retrying seconds after an ambiguous
            // failure must wait out the window in which that charge could still
            // land.  For a later retry the loop concludes after a single probe.
            $ambiguousStartedAt = (int) $order->get_meta( '_ccbill_ambiguous_time' );
            if ( $ambiguousStartedAt <= 0 ) {
                $ambiguousStartedAt = time() - HOUR_IN_SECONDS; // unknown - treat as long past
            }

            $reconciled = $this->reconcile_ambiguous_charge( $ambiguousToken, $ccbillCurrencyCode, $authToken, $order, $ambiguousStartedAt, $clientSubacc, $knownChargeIds, $reconcileWaitSeconds );

            if ( is_wp_error( $reconciled ) ) {
                // Still cannot tell - refuse to charge rather than risk doubling.
                $this->logMessage( 'api_charge | ambiguous-token verification failed again.  Refusing to charge.' );
                return new WP_Error(
                    'ccbill_ambiguous_timeout',
                    __( 'A previous payment attempt could not be verified with CCBill. To avoid a duplicate charge, no new charge was made. Please try again shortly.', 'woocommerce-payment-gateway-ccbill' )
                );
            }

            // Resolved one way or the other - clear the markers.
            $order->delete_meta_data( '_ccbill_ambiguous_token' );
            $order->delete_meta_data( '_ccbill_ambiguous_time' );
            $order->save();

            if ( is_array( $reconciled ) ) {
                // Recovered; reconcile_ambiguous_charge already added the order note.
                $this->logMessage( 'api_charge | RECOVERED: earlier ambiguous charge completed at CCBill as subscription ' . $reconciled['subscriptionId'] . '.  Skipping new charge.' );
                return $reconciled;
            }

            $this->logMessage( 'api_charge | earlier ambiguous attempt did not result in a charge.  Proceeding with a new charge.' );
        }

        // Format the amount with two decimal places ex: 10.00
        $formattedAmount = '' . number_format($amount, 2, '.', '');
        
        $this->logMessage( 'ccbill', 'Debug Point: 1' );
        
        $orderId = $order ? $order->get_id() : null;
        $subscriptionId = $subscription ? $subscription->get_id() : null;
                  
        // Compose the URL
        $url = $this->transaction_url . "/payment-tokens/" . $paymentToken;
        
        // Compose the request
        $this->logMessage( 'Debug Point: 2 composing request to url: ' . $url );
        
        $passThroughValues = array();
        $passThroughValues[] = [ "name" => "wcOrderId", "value" => $orderId ];
        $passThroughValues[] = [ "name" => "wcSubscriptionId", "value" => $subscriptionId ];
        
        $headers = [
            'Cache-Control' => 'no-cache',
            'Authorization' => 'Bearer ' . $authToken,
            'Content-Type' => 'application/json',
            'Accept' => 'application/vnd.mcn.transaction-service.api.v.2+json',
        ];
        
        $postData = [
            'clientAccnum'    => $this->account_no_advanced,
            'clientSubacc'    => $clientSubacc,
            'initialPrice'    => $formattedAmount,
            'initialPeriod'   => $periodInDays,
            'currencyCode'    => $ccbillCurrencyCode,
            'createNewPaymentToken' => false,
        ];
        
        $postData = [
            // 60s rather than the previous 30: a timeout here is ambiguous (the
            // charge may still land at CCBill) and forces a ~40s reconciliation,
            // so waiting longer is cheaper than giving up early.
            'timeout' => 60,
            'headers' => [
                'Cache-Control' => 'no-cache',
                'Authorization' => 'Bearer ' . $authToken,
                'Content-Type' => 'application/json',
                'Accept' => 'application/vnd.mcn.transaction-service.api.v.2+json',
            ],
            'body' => json_encode([
                'clientAccnum'    => $this->account_no_advanced,
                'clientSubacc'    => $clientSubacc,
                'initialPrice'    => $formattedAmount,
                'initialPeriod'   => $periodInDays,
                /*
                'recurringPrice'  => $formattedRecurringPrice,
                'recurringPeriod' => $recurringPeriodInDays,
                'rebills'         => 99,
                'lifeTimeSubscription'  => false,
                */
                'currencyCode'    => $ccbillCurrencyCode,
                'createNewPaymentToken' => false,
            ]),
        ];
        
        // Log a copy with the bearer token redacted: these tokens carry charge
        // authority and remain valid for hours, so they must not land in log files.
        $logPostData = $postData;
        $logPostData['headers']['Authorization'] = '[REDACTED, length ' . strlen( $authToken ) . ']';
        $this->logMessage( 'CCBill Post Data: ' . json_encode($logPostData) );

        $chargeStartedAt = time();

        // The charge (60s) plus a worst-case reconciliation (up to the settle
        // window) must not be killed by a shorter PHP max_execution_time: dying
        // mid-charge would leave the outcome unknown with no reconciliation at all.
        @set_time_limit( 300 );

        $response = wp_remote_post( $url, $postData );
        
        $this->logMessage( 'CCBill Response Data: ' . json_encode($response) );
        
        if ( is_wp_error( $response ) ) {

            $this->logMessage( 'Error occurred while retrieving payment token post response: ' . json_encode($response) );

            $errorMessage = $response->get_error_message();

            // A timeout is ambiguous: the charge may have completed at CCBill even
            // though the response never reached us.  Reconcile via the payment-token
            // lookup before declaring failure.  Connection/DNS errors are
            // unambiguous - the request never got there.
            if ( stripos( $errorMessage, 'timed out' ) !== false || stripos( $errorMessage, 'timeout' ) !== false ) {

                $reconciled = $this->resolve_ambiguous_charge( $paymentToken, $ccbillCurrencyCode, $authToken, $order, $chargeStartedAt, $errorMessage, $clientSubacc, $knownChargeIds, $reconcileWaitSeconds );

                // Approval recovered at CCBill, or still unknown (order marked).
                if ( is_array( $reconciled ) || is_wp_error( $reconciled ) ) {
                    return $reconciled;
                }

                // 'not_charged' - CCBill confirmed no charge exists; fall through to
                // the normal failure return, which is now safe.
                $this->logMessage( 'api_charge | timeout confirmed as not-charged; safe to fail normally.' );
            }

            return $response;
        }
        
        // Decode the response body
        $responseCode = (int) wp_remote_retrieve_response_code( $response );
        $responseData = json_decode( wp_remote_retrieve_body( $response ), true );

        $this->logMessage( 'Debug Point: 3 response data retrieved: ' . json_encode( $responseData ) );

        if ( ! is_array( $responseData ) ) {

            // The body is not CCBill's JSON (observed live 2026-10-16: an
            // intermediary answered HTTP 504 with the text body "stream timeout",
            // and decoding null here was a fatal).  A gateway-level 5xx is as
            // ambiguous as a client-side timeout - the request may have reached
            // CCBill and the charge may have landed - so reconcile before
            // declaring failure.  A 4xx with no JSON body was rejected before
            // processing and is safe to fail outright.
            if ( $responseCode >= 500 ) {

                $this->logMessage( 'api_charge | HTTP ' . $responseCode . ' with no parseable body.  Treating as an ambiguous timeout and reconciling.' );

                $reconciled = $this->resolve_ambiguous_charge( $paymentToken, $ccbillCurrencyCode, $authToken, $order, $chargeStartedAt, 'HTTP ' . $responseCode, $clientSubacc, $knownChargeIds, $reconcileWaitSeconds );

                if ( is_array( $reconciled ) || is_wp_error( $reconciled ) ) {
                    return $reconciled;
                }

                $this->logMessage( 'api_charge | HTTP ' . $responseCode . ' confirmed as not-charged; safe to fail normally.' );
            }

            // Transport-level failure: the notice stays generic for the customer;
            // the response was already logged in full above.
            return new WP_Error( 'ccbill_transport_error',
                sprintf( __( 'CCBill returned an unreadable response (HTTP %d).', 'woocommerce-payment-gateway-ccbill' ), $responseCode ) );
        }

        if ( empty( $responseData['paymentUniqueId'] ) ) {
          
            $errorCode = '';
            $errorDesc = '';
            
            if ( array_key_exists('errorCode', $responseData) && !empty($responseData['errorCode']) )
              $errorCode = $responseData['errorCode'];

            if ( array_key_exists('declineText', $responseData) && !empty($responseData['declineText']) )
              $errorDesc = $responseData['declineText'];

            if ( empty($errorDesc) && array_key_exists('generalMessage', $responseData) && !empty($responseData['generalMessage']) )
              $errorDesc = $responseData['generalMessage'];
              
            return new WP_Error( 'ccbill_error',
                sprintf( __( 'CCBill error: %s', 'woocommerce-payment-gateway-ccbill' ), $errorCode . ' – ' . $errorDesc ) );
        }
        
        // on first sale, store token for future renewals
        if ( ! did_action( 'woocommerce_scheduled_subscription_payment_' . $orderId ) ) {
            // subscription object isn’t created until after process_payment, so hook later
            add_action( 'woocommerce_subscription_status_active', function( $subscription ) use ( $paymentToken ) {
                $subscription->update_meta_data( '_ccbill_payment_token', $paymentToken );
                $subscription->save();
            } );
        }
        
        // Check to see if subscription id is present,
        // indicating a successful transaction.
        // Classic returns subscription_id,
        // FlexForms return subscriptionId
        $ccbillTransactionId = isset($responseData['transactionId']) ? sanitize_text_field($responseData['transactionId']) : '';
        $ccbillSubscriptionId = isset($responseData['subscriptionId']) ? sanitize_text_field($responseData['subscriptionId']) : '';
        $success = !( empty ( $ccbillTransactionId ) || empty ( $ccbillSubscriptionId ) );
        
        if ( $success ){
          if (!empty($ccbillTransactionId))
              $order->update_meta_data( '_ccbill_transaction_id', $ccbillTransactionId );
          if (!empty($ccbillSubscriptionId))
              $order->update_meta_data( '_ccbill_subscription_id', $ccbillSubscriptionId );    
          $order->save();
        }
        
        $this->logMessage( 'api_charge was successful, returning transaction ID: ' . $ccbillTransactionId . '; returning subscription ID: ' . $ccbillSubscriptionId );
        
        return [
            'subscriptionId' => $ccbillSubscriptionId,
            'transactionId' => $ccbillTransactionId,
            'declineCode' => sanitize_text_field($responseData['declineCode']),
            'declineText' => sanitize_text_field($responseData['declineText']),
            'denialId' => sanitize_text_field($responseData['denialId']),
            'approved' => sanitize_text_field($responseData['approved']),
            'paymentUniqueId' => sanitize_text_field($responseData['paymentUniqueId']),
            'sessionId' => sanitize_text_field($responseData['sessionId']),
            'newPaymentTokenId' => sanitize_text_field($responseData['newPaymentTokenId']),
        ];
    }
    
    /**
     * Customer-facing notice text for a failed charge attempt.
     *
     * Only ccbill_* error codes carry text meant for display (CCBill's own
     * decline text, or our configuration message); transport-level errors
     * (cURL / wp_remote_post failures) fall back to a generic notice so
     * network internals never reach the customer.
     *
     * @param WP_Error $error the error returned by api_charge()
     * @return string
     */
    public function get_charge_error_notice( $error ) {
        $code = $error->get_error_code();
        if ( ( $code === 'ccbill_error' || $code === 'ccbill_oauth_error' ) && $error->get_error_message() !== '' ) {
            return $error->get_error_message();
        }
        return __( 'Payment declined', 'woocommerce-payment-gateway-ccbill' );
    }

    /**
     * Force cURL to resolve CCBill hosts over IPv4 only.
     *
     * Hooked on http_api_curl when the force_ipv4 setting is enabled.  Applied
     * only to ccbill.com URLs so the rest of the site's HTTP is unaffected.
     */
    public function force_ipv4_for_ccbill( $handle, $parsed_args, $url ) {
        if ( defined( 'CURL_IPRESOLVE_V4' ) && is_string( $url ) && strpos( $url, 'ccbill.com' ) !== false ) {
            curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
        }
    }

    function get_oauth_token_frontend() {
      return $this->get_oauth_token($this->frontend_username, $this->frontend_password);
    }
    
    function get_oauth_token_backend() {
      return $this->get_oauth_token($this->backend_username, $this->backend_password);
    }
    
    function get_oauth_token($username, $password) {
      
      $url = $this->oauth_token_url;
      $encoded_credentials = base64_encode( $username . ':' . $password );
      
      $response = wp_remote_post( $url, [
          'timeout' => 30,
          'headers' => [
              'Authorization' => 'Basic ' . $encoded_credentials,
              'Content-Type'  => 'application/x-www-form-urlencoded',
          ],
          'body'    => [ 'grant_type' => 'client_credentials' ],
      ] );
      
      if ( is_wp_error( $response ) ) { // die('9 error');
          return $response;
      }
      $json = json_decode( wp_remote_retrieve_body( $response ), true );
      if ( empty( $json['access_token'] ) ) {
          return new WP_Error( 'oauth_error', __( 'Failed to obtain CCBill access token.', 'woocommerce-payment-gateway-ccbill' ) );
      }
      
      return $json['access_token'];
      
    }
    
    function update_failing_payment_method( $original_order, $new_renewal_order ) {
      
        $this->logMessage( 'update_failing_payment_method Original Order: ' . json_encode($original_order) . '; new renewal order: ' . $new_renewal_order );
    }

    /**
     * Check for CCBill IPN Response
     *
     * @access public
     * @return void
     */
    function check_ccbill_response() {
      
      $this->logMessage( 'ccbill | check_ccbill_response | IPN Response' );

      @ob_clean();
      
      $r = null;
      
      $responseAction = '';
      
      // eventType should be sent in the request
      if ( isset($_REQUEST['EventType']) )
        $responseAction = sanitize_text_field($_REQUEST['EventType']);
      else if ( isset($_REQUEST['eventType']) )
        $responseAction = sanitize_text_field($_REQUEST['eventType']);
      else if ( isset($_REQUEST['Action']) )
        $responseAction = sanitize_text_field($_REQUEST['Action']);

      if ( strpos($responseAction, 'Approval_Post') !== false )
        $responseAction = 'approval_post';
      else if ( strpos($responseAction, 'Rebill_Post') !== false )
        $responseAction = 'rebill_post';
      else if ( strpos($responseAction, 'Cancel_Post') !== false )
        $responseAction = 'cancel_post';

      // Webhooks screws up any query string arguments added to the first url
      // If response time has not been set by parameter value, assume it's an approval post
      if ( strlen($responseAction) < 1 &&
         ( ( isset($_POST['subscription_id'] ) && strlen( $_POST['subscription_id']) > 0 ) ||
          ( isset( $_POST['subscriptionId'] ) && strlen( $_POST['subscriptionId'] ) > 0))) {
            
            $responseAction = 'approval_post';
      }
        

      global $woocommerce;         
      global $wp;
      
      // Note the integration method if logging, even though we don't care
      $this->logMessage( 'ccbill | IPN Response | integration method: ' . $this->integration_method );
      $this->logMessage( 'ccbill | IPN Response | $responseAction = ' . $responseAction );
      
      $prefix = '';// isset($_POST['X-wc_orderid']) ? 'X-' : '';
      
      $order_id = -1;
      $initialPrice = -1;
      
      $isOrderPay = false;
      
      if( isset($_REQUEST['orderPay']) && sanitize_text_field($_REQUEST['orderPay']) == '1' ) {
        $isOrderPay = true;
      }
      
      // Invoice/order number returned as wc_orderid
      if( isset($_REQUEST[$prefix . 'wc_orderid']) )
      {
        $order_id = sanitize_text_field($_REQUEST[$prefix . 'wc_orderid']);
        // Only the browser return carries initialPrice; webhook and legacy
        // posts use other field names, and this value only decides whether
        // to clear the cart.
        $initialPrice = isset( $_REQUEST[ $prefix . 'initialPrice' ] ) ? sanitize_text_field( $_REQUEST[ $prefix . 'initialPrice' ] ) : -1;
      }
      
      $order = null;
      
      if ($order_id > 0)
        $order = wc_get_order( $order_id );

      // wc_get_order() returns false for an unknown ID.
      if ( ! $order instanceof WC_Order )
        $order = null;

      // This endpoint is public and order IDs are sequential.  The order's
      // return URL carries its key, so it is only handed to a visitor who has
      // shown the order is theirs; anyone else gets the generic thank-you page.
      $visitorOwnsOrder = ! is_null( $order ) && $this->visitor_owns_order( $order );
        
      $clearCart = false;
      
      
      // If this is not a payment for an order 
      // and the order total matches the cart total 
      // as well as the item counts, clear the cart
      if ($isOrderPay != '1' && $visitorOwnsOrder && $initialPrice == $order->get_total() && ! is_null(WC()->cart) ){
        $cart = WC()->cart;
        
        if ( ! is_null($cart) ){
                    
          $cartItemCount = WC()->cart->get_cart_contents_count();
          $orderItemCount = $order->get_item_count();
          
          // If the cart and order total match, and the item count matches, clear the cart
          if ( $cartItemCount == $orderItemCount )
          {
            $clearCart = true;
          }
        }  
      }
      
      $orderReturnUrl = $visitorOwnsOrder ? $this->get_return_url( $order ) : $this->get_return_url();

      if ( ! is_null( $order ) && ! $visitorOwnsOrder && ( $responseAction === 'CheckoutSuccess' || $responseAction === 'CheckoutFailure' ) ) {
        $this->logMessage( 'ccbill | IPN Response | return for order ' . $order->get_id() . ' did not carry its order key and the visitor does not own it; using the generic order-received page.' );
      }

      $this->logMessage( 'ccbill | IPN Response | $responseAction 2 = ' . $responseAction . '; logging input values: ');
      
      // Write all post values to the log for debugging
      $this->log_input_values();

      // Verify the shared-secret token on state-changing background posts.
      // CheckoutSuccess / CheckoutFailure are customer BROWSER redirects back from
      // the CCBill form, not background posts: they change no payment state and
      // are exempt, so return URLs configured without the token keep working.
      if ( $responseAction !== 'CheckoutSuccess' && $responseAction !== 'CheckoutFailure' ) {

          $postedToken = isset( $_REQUEST['wc_ipn_token'] ) ? sanitize_text_field( $_REQUEST['wc_ipn_token'] ) : '';
          $tokenValid  = $postedToken !== '' && hash_equals( $this->get_ipn_token(), $postedToken );

          $this->ipn_token_valid = $tokenValid;

          if ( $tokenValid ) {
              // Proof that this subaccount's URL at CCBill carries the token.
              $this->record_ipn_token_seen();
          }

          if ( ! $tokenValid ) {

              if ( $this->enforce_ipn_token ) {
                  $this->flag_ipn_token_rejection();
                  // Non-200 on purpose.  The response code only reaches CCBill
                  // (a forged post is never retried whatever we answer), and a
                  // genuine post rejected here means the webhook URL at CCBill
                  // lacks the token: if CCBill retries, the sale lands once the
                  // merchant fixes the URL instead of being dropped for good.
                  $this->logMessage( 'ccbill | IPN Response | REJECTED: missing or invalid wc_ipn_token.  Responding 403 so CCBill can retry once the webhook URL is corrected.' );
                  wp_die( 'Invalid token', 'Invalid Token', array( 'response' => 403 ) );
              }

              // Enforcement off: allow the request, but leave a trail so the
              // merchant can confirm CCBill is sending the token before enabling.
              $this->logMessage( 'ccbill | IPN Response | wc_ipn_token missing or invalid (enforcement is OFF; request allowed).  Update the webhook URLs at CCBill to the tokenized URL shown in the plugin settings, then enable enforcement.' );
          }
      }

      switch($responseAction){
        case 'CheckoutSuccess': //print('Checkout Success');
                                // clear the cart if the total matches the order total
                                if ( $clearCart ) { WC()->cart->empty_cart(); }
                                // Send the customer straight to the order-received page.  An
                                // interim "you will be redirected" page here is a second splash
                                // screen on top of CCBill's own; keep it only as a fallback for
                                // when earlier output makes a header redirect impossible.
                                if ( ! headers_sent() ) {
                                    wp_safe_redirect( $orderReturnUrl );
                                    exit;
                                }
                                wp_die('<script>document.location = ' . wp_json_encode( esc_url_raw( $orderReturnUrl ) ) . ';</script><p>Thank you for your order.  Your payment has been approved.</p><p>You will now be redirected to the order page.  If you are not redirected automatically, please <a href="' . esc_url( $orderReturnUrl ) . '">click here</a></p>', 'Checkout Success', array( 'response' => 200 ) );
          break;
        case 'CheckoutFailure': //wp_die('Checkout Failure');
                                // The cart was never emptied on a decline, so checkout still has
                                // the items - send the customer back there to retry, with the
                                // decline shown as a normal WooCommerce notice.
                                if ( function_exists( 'wc_add_notice' ) ) {
                                    wc_add_notice( __( 'Unfortunately, your payment was declined.  Please try again or use a different payment method.', 'woocommerce-payment-gateway-ccbill' ), 'error' );
                                }
                                if ( ! headers_sent() ) {
                                    wp_safe_redirect( wc_get_checkout_url() );
                                    exit;
                                }
                                wp_die('<p>Unfortunately, your payment was declined.</p><p><a href="' . esc_url( wc_get_checkout_url() ) . '">Return to Checkout</a></p>', 'Checkout Failure', array( 'response' => 200 ) );
          break;
        case 'Approval_Post':
        case 'approval_post':   //print('Approval Post');
        case 'NewSaleSuccess':  $this->process_ccbill_approval_post();
          break;
        case 'Denial_Post':
        case 'denial_post':
        case 'NewSaleFailure': wp_die('Failure', 'Failure', array( 'response' => 200 ) );
          break;
        case 'Rebill_Post':
        case 'rebill_post':
        case 'RenewalSuccess':  $this->process_ccbill_rebill_post();
          break;
        case 'RenewalFailure':
          // CCBill retries billing on its own schedule and WooCommerce
          // Subscriptions manages local retry/on-hold behavior - acknowledge only.
          $this->logMessage( 'ccbill | IPN Response | RenewalFailure received and acknowledged (no local action).' );
          wp_die( 'OK', 'OK', array( 'response' => 200 ) );
          break;
        case 'Cancel_Post':
        case 'cancel_post':
        case 'Cancellation':
        case 'Expiration':  $this->process_ccbill_cancellation_post();
          break;
        default:
          $this->logMessage( 'ccbill | IPN Response | Unhandled eventType "' . $responseAction . '" acknowledged without action.' );
          wp_die( 'CCBill IPN: unhandled eventType ' . esc_html( $responseAction ), 'CCBill IPN', array( 'response' => 200 ) );
          break;
      }// end switch

      // Handlers that return here (instead of calling wp_die themselves) have
      // already set their status with status_header() and echoed a body.
      // Ending with wp_die(..., 200) overwrote that status whenever output
      // buffering was on: the rebill 400/404 and the cancellation 409 all left
      // the server as 200, so CCBill never redelivered any of them
      // (live-observed 2026-10-27).  Preserve a status a handler already set.
      $statusAlreadySet = (int) http_response_code();

      if ( $statusAlreadySet > 0 && 200 !== $statusAlreadySet ) {
          exit;
      }

      wp_die('OK', 'OK', array( 'response' => 200 ) );

    }
    
    function get_post_values_table() {
      
      $r = '<table>';
      
      foreach ($_POST as $key => $value) {
        $r .= '<tr>';
        $r .= '<td>';
        $r .= sanitize_text_field($key);
        $r .= '</td>';
        $r .= '<td>';
        $r .= sanitize_text_field($value);
        $r .= '</td>';
        $r .= '</tr>';
      
      }// end foreach
      
      $r .= '</table>';
      
      return $r;      
    }
    
    /**
     * Render one request field for the log.  Secrets are never written (the
     * IPN token rides in the webhook URL's query string); customer personal
     * data is masked so the log stays useful for matching a notification to an
     * order without becoming a copy of the customer record.
     */
    private function redact_log_value( $key, $value ) {

      $plainKey = strtolower( preg_replace( '/^x-/i', '', (string) $key ) );
      $value    = (string) $value;

      // Digests are not secrets (they appear in the customer's own FlexForms
      // URL) and the mismatch diagnosis depends on seeing them; the Salt that
      // produces them is never logged.
      $secretKeys = array( 'wc_ipn_token', 'password', 'username' );

      if ( in_array( $plainKey, $secretKeys, true ) ) {
        return '[REDACTED, length ' . strlen( $value ) . ']';
      }

      $personalKeys = array(
        'email', 'customer_fname', 'customer_lname', 'firstname', 'lastname',
        'address1', 'address2', 'city', 'state', 'zipcode', 'postalcode', 'phonenumber',
        'ipaddress', 'last4', 'expdate', 'cardnumber', 'username_x', 'password_x',
        'bin', 'binbrand', 'bincountry', 'binbank',
      );

      if ( in_array( $plainKey, $personalKeys, true ) ) {

        if ( $value === '' ) {
          return '';
        }

        if ( $plainKey === 'email' && strpos( $value, '@' ) !== false ) {
          // Keep enough to tell customers apart: first character + domain.
          list( $local, $domain ) = explode( '@', $value, 2 );
          return substr( $local, 0, 1 ) . '***@' . $domain;
        }

        return '[masked, length ' . strlen( $value ) . ']';
      }

      return $value;
    }

    function log_input_values() {

      $this->logMessage( 'GET Values:' );

      $r = '';

      foreach ( $_GET as $key => $value ) {
        $r .= sanitize_text_field($key)
           . ' = '
           . $this->redact_log_value( $key, sanitize_text_field( $value ) )
           . ';  ';
      }

      $this->logMessage( $r );

      $this->logMessage( 'POST Values:' );

      $r = '';

      foreach ( $_POST as $key => $value ) {
        $r .= sanitize_text_field($key)
           . ' = '
           . $this->redact_log_value( $key, sanitize_text_field( $value ) )
           . ';  ';
      }

      $this->logMessage( $r );
    }

    // Verify CCBill variables
    /**
     * Try to complete a reactivation whose chargeByPreviousTransactionId request
     * timed out, using the NewSaleSuccess IPN CCBill sends for the subscription
     * the charge created.
     *
     * A resume-created subscription has no WooCommerce order, so its IPN matches
     * nothing in the normal approval flow.  Before that flow rejects it, look for
     * subscriptions flagged _ccbill_resume_ambiguous and match on billing email +
     * amount + attempt-time window.  Matching is heuristic, so it requires a
     * UNIQUE candidate and logs loudly when it fires.
     *
     * @return bool true when the IPN was consumed by this recovery path
     */
    function maybe_complete_ambiguous_resume() {

        // An IPN carrying a WooCommerce order reference originated from a normal
        // checkout - it can never be the echo of a resume charge, because resume
        // charges are made server-to-server with no WC order attached.  Without
        // this check, a real checkout by a customer with the same email and
        // amount as a pending reactivation would be mis-attributed to it and the
        // checkout's own order would never be marked paid.
        if ( isset( $_REQUEST['wc_orderid'] ) || isset( $_REQUEST['X-wc_orderid'] ) ) {
            return false;
        }

        $ipnSubscriptionId = $this->getPostValue( 'subscriptionId' );
        if ( empty( $ipnSubscriptionId ) )
            $ipnSubscriptionId = $this->getPostValue( 'subscription_id' );

        $ipnEmail = strtolower( trim( (string) $this->getPostValue( 'email' ) ) );

        if ( empty( $ipnSubscriptionId ) || empty( $ipnEmail ) ) {
            return false;
        }

        // Amount can arrive under different names depending on the post flavor.
        $ipnAmounts = array();
        foreach ( array( 'billedInitialPrice', 'initialPrice', 'accountingInitialPrice', 'subscriptionInitialPrice' ) as $amountField ) {
            $value = $this->getPostValue( $amountField );
            if ( $value !== '' && $value !== null && is_numeric( $value ) ) {
                $ipnAmounts[] = (float) $value;
            }
        }

        if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
            return false;
        }

        $candidates = wcs_get_subscriptions( array(
            'subscriptions_per_page' => -1,
            'subscription_status'    => 'on-hold',
            'meta_query'             => array( array(
                'key'     => '_ccbill_resume_ambiguous',
                'compare' => 'EXISTS',
            ) ),
            'return'                 => 'objects',
        ) );

        if ( empty( $candidates ) ) {
            return false;
        }

        $matches = array();

        foreach ( $candidates as $candidate ) {

            if ( strtolower( trim( (string) $candidate->get_billing_email() ) ) !== $ipnEmail ) {
                continue;
            }

            $candidateTotal = (float) $candidate->get_total();
            $amountMatches  = false;
            foreach ( $ipnAmounts as $ipnAmount ) {
                if ( abs( $ipnAmount - $candidateTotal ) < 0.005 ) {
                    $amountMatches = true;
                    break;
                }
            }
            if ( ! $amountMatches ) {
                continue;
            }

            // The IPN must arrive after the ambiguous attempt (15 min clock-skew
            // allowance) and within 24 hours of it.
            $attemptTime = strtotime( (string) $candidate->get_meta( '_ccbill_resume_ambiguous' ) );
            if ( $attemptTime !== false ) {
                $now = time();
                if ( $now < $attemptTime - 15 * MINUTE_IN_SECONDS || $now > $attemptTime + DAY_IN_SECONDS ) {
                    continue;
                }
            }

            $matches[] = $candidate;
        }

        if ( count( $matches ) !== 1 ) {
            if ( count( $matches ) > 1 ) {
                $this->logMessage( 'maybe_complete_ambiguous_resume | ' . count( $matches ) . ' ambiguous-resume subscriptions match this IPN (email ' . $ipnEmail . ').  Refusing to guess; manual reconciliation required.' );
            }
            return false;
        }

        $subscription           = $matches[0];
        $previousSubscriptionId = $subscription->get_meta( '_ccbill_prev_subscription_id' );

        // Email, amount and timing are circumstantial.  Before adopting the
        // posted subscription ID, confirm with CCBill that it is a live
        // subscription.  Resume is a FlexForms feature, so DataLink is always
        // configured where this path can legitimately run; an unverifiable ID
        // leaves the subscription On hold for manual reconciliation.
        $remoteStatus = $this->getCCBillSubscriptionStatusById( $ipnSubscriptionId );

        if ( $remoteStatus !== 'active' ) {
            $this->logMessage( 'maybe_complete_ambiguous_resume | IPN for CCBill subscription ' . $ipnSubscriptionId . ' matched ambiguous-resume subscription ' . $subscription->get_id() . ' on email + amount + window, but DataLink reports the CCBill subscription as "' . $remoteStatus . '".  Refusing to complete the reactivation.' );
            $this->record_ipn_rejection( $subscription, sprintf(
                /* translators: 1: CCBill subscription ID from the notification, 2: DataLink status */
                __( 'a new-sale notification for CCBill subscription %1$s matched this pending reactivation, but CCBill reports that subscription as "%2$s", so it was not adopted. Reconcile manually.', 'woocommerce-payment-gateway-ccbill' ),
                $ipnSubscriptionId,
                $remoteStatus
            ) );
            return false;
        }

        $this->logMessage( 'maybe_complete_ambiguous_resume | RECOVERY: IPN for CCBill subscription ' . $ipnSubscriptionId . ' matched ambiguous-resume subscription ' . $subscription->get_id() . ' (email + amount + window) and DataLink confirms it is active.  Completing the reactivation.' );

        $subscription->update_meta_data( '_ccbill_subscription_id', $ipnSubscriptionId );
        $subscription->delete_meta_data( '_ccbill_prev_subscription_id' );
        $subscription->delete_meta_data( '_ccbill_resume_error' );
        $subscription->delete_meta_data( '_ccbill_resume_ambiguous' );
        $subscription->save();

        $subscription->add_order_note( sprintf(
            /* translators: 1: new CCBill subscription ID, 2: previous CCBill subscription ID */
            __( 'Reactivation recovered via CCBill new-sale notification: the timed-out reactivation attempt did succeed. New CCBill subscription %1$s (previously %2$s). The customer was charged once.', 'woocommerce-payment-gateway-ccbill' ),
            $ipnSubscriptionId,
            $previousSubscriptionId
        ) );

        $this->suppress_status_handler = true;
        try {
            $subscription->update_status( 'active', __( 'Reactivated after CCBill confirmed the charge.', 'woocommerce-payment-gateway-ccbill' ) );
        } catch ( Exception $ex ) {
            $this->logMessage( 'maybe_complete_ambiguous_resume | could not set subscription active: ' . $ex->getMessage() );
        } finally {
            $this->suppress_status_handler = false;
        }

        status_header( 200 );
        echo 'OK (ambiguous reactivation completed)';
        return true;
    }

    function process_ccbill_approval_post() {

      $this->logMessage( 'ccbill | process_ccbill_approval_post hit' );

      // A NewSaleSuccess for a subscription created by a timed-out reactivation has
      // no wc_orderid and would be rejected below - check for that case first.
      if ( $this->maybe_complete_ambiguous_resume() ) {
          return;
      }

      // In advanced mode orders are completed server-side from the charge API
      // response at checkout, never by this post (CCBill's own posts for advanced
      // transactions do not even carry wc_orderid).  Acknowledge without action:
      // advanced mode has no Salt, so the digest check below could not stop a
      // forged post from marking an order as paid via the order-total fallback.
      if ( $this->advanced_integration ) {
          $this->logMessage( 'ccbill | process_ccbill_approval_post | advanced integration mode: orders are completed at checkout, so approval posts are acknowledged without local action.' );
          status_header( 200 );
          echo 'acknowledged (advanced mode - no local action)';
          return;
      }

      $orderNumber = -1;
      $tCurrencyCode = -1;
      
      $recurringTotal = 0;
      $initialPeriodInDays = 0;
      $recurringPeriodInDays = 0;
      $wRecurringTotal = 0;
      $numRebills = 99;
      $priceDescription = '';

      $prefix = isset($_POST['X-wc_orderid']) ? 'X-' : '';

      // $this->logMessage( 'ccbill check response prefix | ' . $prefix);

      // Invoice/order number returned as wc_orderid
      if(isset($_POST[$prefix . 'wc_orderid'])) {
        $orderNumber = $this->getPostValue($prefix . 'wc_orderid');
      }
      else {
        $this->logMessage( 'ccbill | process_ccbill_approval_post | REJECTED: post contains no wc_orderid; cannot associate it with an order.' );
        wp_die('Order not found', 'Order Not Found', array( 'response' => 200 ) );
      }

      // $this->logMessage( 'ccbill check response order no | ' . $orderNumber);

      // Check to see if subscription id is present,
      // indicating a successful transaction.
      // Classic returns subscription_id,
      // FlexForms return subscriptionId
      $txId = '';
      $success = false;
      $rejectionReason = '';
      // True when the rejection is one the merchant can fix (Salt, digest,
      // amount configuration): answered non-200 so CCBill can redeliver after
      // the fix.  Terminal rejections (unknown or paid order, wrong gateway,
      // bad order key, forged data) stay 200 - a retry could never succeed.
      $retriableRejection = false;

      if ( isset($_POST['subscription_id']) )
        $this->logMessage( 'ccbill | process_ccbill_approval_post subscription_id is set: ' . $this->getPostValue('subscription_id') );
      if ( isset($_POST['transactionId']) )
        $this->logMessage( 'ccbill | process_ccbill_approval_post transactionId is set: ' . $this->getPostValue('transactionId') );
      if ( isset($_POST['subscriptionId']) )
        $this->logMessage( 'ccbill | process_ccbill_approval_post subscriptionId is set: ' . $this->getPostValue('subscriptionId') );

      if(strlen($prefix) == 0 && isset($_POST['subscription_id'])){
        $txId = $this->getPostValue('subscription_id');
        $success = true;
      }
      else if(strlen($prefix) > 0 && isset($_POST['transactionId'])){
        $txId = $this->getPostValue('transactionId');
        $success = true;
      }
      else if(strlen($prefix) > 0 && isset($_POST['subscriptionId'])){
        $txId = $this->getPostValue('subscriptionId');
        $success = true;
      }
      
      $this->logMessage( 'ccbill | process_ccbill_approval_post $txId = ' . $txId . '; $success = ' . $success );

      $order = null;
      
      $branchNo = -1;

      // Attempt to retrieve the order and verify the hash
      if($success == true)
      {
        // Bind the notification to a real order of ours before anything else.
        // new WC_Order() throws on an unknown ID, which a forged post could
        // trigger at will; wc_get_order() returns false instead.
        $order = wc_get_order( $orderNumber );

        if ( ! $order instanceof WC_Order ) {
          $this->logMessage( 'ccbill | process_ccbill_approval_post | REJECTED: order ' . $orderNumber . ' does not exist.' );
          wp_die('Order not found', 'Order Not Found', array( 'response' => 200 ) );
        }

        if ( $order->get_payment_method() !== $this->id ) {
          $success = false;
          $rejectionReason = sprintf(
              /* translators: %s: the order's payment method ID */
              __( 'the order was not placed through CCBill (payment method "%s"), so a CCBill payment notification cannot apply to it.', 'woocommerce-payment-gateway-ccbill' ),
              $order->get_payment_method()
          );
        }

        // Authenticate the sender before anything about the order is weighed.
        if ( $success && ! $this->sale_notification_is_authentic( $txId ) ) {
          $success = false;
          $retriableRejection = true;
          $rejectionReason = __( 'the notification could not be authenticated: it carried neither this store\'s IPN security token nor a valid CCBill response digest. Check that the Salt in the plugin settings matches the Salt on the CCBill subaccount, and that the Webhook URL at CCBill is the tokenized URL shown in the plugin settings.', 'woocommerce-payment-gateway-ccbill' );
        }

        // An already-paid order is handled after verification (see below):
        // a verified repeat is acknowledged without touching the order, and an
        // unverified post must not learn from the response that it is paid.
        $orderAlreadyPaid = $order->is_paid();

        $payableStatuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed', 'cancelled' ), $order );

        if ( $success && ! $orderAlreadyPaid && ! $order->has_status( $payableStatuses ) ) {
          $success = false;
          $rejectionReason = sprintf(
              /* translators: %s: the order status */
              __( 'the order is not awaiting payment (status "%s").', 'woocommerce-payment-gateway-ccbill' ),
              $order->get_status()
          );
        }

        // Order-key binding.  The digest covers price and period only, so a
        // digest captured from one checkout would verify against any other
        // pending order of the same price.  The checkout URL carries the order
        // key as a passthrough field that CCBill echoes back; orders created
        // since that was added are marked and must present it.
        $postedOrderKey = (string) $this->getPostValue( $prefix . 'wc_orderkey' );

        if ( $success && $postedOrderKey !== '' ) {
          if ( ! hash_equals( (string) $order->get_order_key(), $postedOrderKey ) ) {
            $success = false;
            $rejectionReason = __( 'the order key in the notification does not belong to this order.', 'woocommerce-payment-gateway-ccbill' );
          }
        }
        else if ( $success && $order->get_meta( '_ccbill_order_key_bound' ) === 'yes' ) {
          $success = false;
          $rejectionReason = __( 'the notification did not include the order key (wc_orderkey) that was sent to CCBill at checkout.', 'woocommerce-payment-gateway-ccbill' );
        }

        $tCartTotal = -1;
        $tPeriod = -1;
        $formDigest = $this->getPostValue($prefix . 'formDigest');

        if(isset($_POST[$prefix . 'formPrice'])) {
          // Legacy Approval Post.  It echoes the dynamic-pricing fields under
          // their form names; the recurring ones must go into the hash too, or
          // every subscription sale delivered this way mismatches its digest.
          $tCartTotal = $this->getPostValue($prefix . 'formPrice');
          $tPeriod    = $this->getPostValue($prefix . 'formPeriod');

          if ( isset( $_POST[ $prefix . 'formRecurringPrice' ] ) ) {
            $recurringTotal        = $this->getPostValue( $prefix . 'formRecurringPrice' );
            $recurringPeriodInDays = $this->getPostValue( $prefix . 'formRecurringPeriod' );
            if ( isset( $_POST[ $prefix . 'formRebills' ] ) ) {
              $numRebills = $this->getPostValue( $prefix . 'formRebills' );
            }
          }
          $branchNo = 1;
        }
        else if(isset($_POST['billedInitialPrice'])) {
          $tCartTotal = $this->getPostValue('billedInitialPrice');
          $tPeriod    = $this->getPostValue('initialPeriod');
          $tCartTotal            = $this->getPostValue('subscriptionInitialPrice');
          $tPeriod               = $this->getPostValue('initialPeriod');
          $recurringTotal        = $this->getPostValue('subscriptionRecurringPrice');
          $recurringPeriodInDays = $this->getPostValue('recurringPeriod');
          $numRebills            = $this->getPostValue('rebills');
          
          if (isset($_POST['recurringPriceDescription']))
            $priceDescription      = $this->getPostValue('recurringPriceDescription');
          else if ( isset($_POST['priceDescription']) )
            $priceDescription      = $this->getPostValue('priceDescription');
            
          $tCurrencyCode         = $this->getPostValue('subscriptionCurrencyCode');
          $branchNo = 2;
        }
        else if(isset($_POST['initialPrice'])) {
          $tCartTotal            = $this->getPostValue('initialPrice');
          $tPeriod               = $this->getPostValue('initialPeriod');
          $branchNo = 3;
        }
        // $this->logMessage( 'Branch No = ' . $branchNo );
        
        $this->logMessage( 'ccbill | process_ccbill_approval_post 2' );

        // The checkout URL sends currencyCode, and CCBill echoes it back
        // (prefixed on webhooks) - that echo is exactly the value that went
        // into the digest, so prefer it over CCBill's own billed currency.
        if ($tCurrencyCode < 0) {
          $echoedCurrencyCode = $this->getPostValue( $prefix . 'currencyCode' );
          $tCurrencyCode = ( $echoedCurrencyCode !== null && $echoedCurrencyCode !== '' )
              ? $echoedCurrencyCode
              : ( $this->getPostValue('billedCurrencyCode') ?? '' );
        }

        // Posted amounts are untrusted strings.  Under PHP 8 number_format()
        // throws a TypeError on a non-numeric string, so a malformed (or
        // hostile) post would take the handler down with a 500.  Strip
        // thousands separators and cast; a garbage value then simply fails
        // the digest and amount checks below.
        $wCartTotal = '' . number_format( (float) str_replace( ',', '', (string) $tCartTotal ), 2, '.', '' );

        if ($recurringTotal)
          $wRecurringTotal = '' . number_format( (float) str_replace( ',', '', (string) $recurringTotal ), 2, '.', '' );
          
        $this->logMessage( 'ccbill | process_ccbill_approval_post computing hash: $wCartTotal = ' .  $wCartTotal . '; $tPeriod = ' . $tPeriod . '; $wRecurringTotal = ' . $wRecurringTotal . '; $recurringPeriodInDays = ' . $recurringPeriodInDays . '; $numRebills = ' . $numRebills . '; $tCurrencyCode = ' . $tCurrencyCode . '; salt = [REDACTED, length ' . strlen( (string) $this->salt ) . ']');

        $myHash = $this->get_digest($wCartTotal, $tPeriod, $wRecurringTotal, $recurringPeriodInDays, $numRebills, $tCurrencyCode, $this->salt);
        
        $this->logMessage( '$myHash: ' . $myHash );
        $this->logMessage( '$formDigest: ' . $formDigest );

        // Digest policy: a configured Salt makes the digest mandatory.  Salt is
        // required for FlexForms, so it is always set where IPNs are meaningful;
        // there is no separate "require digest" option.  Without a Salt a digest
        // cannot be verified anyway, so fall back to the order-total check.
        $saltConfigured = strlen( trim( (string) $this->salt ) ) > 0;

        if ( ! $success ) {
          // Already rejected by the order-binding checks above; skip the
          // digest evaluation so the first (most specific) reason is reported.
        }
        else if ( $saltConfigured && strlen( (string) $formDigest ) > 0 ) {

          // hash_equals: timing-safe, and strict - PHP's loose != would treat a
          // posted digest of "0" as equal to any computed hash of the form
          // "0e<digits>" (numeric-string comparison), forging past the check.
          if ( ! hash_equals( (string) $myHash, (string) $formDigest ) ) {
            $success = false;
            $retriableRejection = true;
            $rejectionReason = __( 'security digest mismatch - the hash computed from this store\'s settings does not match the one CCBill sent. The most common cause is the Salt in the CCBill plugin settings not matching the salt configured on the CCBill account.', 'woocommerce-payment-gateway-ccbill' );
          }

        }
        else if ( $saltConfigured ) {

          // A Salt is configured, so a post without a digest is rejected outright
          // rather than falling back to the (guessable) order-total comparison.
          $success = false;
          $retriableRejection = true;
          $rejectionReason = __( 'the notification did not include a security digest (formDigest). A Salt is configured in the plugin settings, so every payment notification must carry a valid digest. If this was a legitimate payment, verify the same salt is configured on the CCBill account/form; if digests are not in use at CCBill, clear the Salt setting.', 'woocommerce-payment-gateway-ccbill' );

        }
        else {

          if ( strlen( (string) $formDigest ) > 0 ) {
            // A digest arrived but there is no Salt to verify it with - do not
            // compare against a hash computed from an empty salt (guaranteed
            // false rejection of a legitimate payment).
            $this->logMessage( 'ccbill | process_ccbill_approval_post | a formDigest was received but no Salt is configured, so it cannot be verified.  Falling back to order-total verification.  Set the Salt in the plugin settings to enable full verification.' );
          }

          // Without a verifiable digest there is nothing cryptographic to
          // check; the order-total comparison below is the only verification.
          // No DataLink involvement: this check is local.

        }// end if/else

        // Always compare the posted amount against the ORDER's total, digest or
        // not.  The digest proves the price was one this store generated, not
        // that it was generated for THIS order.  Floats, with commas stripped,
        // so locale formatting ("1,000.00") cannot false-reject.  The initial
        // price sent at checkout is the order total, so a legitimate post always
        // matches, including $0.00 free-trial orders.
        if ( $success ) {

          $postedTotal        = (float) str_replace( ',', '', (string) $tCartTotal );
          $expectedOrderTotal = (float) $order->get_total();

          if ( abs( $postedTotal - $expectedOrderTotal ) >= 0.005 ) {

             $success = false;
             $retriableRejection = true;
             $rejectionReason = sprintf(
                 /* translators: 1: amount posted by CCBill, 2: the order total */
                 __( 'amount mismatch - the posted amount "%1$s" does not match the order total "%2$s".', 'woocommerce-payment-gateway-ccbill' ),
                 $tCartTotal,
                 $expectedOrderTotal
             );

             if ( ! $saltConfigured ) {
                 $rejectionReason .= ' ' . __( 'No security digest was available to verify against instead; configuring the Salt on both the CCBill account and in the plugin settings enables full verification.', 'woocommerce-payment-gateway-ccbill' );
             }

          }// end if
        }

        // A genuine sale always carries a CCBill ID this store has not seen.
        // One already recorded on another order is a replay of that sale.
        if ( $success && ! $orderAlreadyPaid && $this->ccbill_subscription_already_recorded( $txId, $order->get_id() ) ) {
          $success = false;
          $rejectionReason = sprintf(
              /* translators: %s: CCBill transaction ID */
              __( 'the CCBill transaction ID "%s" is already recorded on another order.', 'woocommerce-payment-gateway-ccbill' ),
              $txId
          );
        }

      }// end if order number was found in arguments

      if( $success == true )
      {        
        $this->logMessage( 'ccbill | process_ccbill_approval_post | success is true' );

        // Idempotency: a verified repeat (CCBill redelivery, or the legacy
        // Approval Post and the webhook both arriving) for an order that is
        // already paid must not touch it - payment_complete() would be a no-op,
        // but the meta writes below would still overwrite the stored CCBill IDs
        // on the order and its subscription.  Acknowledge so CCBill stops.
        if ( $orderAlreadyPaid ) {
          $this->logMessage( 'ccbill | process_ccbill_approval_post | order ' . $orderNumber . ' is already paid (status ' . $order->get_status() . '); acknowledging the repeat notification without action.' );
          wp_die('Success', 'Success', array( 'response' => 200 ) );
        }

        $orderNoteText = 'CCBill payment completed.';
        $customerNoteText = null;
        
        if ($recurringTotal && $recurringTotal != '0.00') {
          $orderNoteText .= '  A subscription was created: ' . $priceDescription
                          . ' The subscription ID is the transaction ID.';          
        }
        
        $customerNoteText = 'CCBill Subscription ID: ' . $txId;
          
        $orderNoteText .= '  CCBill Transaction ID: ' . $txId;

        // An earlier notification for this sale may have been rejected (for
        // example the legacy Approval Post arriving alongside the webhook);
        // its note stays in the history, so say that this one supersedes it.
        $earlierRejection = $order->get_meta( '_ccbill_ipn_rejected' );
        if ( ! empty( $earlierRejection ) ) {
          $order->add_order_note( __( 'A verified CCBill payment notification has been received for this order. The rejection noted earlier was for a different, unverifiable notification of the same sale and is superseded.', 'woocommerce-payment-gateway-ccbill' ) );
        }

        if ( $this->debug == true )
          $order->add_order_note( __( $orderNoteText, 'woocommerce-payment-gateway-ccbill' ) );
        
        if ($customerNoteText)
        {
           $order->add_order_note( __( $customerNoteText, 'woocommerce-payment-gateway-ccbill' ), 1 );
        }
        
        $this->logMessage( 'ccbill | saving CCBill subscription ID ' . $txId . ' to order: ' . $orderNumber );
        
        $order->update_meta_data( '_ccbill_transaction_id', $txId );
        $order->update_meta_data( '_ccbill_subscription_id', $txId );
        $order->delete_meta_data( '_ccbill_ipn_rejected' );
        $order->save();
        
        // Add the subscription ID to the subscription as well
        
        $subscriptions = [];
        
        if (function_exists('wcs_get_subscriptions_for_order')) {
          $subscriptions = wcs_get_subscriptions_for_order( $orderNumber );
        }
        
        if ( count( array_values( $subscriptions ) ) > 0  ) {
            foreach ( array_values( $subscriptions ) as $subscription ) {
              
                $this->logMessage( 'saving the CCBill subscription ID ' . $txId  . ' with the woo subscription ' . $subscription->get_id() );

                $subscription->update_meta_data( '_ccbill_subscription_id', $txId );
                // The meta key is underscore-prefixed (hidden in admin), so also
                // leave the ID where an admin can see it.
                $subscription->add_order_note( sprintf(
                    /* translators: %s: CCBill subscription ID */
                    __( 'CCBill subscription ID: %s', 'woocommerce-payment-gateway-ccbill' ),
                    $txId
                ) );
                $subscription->save();
            }
        }
        
        $this->logMessage( 'ccbill | process_ccbill_approval_post | marking payment as complete' );
        
        $order->payment_complete();
        
        // Mark the order as complete if it contains only virtual products
        if ($this->markVirtualOrdersCompleteWhenPaid && $this->order_contains_only_virtual_products( $orderNumber ))
           $order->update_status( 'completed' );
        
        wp_die('Success', 'Success', array( 'response' => 200 ) );
      }
      else{

        if ( empty( $rejectionReason ) ) {
            $rejectionReason = empty( $txId )
                ? __( 'the notification did not include a transaction or subscription ID (this can be a declined transaction or a malformed post).', 'woocommerce-payment-gateway-ccbill' )
                : __( 'the notification failed validation.', 'woocommerce-payment-gateway-ccbill' );
        }

        $this->logMessage( 'ccbill | process_ccbill_approval_post | REJECTED for order ' . $orderNumber . ': ' . $rejectionReason );

        // A rejected payment notification is otherwise invisible: the order just
        // sits in "Pending payment" with no explanation.  Leave the diagnosis on
        // the order itself.  CCBill retries failed posts, so record each distinct
        // reason only once rather than once per retry.
        if ( $orderNumber > 0 ) {

            $rejectedOrder = wc_get_order( $orderNumber );

            // A paid order needs no "has NOT been marked as paid" note: the
            // rejected post is a duplicate or a forgery, and the log has it.
            if ( $rejectedOrder && ! $rejectedOrder->is_paid() && $rejectedOrder->get_meta( '_ccbill_ipn_rejected' ) !== $rejectionReason ) {

                $rejectedOrder->add_order_note( sprintf(
                    /* translators: %s: reason the payment notification was rejected */
                    __( 'CCBill payment notification received but REJECTED: %s The order has NOT been marked as paid. If CCBill shows a successful charge for this order, correct the cause and ask CCBill support to resend the notification, or mark the order as paid manually.', 'woocommerce-payment-gateway-ccbill' ),
                    $rejectionReason
                ) );
                $rejectedOrder->update_meta_data( '_ccbill_ipn_rejected', $rejectionReason );
                $rejectedOrder->save();
            }
        }

        if ( $retriableRejection ) {
            $this->logMessage( 'ccbill | process_ccbill_approval_post | responding 400 so CCBill can redeliver this notification once the configuration is corrected.' );
            wp_die('Failure: notification could not be verified', 'Failure', array( 'response' => 400 ) );
        }

        wp_die('Failure', 'Failure', array( 'response' => 200 ) );
      }// end if/else

    }// end process_ccbill_approval_post
    
    function getPostValue($keyName) {
      if ( isset( $_POST[ $keyName ] ) ) {
        return sanitize_text_field( $_POST[ $keyName ] );
      }      
      return null;
    }
    
    function getCleanStringValue( $inputValue ) {
      if ( !isset( $inputValue ) )
          return '';      
      return sanitize_text_field( trim( (string) $inputValue ) );
    }
    
    function process_ccbill_rebill_post() {
      
      $this->logMessage( 'ccbill | process_ccbill_rebill_post | Rebill post hit.  Input values: ' );
      
      $this->log_input_values();
      
      $orderNumber = -1;    
      $ccbillTransactionId = $this->getPostValue('transactionId');
      $ccbillSubscriptionId = $this->getPostValue('subscriptionId');   
      $ccbillTransactionTimestamp = $this->getPostValue('timestamp');  
      $billedAmount = $this->getPostValue('billedAmount');     
      $billedCurrency = $this->getPostValue('billedCurrency');  
      $billedCurrencyCode = $this->getPostValue('billedCurrencyCode');     
      $accountingAmount = $this->getPostValue('accountingAmount');     
      $renewalDate = $this->getPostValue('renewalDate');      
      $nextRenewalDate = $this->getPostValue('nextRenewalDate');    
      $cardType = $this->getPostValue('cardType');     
      $cardSubType = $this->getPostValue('cardSubType');    
      $paymentType = $this->getPostValue('paymentType');    
      $last4 = $this->getPostValue('last4');    
      $expDate = $this->getPostValue('expDate');
      $accountingCurrency = $this->getPostValue('accountingCurrency');

      // CCBill lets a customer pay in a currency other than the store's.  The
      // billed* fields are then the customer-side figures (EUR on a USD store)
      // and the accounting* fields are the settlement in the merchant's
      // currency.  Record the accounting figures; fall back to billed only
      // when CCBill omits them.
      $settledAmount   = ( $accountingAmount !== null && $accountingAmount !== '' ) ? $accountingAmount : $billedAmount;
      $settledCurrency = ! empty( $accountingCurrency ) ? $accountingCurrency : $billedCurrency;
      $wooCurrency     = strtoupper( ! empty( $settledCurrency ) ? $settledCurrency : get_woocommerce_currency() );
      $success = !( empty($ccbillTransactionId) || empty($ccbillSubscriptionId) );

      $this->logMessage( 'ccbill | process_ccbill_rebill_post | ccbillTransactionId = ' . $ccbillTransactionId . '; ccbillSubscriptionId = ' . $ccbillSubscriptionId . '; billed = ' . $billedAmount . ' ' . $billedCurrency . '; accounting = ' . $accountingAmount . ' ' . $accountingCurrency . '; recording ' . $settledAmount . ' ' . $wooCurrency . '; $success = ' . $success );
      
      if ( $success != true )
      {
        $this->logMessage( 'ccbill | process_ccbill_rebill_post | Success is false.  Exiting.');
        wp_die('Failure', 'Failure', array( 'response' => 200 ) );
      }
      
      // Get any existing orders with the same transaction ID, indicating the renewal has already been processed
      $existingOrders = wc_get_orders([
          'limit'        => 1,
          'type'         => 'shop_order',
          'status'       => array_keys( wc_get_order_statuses() ),
          'meta_key'     => '_ccbill_transaction_id',
          'meta_value'   => $ccbillTransactionId,
          'return'       => 'ids',
      ]);
      
      // If an existing renewal order is found, return an error
      if ( ! empty( $existingOrders ) ) {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | existing order found for transaction ID ' . $ccbillTransactionId . ': ' . $existingOrders[0] . '; This renewal has already been processed.  Exiting.' );
          status_header( 200 );
          echo 'Already processed';
          return;
      }
      
      // A rebill can only relate to a WooSubscriptions subscription.  Without the
      // plugin there is nothing to update - acknowledge so CCBill does not retry.
      if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | WooCommerce Subscriptions is not active; cannot process a rebill post.  Exiting.' );
          status_header( 200 );
          echo 'subscriptions not supported on this store';
          return;
      }

      $this->logMessage( 'ccbill | process_ccbill_rebill_post | Attempting to locate a subscription by direct meta data for ' . $ccbillSubscriptionId );

      $subscriptions = wcs_get_subscriptions([
          'subscriptions_per_page' => 1,
          'subscription_status'    => 'any',
          'meta_query'             => [[
              'key'   => '_ccbill_subscription_id',
              'value' => $ccbillSubscriptionId,
          ]],
          'return'                 => 'objects',
      ]);
      
      if ( empty( $subscriptions )) {
        $this->logMessage( 'ccbill | process_ccbill_rebill_post | no subscriptions were found by direct meta data' );
      }
      else {
        $this->logMessage( 'ccbill | process_ccbill_rebill_post | ' . count( $subscriptions ) . ' subscriptions were found by direct meta data' );
      }      
        
      if ( empty( $subscriptions ) )
      {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | subscription not found by direct meta data.  Attempting to locate subscription from its parent order.' );
          
          // An order where the transaction ID matches the subscription ID is the first order for the subscription
          $subscriptionOrders = wc_get_orders([
              'limit'        => 1,
              'type'         => 'shop_order',
              'status'       => array_keys( wc_get_order_statuses() ),
              'meta_key'     => '_ccbill_subscription_id',
              'meta_value'   => $ccbillSubscriptionId,
              'orderby'      => 'ID',
              'order'        => 'ASC',
              'return'       => 'ids',
          ]);
          
          if ( empty( $subscriptionOrders ) )
          {
            $this->logMessage( 'ccbill | process_ccbill_rebill_post | no matching orders were found.' );
          } 
          else
          {
            $this->logMessage( 'ccbill | process_ccbill_rebill_post | ' . count( $subscriptionOrders ) . ' matching orders were found' );
            
            $subscriptions = wcs_get_subscriptions_for_order( $subscriptionOrders[0], array( 'order_type' => 'any' ) );
            
            $this->logMessage( 'ccbill | process_ccbill_rebill_post | ' . count( $subscriptions ) . ' found for order ' . $subscriptionOrders[0] );
          }  
          
      }
      
      $subscription = $subscriptions ? reset( $subscriptions ) : null;

      if ( ! $subscription instanceof WC_Subscription ) {
          status_header( 404 );
          echo 'subscription not found';
          return;
      }

      // A rebill should never arrive for a subscription we suspended, because suspending
      // cancels it at CCBill.  If one does, CCBill has taken money we did not intend to
      // collect -- refund it and leave the subscription suspended rather than reactivating.
      if ( $subscription->get_meta( '_ccbill_prev_subscription_id' ) ) {

          // DataLink's refundTransaction is keyed by SUBSCRIPTION ID and refunds
          // that subscription's most recent transaction - which is this rebill.
          // Use the ID stored on our subscription, never a value from the post,
          // so a forged notification cannot steer the refund elsewhere.
          $storedCcbillSubscriptionId = $subscription->get_meta( '_ccbill_subscription_id' );

          $this->logMessage( 'ccbill | process_ccbill_rebill_post | Rebill received for suspended subscription ' . $subscription->get_id() . ' (status ' . $subscription->get_status() . ', CCBill subscription ' . $storedCcbillSubscriptionId . ', posted transaction ' . $ccbillTransactionId . ').  Attempting refund of its latest transaction.' );

          $refunded = ! empty( $storedCcbillSubscriptionId ) && $this->refundCCBillTransaction( $storedCcbillSubscriptionId );

          $subscription->add_order_note( sprintf(
              /* translators: 1: CCBill transaction ID, 2: refund outcome */
              __( 'CCBill billed this suspended subscription (transaction %1$s). Automatic refund %2$s. The subscription remains On hold.', 'woocommerce-payment-gateway-ccbill' ),
              $ccbillTransactionId,
              $refunded ? __( 'succeeded', 'woocommerce-payment-gateway-ccbill' ) : __( 'FAILED - refund this transaction manually in the CCBill admin', 'woocommerce-payment-gateway-ccbill' )
          ) );
          $subscription->save();

          status_header( 200 );
          echo $refunded ? 'rebill for suspended subscription refunded' : 'rebill for suspended subscription; refund failed';
          return;
      }

      // A notification carrying this store's IPN token is authenticated: only
      // CCBill holds the tokenized URL.  It is acted on without asking DataLink,
      // whose status lookup has been seen answering "no record" for a live
      // subscription (2026-12-28) - and CCBill does not resend a notification
      // we refuse, so a failed lookup would lose the renewal for good.
      //
      // Without the token nothing in the post proves who sent it, so the
      // rebill is verified with CCBill via DataLink before recording money.
      // Without credentials it cannot be verified and is not acted on - in
      // advanced mode the plugin initiates renewals itself, so an incoming
      // rebill post is anomalous anyway.
      if ( $this->ipn_token_valid ) {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | notification authenticated by the IPN token; DataLink verification not required.' );
      }

      if ( ! $this->ipn_token_valid && ! $this->hasDatalinkCredentials() ) {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | REJECTED: DataLink credentials are not configured, so this rebill cannot be verified.' );
          $this->record_ipn_rejection( $subscription, __( 'renewal could not be verified: the notification did not carry the IPN security token and DataLink credentials are not configured. The renewal has NOT been recorded. Set the Webhook URL at CCBill to the tokenized URL shown in the plugin settings, and configure the DataLink credentials (FlexForms subscriptions require DataLink).', 'woocommerce-payment-gateway-ccbill' ) );
          // Fixable by the merchant - answer non-200 so CCBill can redeliver
          // once the credentials are entered.
          status_header( 400 );
          echo 'rebill cannot be verified without DataLink';
          return;
      }

      // Verify against the ID stored on our subscription.  A subscription found
      // through its parent order has none yet; the posted ID matched that
      // order's own record, so use it and store it for next time.
      $storedCcbillSubscriptionId = $subscription->get_meta( '_ccbill_subscription_id' );
      if ( empty( $storedCcbillSubscriptionId ) ) {
          $storedCcbillSubscriptionId = $ccbillSubscriptionId;
          $subscription->update_meta_data( '_ccbill_subscription_id', $ccbillSubscriptionId );
          $subscription->save();
      }

      // A rebill is valid for a subscription cancelled after it was billed, so
      // a cancel date alone does not make it inactive here.
      $remoteStatus = $this->ipn_token_valid
          ? 'active'
          : $this->getCCBillSubscriptionStatusById( $storedCcbillSubscriptionId, false );

      // No answer is not the same as "inactive": wrong DataLink credentials or
      // a server IP that is not authorised for DataLink both end up here.
      if ( $remoteStatus === 'unknown' ) {
        $this->logMessage( 'ccbill | process_ccbill_rebill_post | REJECTED: DataLink did not return a status for CCBill subscription ' . $storedCcbillSubscriptionId . ', so this rebill cannot be verified.' );
        $this->record_ipn_rejection( $subscription, __( 'renewal could not be verified: the notification did not carry the IPN security token, and CCBill DataLink did not return a status for this subscription. The renewal has NOT been recorded. Set the Webhook URL at CCBill to the tokenized URL shown in the plugin settings so renewals no longer depend on DataLink. Otherwise check the DataLink username and password in the plugin settings, and that this server\'s IP address is authorised for DataLink in the CCBill admin.', 'woocommerce-payment-gateway-ccbill' ) );
        status_header( 400 );
        echo 'rebill cannot be verified: no DataLink status';
        return;
      }

      if ( $remoteStatus !== 'active' ) {
        $this->logMessage( 'ccbill | process_ccbill_rebill_post | REJECTED: CCBill reports this subscription is not active.' );
        $this->record_ipn_rejection( $subscription, __( 'renewal rejected: CCBill reports this subscription is not active. The renewal has NOT been recorded.', 'woocommerce-payment-gateway-ccbill' ) );
        status_header( 404 );
        echo 'remote subscription is not active';
        return;
      }

      // The notification carries two amounts: what the customer was billed and
      // what the merchant is settled (accounting).  Either can be in a currency
      // other than the store's - a customer paying in EUR on a USD store, or a
      // EUR store whose CCBill account settles in USD - so record whichever
      // pair is in the subscription's own currency.
      $subscriptionCurrency = strtoupper( (string) $subscription->get_currency() );
      $postedBilledCurrency     = strtoupper( (string) $billedCurrency );
      $postedAccountingCurrency = strtoupper( (string) $accountingCurrency );

      if ( $postedBilledCurrency === $subscriptionCurrency && $billedAmount !== null && $billedAmount !== '' ) {
          $settledAmount = $billedAmount;
          $wooCurrency   = $subscriptionCurrency;
      } elseif ( $postedAccountingCurrency === $subscriptionCurrency && $accountingAmount !== null && $accountingAmount !== '' ) {
          $settledAmount = $accountingAmount;
          $wooCurrency   = $subscriptionCurrency;
      }

      $this->logMessage( 'ccbill | process_ccbill_rebill_post | subscription currency ' . $subscriptionCurrency . '; recording ' . $settledAmount . ' ' . $wooCurrency );

      // Neither amount is in the subscription's currency - reject.
      if ( $wooCurrency !== $subscriptionCurrency ) {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | REJECTED: neither the billed currency (' . $postedBilledCurrency . ') nor the accounting currency (' . $postedAccountingCurrency . ') matches subscription currency ' . $subscriptionCurrency . '.' );
          $this->record_ipn_rejection( $subscription, sprintf(
              /* translators: 1: currency the customer was billed in, 2: CCBill accounting currency, 3: the subscription currency */
              __( 'renewal rejected: neither the billed currency "%1$s" nor the CCBill accounting currency "%2$s" matches the subscription currency "%3$s". The renewal has NOT been recorded.', 'woocommerce-payment-gateway-ccbill' ),
              $postedBilledCurrency,
              $postedAccountingCurrency,
              $subscriptionCurrency
          ) );
          status_header( 200 );
          echo 'currency mismatch';
          return;
      }

      // Amounts CAN legitimately differ (prorations, discounts) - log only.
      if ( abs( (float) $settledAmount - (float) $subscription->get_total() ) >= 0.005 ) {
         $this->logMessage( 'ccbill | process_ccbill_rebill_post | A subscription was found, but the total does not match the expected value.  settled amount: ' . $settledAmount . ' ' . $wooCurrency . '; subscription total: ' . $subscription->get_total() . ';' );
      }
      
      $this->logMessage( 'ccbill | process_ccbill_rebill_post | Looking for existing renewal orders...' );
      
      // Find a pending renewal order for this subscription if one exists
      $renewalOrder = null;      
      $renewalOrders = $subscription->get_related_orders( 'all', 'renewal' );
      
      foreach ( $renewalOrders as $renewalOrderId ) {
          $order = wc_get_order( $renewalOrderId );
          
          if ( $order && in_array( $order->get_status(), [ 'pending', 'failed', 'on-hold' ], true ) && abs( (float) $order->get_total() - (float) $settledAmount ) < 0.005 ) {
              $renewalOrder = $order;              
              
              $this->logMessage( 'ccbill | process_ccbill_rebill_post | Existing renewal order found: ' . $renewalOrderId );
              
              break;
          }
      }
      
      // If no renewal order exists, create one
      if ( ! $renewalOrder ) {

         $this->logMessage( 'ccbill | process_ccbill_rebill_post | An existing renewal order was not found.  Createing a new one...' );

          // wcs_create_renewal_order() internally moves the subscription to on-hold.
          // If the subscription is already on-hold (e.g. a prior scheduled-payment
          // attempt failed and CCBill rebilled anyway), that transition throws
          // "Pending renewal order was not created..." — fall back to the most
          // recent renewal order on this subscription so we can still mark it paid.
          try {
              $renewalOrder = wcs_create_renewal_order( $subscription );
          } catch ( Exception $ex ) {
              $this->logMessage( 'ccbill | process_ccbill_rebill_post | wcs_create_renewal_order threw: ' . $ex->getMessage() . '. Falling back to the most recent renewal order.' );
              $renewalOrder = null;
              foreach ( $renewalOrders as $candidateId ) {
                  $candidate = wc_get_order( $candidateId );
                  if ( $candidate && ( ! $renewalOrder || $candidate->get_date_created() > $renewalOrder->get_date_created() ) ) {
                      $renewalOrder = $candidate;
                  }
              }
              if ( ! $renewalOrder ) {
                  $this->logMessage( 'ccbill | process_ccbill_rebill_post | No fallback renewal order available.  Exiting.' );
                  status_header( 500 );
                  echo 'failed to create renewal order and no existing renewal order available';
                  return;
              }
              $this->logMessage( 'ccbill | process_ccbill_rebill_post | Falling back to renewal order ' . $renewalOrder->get_id() );
          }

          if ( is_wp_error( $renewalOrder ) ) {
            $this->logMessage( 'ccbill | process_ccbill_rebill_post | An error occurred while creating a renewal order.  Exiting.' );
              // fail so we can retry later
              status_header( 500 );
              echo 'failed to create renewal order: ' . $renewalOrder->get_error_message();
              return;
          }
          // Ensure the amount matches what the PSP charged (handles proration/discounts)
          $renewalOrder->set_currency( $wooCurrency );
          $renewalOrder->set_total( $settledAmount );
          $renewalOrder->save();

          $this->logMessage( 'ccbill | process_ccbill_rebill_post | Renewal order created: ' . $renewalOrder->get_id() );
      }
      
      // Record the payment on the renewal order
      $this->logMessage( 'ccbill | process_ccbill_rebill_post | Recording payment...' );
      $renewalOrder->update_meta_data( '_ccbill_subscription_id', $ccbillSubscriptionId );
      $renewalOrder->update_meta_data( '_ccbill_transaction_id', $ccbillTransactionId );
      $renewalOrder->set_transaction_id( $ccbillTransactionId );
      $renewalNote = sprintf(
            /* translators: 1: amount, 2: currency, 3: CCBill transaction ID */
            __( 'Renewal paid via CCBill. Amount: %1$s %2$s. CCBill transaction ID: %3$s', 'woocommerce-payment-gateway-ccbill' ),
            $settledAmount,
            $wooCurrency,
            $ccbillTransactionId
      );
      if ( ! empty( $billedCurrency ) && strtoupper( $billedCurrency ) !== $wooCurrency && $billedAmount !== null && $billedAmount !== '' ) {
          $renewalNote .= ' ' . sprintf(
                /* translators: 1: amount the customer was billed, 2: the currency they were billed in */
                __( '(customer billed %1$s %2$s)', 'woocommerce-payment-gateway-ccbill' ),
                $billedAmount,
                strtoupper( $billedCurrency )
          );
      }
      $renewalOrder->add_order_note( $renewalNote );
      $renewalOrder->payment_complete( $ccbillTransactionId ); // <-- moves sub forward & sets dates
      $renewalOrder->save();
      
      if ($this->markVirtualOrdersCompleteWhenPaid && $this->order_contains_only_virtual_products( $renewalOrder->get_id() ))
        $renewalOrder->update_status( 'completed' );
      
      $this->logMessage( 'ccbill | process_ccbill_rebill_post | A payment of ' . $settledAmount . ' ' . $wooCurrency . ' was recorded.' );

      // A successful, verified rebill supersedes any earlier rejection marker.
      if ( $subscription->get_meta( '_ccbill_ipn_rejected' ) ) {
          $subscription->delete_meta_data( '_ccbill_ipn_rejected' );
          $subscription->save();
      }
      
      // Sync the next billing date
      if ( ! empty( $nextRenewalDate ) ) {
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | Syncing the next billing date...' );
          
          // Get the time of the last transaction, since it will be used for the next.
          // The timestamp is not part of the $success gate, so it may be absent.
          $timestampParts = explode( ' ', (string) $ccbillTransactionTimestamp );
          $timestampTime  = isset( $timestampParts[1] ) ? $timestampParts[1] : '00:00:00';
          
          // Add the time to the next renewal date
          $nextDateTimesString = $nextRenewalDate . ' ' . $timestampTime;
          
          // Create a timezone for AZ (GMT -7)
          $azTimeZone = new DateTimeZone(sprintf("%+03d:00", -7));
          
          // Create DateTime object in the AZ timezone
          $nextDateTime = new DateTime($nextDateTimesString, $azTimeZone);
          
          // Convert the next date/time to UTC
          $nextDateTime->setTimezone(new DateTimeZone("UTC"));
          
          // Get the formatted UTC value
          $formattedNextDateTime = $nextDateTime->format("Y-m-d H:i:s");
          
          $this->logMessage( 'ccbill | process_ccbill_rebill_post | ccbillTransactionTimestamp = ' . $timestampTime . '; nextDateTimesString = ' . $nextDateTimesString . '; formattedNextDateTime = ' . $formattedNextDateTime );
          
          // Append the current hours/minutes/seconds to the renewal date
          $nextTime = strtotime( $formattedNextDateTime );
          // $nextTime = strtotime( $nextRenewalDate . ' ' . gmdate("H:i:s") );
          if ( $nextTime ) {
              $phpDate = gmdate( 'Y-m-d H:i:s', $nextTime );
              $subscription->update_dates( [ 'next_payment' => $phpDate ] );
              $subscription->add_order_note( 'Next payment date synced from CCBill: ' . $phpDate );
              $subscription->save();
              $this->logMessage( 'ccbill | process_ccbill_rebill_post | Next billing date synced. nextRenewalDate: ' . $nextRenewalDate . '; phpDate: ' . $phpDate );
          }
      }
      
      $this->logMessage( 'ccbill | process_ccbill_rebill_post | Completed successfully.  Exiting.' );
      
      wp_die('Success', 'Success', array( 'response' => 200 ) );
      
    }
    
    function process_ccbill_cancellation_post() {
      $this->logMessage( 'ccbill | process_ccbill_cancellation_post | Cancellation post hit' );
      
      $this->log_input_values();
      
      $orderNumber = -1;    
      $transactionId = $this->getPostValue('transactionId'); // Chargeback, Return, Refund, Void
      $subscriptionId = $this->getPostValue('subscriptionId'); // All
      $timestamp = $this->getPostValue('timestamp'); // All
      $clientAccnum = $this->getPostValue('clientAccnum'); // All
      $clientSubacc = $this->getPostValue('clientSubacc'); // All
      $reason = $this->getPostValue('reason'); // Cancellation, Chargeback, Return, Refund, Void
      $source = $this->getPostValue('source'); // Cancellation
      $amount = $this->getPostValue('amount'); // Chargeback, Return, Refund, Void
      $currency = $this->getPostValue('currency'); // Chargeback, Return, Refund, Void
      $currencyCode = $this->getPostValue('currencyCode'); // Chargeback, Return, Refund, Void
      $wooCurrency = strtoupper( ! empty( $currency ) ? $currency : get_woocommerce_currency() );
      $success = !empty($subscriptionId);
      
      $this->logMessage( 'ccbill | process_ccbill_cancellation_post | ccbillTransactionId = ' . $transactionId . '; ccbillSubscriptionId = ' . $subscriptionId . '; wooCurrency = ' . $wooCurrency . '; $success = ' . $success );
      
      if ( $success != true )
      {
        $this->logMessage( 'ccbill | process_ccbill_cancellation_post | Success is false.  Exiting.');
        wp_die('Failure', 'Failure', array( 'response' => 200 ) );
      }
      
      // A cancellation can only relate to a WooSubscriptions subscription.  Without
      // the plugin there is nothing to update - acknowledge so CCBill does not retry.
      if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | WooCommerce Subscriptions is not active; cannot process a cancellation post.  Exiting.' );
          status_header( 200 );
          echo 'subscriptions not supported on this store';
          return;
      }

      // Get any existing orders with the same transaction ID, indicating the renewal has already been processed
      $subscriptions = wcs_get_subscriptions([
          'subscriptions_per_page' => 1,
          'subscription_status'    => 'any',
          'meta_query'             => [[
              'key'   => '_ccbill_subscription_id',
              'value' => $subscriptionId,
          ]],
          'return'                 => 'objects',
      ]);
      
      if ( empty( $subscriptions )) {
        $this->logMessage( 'ccbill | process_ccbill_cancellation_post | no subscriptions were found by direct meta data.  Exiting.' );
        status_header( 404 ); echo 'subscription not found'; return;
      }
      
      $this->logMessage( 'ccbill | process_ccbill_cancellation_post | ' . count( $subscriptions ) . ' subscriptions were found by direct meta data.' );
        
      $this->logMessage( 'ccbill | process_ccbill_cancellation_post | JSON subscriptions: ' . json_encode( $subscriptions ) . ' subscriptions.' );
      
      $subscription = $subscriptions ? reset( $subscriptions ) : null;

      if ( ! $subscription instanceof WC_Subscription ) {
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | subscription not found.  Exiting.' );
            status_header( 404 );
            echo 'subscription not found';
            return;
       }

       // Keyed to the SUBSCRIPTION, not the store's current integration mode: a
       // store may run Advanced today while legacy FlexForms subscriptions keep
       // billing at CCBill.  An advanced-driven subscription carries a stored
       // payment token and is renewed by this plugin; its CCBill charge records
       // expire naturally at the end of each paid-through period, so acting on
       // their Cancellation/Expiration posts would cancel subscriptions that are
       // alive and well.  A FlexForms subscription (no stored token) is billed by
       // CCBill itself, so its cancellation posts are real and processed below.
       if ( $subscription->get_meta( '_ccbill_payment_token' ) ) {
           $this->logMessage( 'ccbill | process_ccbill_cancellation_post | subscription ' . $subscription->get_id() . ' is advanced-driven (stored payment token): cancellation/expiration posts are acknowledged without local action.' );
           status_header( 200 );
           echo 'acknowledged (advanced-driven subscription - no local action)';
           return;
       }

       // When we suspend a subscription we cancel it at CCBill, so CCBill echoes a
       // cancellation IPN back to us.  That is our own doing -- acknowledge it without
       // moving the subscription out of On hold.
       if ( $subscription->get_meta( '_ccbill_prev_subscription_id' ) ) {
           $this->logMessage( 'ccbill | process_ccbill_cancellation_post | cancellation is the result of a suspend initiated here for subscription ' . $subscription->get_id() . '.  Leaving status unchanged.' );
           status_header( 200 );
           echo 'OK (suspend acknowledged)';
           return;
       }

       // Verify with CCBill before cancelling locally.  A cancellation post for a
       // subscription DataLink still reports as active is either forged or racing
       // CCBill's own state propagation; a non-200 response makes CCBill retry, so
       // a genuine race self-heals on a later attempt.  Without DataLink
       // credentials (a misconfigured FlexForms-subscriptions store) the
       // cancellation proceeds unverified, preserving pre-existing behavior.
       //
       // A notification carrying the IPN token is already authenticated and is
       // acted on directly: DataLink's status lookup can fail for a live
       // subscription, and CCBill does not resend a notification we defer.
       if ( $this->ipn_token_valid ) {
           $this->logMessage( 'ccbill | process_ccbill_cancellation_post | notification authenticated by the IPN token; DataLink verification not required.' );
       }
       else if ( $this->hasDatalinkCredentials() ) {

           $remoteStatus = $this->getCCBillSubscriptionStatus( $subscription );

           if ( $remoteStatus !== 'inactive' ) {
               $this->logMessage( 'ccbill | process_ccbill_cancellation_post | DEFERRED: DataLink reports status "' . $remoteStatus . '" for subscription ' . $subscription->get_id() . '; cannot confirm the cancellation.  Responding non-200 so CCBill retries.' );
               status_header( 409 );
               echo 'cancellation not confirmed by DataLink; retry later';
               return;
           }
       }
       else {
           $this->logMessage( 'ccbill | process_ccbill_cancellation_post | DataLink credentials are not configured; proceeding without remote verification.' );
       }

       // Set Sync property so other processes know we're updating the subscription
       $this->logMessage( 'ccbill | process_ccbill_cancellation_post | setting sync flag in subscription meta data');
       $subscription->update_meta_data( '_ccbill_syncing', 1 );
       $subscription->save();
       
      if ( count( $subscriptions ) > 0 ) {
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | first subscription ID: ' . $subscription->get_id() );
      }
      
      if ( ! $subscription instanceof WC_Subscription ) {
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | An error occurred while retrieving the subscription.  Subscription not found.' );
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | removing sync flag from subscription meta data');
          $subscription->delete_meta_data( '_ccbill_syncing', 1 );
          $subscription->save();
           
          status_header( 404 ); echo 'subscription not found'; return;
      }
      
      // If already cancelled, return success.  'pending-cancel' is the status
      // WooCommerce Subscriptions gives a subscription cancelled by the customer
      // or an admin: billing has stopped but the paid-for period is still
      // running, and WooCommerce Subscriptions ends it itself when that period
      // is over.  The cancellation we sent to CCBill comes straight back here
      // as a notification, and must not cut that period short.
      $status = $subscription->get_status(); // 'active', 'on-hold', 'cancelled', 'pending-cancel', etc.
      if ( in_array( $status, [ 'cancelled', 'pending-cancel', 'expired' ], true ) ) {
          if ( $transactionId ) {
              $subscription->update_meta_data( '_ccbill_cancel_transaction', $transactionId );
              $subscription->save();
          }
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | removing sync flag from subscription meta data');
          $subscription->delete_meta_data( '_ccbill_syncing', 1 );
          $subscription->save();
          status_header( 200 ); echo 'OK (already cancelled)'; return;
      }
      
      // A Cancellation means CCBill has stopped billing, not that the period
      // the customer already paid for is over - CCBill sends an Expiration for
      // that.  So a cancellation made at CCBill is treated like one made in
      // the store: Pending Cancellation until the end of the paid period.
      $eventType = '';
      foreach ( array( 'EventType', 'eventType', 'Action' ) as $eventKey ) {
          if ( isset( $_REQUEST[ $eventKey ] ) ) {
              $eventType = sanitize_text_field( $_REQUEST[ $eventKey ] );
              break;
          }
      }
      $isExpiration = stripos( $eventType, 'Expiration' ) !== false;

      if ( ! $isExpiration && $subscription->can_be_updated_to( 'pending-cancel' ) ) {
          $subscription->update_status(
              'pending-cancel',
              __( 'Cancellation received from CCBill: billing has been cancelled at CCBill. The subscription stays available until the end of the period already paid for.', 'woocommerce-payment-gateway-ccbill' ),
              true
          );
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | subscription ' . $subscription->get_id() . ' set to pending-cancel; removing sync flag from subscription meta data');
          $subscription->delete_meta_data( '_ccbill_syncing', 1 );
          $subscription->save();
          return true; // Cancellation recorded; access runs to the end of the paid period
      } else if ( $subscription->can_be_updated_to( 'cancelled' ) ) {
          $subscription->update_status(
              'cancelled',
              __( 'Cancellation received from CCBill: subscription cancelled at CCBill.', 'woocommerce-payment-gateway-ccbill' ),
              true
          );
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | removing sync flag from subscription meta data');
          $subscription->delete_meta_data( '_ccbill_syncing', 1 );
          $subscription->save();
          return true; // Cancellation successful
      } else if ( $subscription->can_be_updated_to( 'expired' ) ) {
          $subscription->update_status(
              'expired',
              __( 'Cancellation received from CCBill: subscription cancelled at CCBill.', 'woocommerce-payment-gateway-ccbill' ),
              true
          );
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | removing sync flag from subscription meta data');
          $subscription->delete_meta_data( '_ccbill_syncing', 1 );
          $subscription->save();
          return true; // Expiration successful
      } else {
          // Subscription cannot be updated to 'cancelled' (e.g., already canceled, expired)
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | subscription ' . $subscription->get_id() . ' cannot be cancelled or expired from status ' . $status . '.' );
          $this->logMessage( 'ccbill | process_ccbill_cancellation_post | removing sync flag from subscription meta data');
          $subscription->delete_meta_data( '_ccbill_syncing', 1 );
          $subscription->save();
          return false;
      }
      /*
      // Optional: explicitly set end date to now (GMT)
      $subscription->set_date( 'end', gmdate( 'Y-m-d H:i:s' ) );
      
      // Clean up renewal orders that are still pending
      $renewalIds = $subscription->get_related_orders( 'ids', 'renewal' );
      foreach ( $renewalIds as $orderId ) {
          $order = wc_get_order( $orderId );
          if ( $order && in_array( $o->get_status(), [ 'pending', 'on-hold', 'failed' ], true ) ) {
              $order->update_status( 'cancelled', __( 'Cancelled due to PSP cancellation.', 'your-textdomain' ) );
          }
      }
      
      status_header( 200 ); echo 'ok';
      */
    }
    
    function order_contains_only_virtual_products( $order_id ) {
      
        // Get the order
        $order = wc_get_order( $order_id );
    
        // Return if order is false
        if ( ! $order ) 
            return false;
    
        // If any product in the order is not virtual, return false
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
    
            if ( ! $product->is_virtual() ) {
                return false;
            }
        }
    
        // If we get here, the order contains only virtual products
        return true;
    }

    /**
     * get_ccbill_order function.
     *
     * @param  string $custom
     * @param  string $invoice
     * @return WC_Order object
     */
    private function get_ccbill_order( $custom, $invoice = '' ) {
      $custom = maybe_unserialize( $custom );

      // Backwards comp for IPN requests
      if ( is_numeric( $custom ) ) {
        $order_id  = (int) $custom;
        $order_key = $invoice;
      } elseif( is_string( $custom ) ) {
        $order_id  = (int) str_replace( $this->invoice_prefix, '', $custom );
        $order_key = $custom;
      } else {
        list( $order_id, $order_key ) = $custom;
      }

      $order = new WC_Order( $order_id );

      if ( ! isset( $order->id ) ) {
        // We have an invalid $order_id, probably because invoice_prefix has changed
        $order_id 	= wc_get_order_id_by_order_key( $order_key );
        $order 		= new WC_Order( $order_id );
      }

      // Validate key
      if ( $order->order_key !== $order_key ) {
        $this->logMessage( 'Error: Order Key does not match invoice.' );
        
        exit;
      }

      return $order;
    }

    /**
     * Get the state to send to CCBill
     * @param  string $cc
     * @param  string $state
     * @return string
     */
    public function get_ccbill_state( $cc, $state ) {
      if ( 'US' === $cc ) {
        return $state;
      }

      $states = WC()->countries->get_states( $cc );

      if ( isset( $states[ $state ] ) ) {
        return $states[ $state ];
      }

      return $state;
    }
  }// end class


  function add_ccbill_gateway_class( $methods ) {
    $methods[] = 'WC_Gateway_CCBill';
    return $methods;
  }

  add_filter( 'woocommerce_payment_gateways', 'add_ccbill_gateway_class' );

  /**
   * Warn the shop manager about subscriptions that could not be reactivated at CCBill.
   * These sit in On hold with CCBill not billing them, so they need attention.
   */
  function wc_gateway_ccbill_resume_failure_notice() {

    if ( ! function_exists( 'wcs_get_subscriptions' ) || ! current_user_can( 'manage_woocommerce' ) ) {
      return;
    }

    // Only run the query on the screens where a shop manager would act on it.
    $screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $screenId = $screen ? $screen->id : '';

    if ( ! in_array( $screenId, array( 'edit-shop_subscription', 'shop_subscription', 'woocommerce_page_wc-orders--shop_subscription' ), true ) ) {
      return;
    }

    $stuck = wcs_get_subscriptions( array(
      'subscriptions_per_page' => 20,
      'subscription_status'    => 'on-hold',
      'meta_query'             => array( array(
        'key'     => '_ccbill_resume_error',
        'compare' => 'EXISTS',
      ) ),
      'return'                 => 'objects',
    ) );

    if ( empty( $stuck ) ) {
      return;
    }

    $links = array();
    foreach ( $stuck as $subscription ) {
      $links[] = '<a href="' . esc_url( $subscription->get_edit_order_url() ) . '">#' . esc_html( $subscription->get_id() ) . '</a>';
    }

    echo '<div class="notice notice-error"><p><strong>'
       . esc_html__( 'CCBill: subscriptions could not be reactivated', 'woocommerce-payment-gateway-ccbill' )
       . '</strong><br />'
       . esc_html__( 'These subscriptions are On hold and CCBill is not billing them. Review the subscription notes for the reason, then reactivate them again or ask the customer for an updated payment method:', 'woocommerce-payment-gateway-ccbill' )
       . ' ' . implode( ', ', $links )
       . '</p></div>';
  }

  add_action( 'admin_notices', 'wc_gateway_ccbill_resume_failure_notice' );

  /**
   * Tell the shop manager where the store stands on notification security:
   * that notifications are still unauthenticated, that the token requirement
   * has just switched itself on, or that a notification was refused.
   */
  function wc_gateway_ccbill_ipn_token_notice() {

    if ( ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'WC' ) ) {
      return;
    }

    $screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $screenId = $screen ? (string) $screen->id : '';

    if ( ! in_array( $screenId, array( 'dashboard', 'plugins' ), true )
         && strpos( $screenId, 'woocommerce' ) === false
         && strpos( $screenId, 'shop_order' ) === false
         && strpos( $screenId, 'shop_subscription' ) === false ) {
      return;
    }

    $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
    $gateway  = isset( $gateways['wc_gateway_ccbill'] ) ? $gateways['wc_gateway_ccbill'] : null;

    // Advanced mode completes orders at checkout, not from notifications.
    if ( ! $gateway instanceof WC_Gateway_CCBill || $gateway->enabled !== 'yes' || $gateway->advanced_integration ) {
      return;
    }

    $settingsLink = '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wc_gateway_ccbill' ) ) . '">'
                  . esc_html__( 'CCBill settings', 'woocommerce-payment-gateway-ccbill' ) . '</a>';

    if ( ! $gateway->enforce_ipn_token ) {

      $seen   = $gateway->get_ipn_token_seen_subaccounts();
      $status = array();

      foreach ( $gateway->get_ipn_token_required_subaccounts() as $subAccount ) {
        $status[] = sprintf(
            /* translators: 1: CCBill subaccount number, 2: received / not yet received */
            __( 'subaccount %1$s: %2$s', 'woocommerce-payment-gateway-ccbill' ),
            $subAccount,
            isset( $seen[ $subAccount ] ) ? __( 'received', 'woocommerce-payment-gateway-ccbill' ) : __( 'not yet received', 'woocommerce-payment-gateway-ccbill' )
        );
      }

      echo '<div class="notice notice-warning"><p><strong>'
         . esc_html__( 'CCBill: the IPN Security Token is not yet in use', 'woocommerce-payment-gateway-ccbill' )
         . '</strong><br />'
         . esc_html__( 'Sale notifications are verified against your Salt, but renewal and cancellation notifications are only fully authenticated once the token is required. In the CCBill admin, set the Webhook URL (and any Background Post URL) on each subaccount to the tokenized URL shown in the', 'woocommerce-payment-gateway-ccbill' )
         . ' ' . $settingsLink . '. '
         . esc_html__( 'The requirement switches on automatically once a notification carrying the token has arrived from each subaccount.', 'woocommerce-payment-gateway-ccbill' )
         . ( empty( $status ) ? '' : '<br />' . esc_html( ucfirst( implode( '; ', $status ) ) ) . '.' )
         . '</p></div>';

      return;
    }

    $armedAt = (int) get_option( 'wc_gateway_ccbill_ipn_token_armed' );

    if ( $armedAt > 0 && time() - $armedAt < WEEK_IN_SECONDS ) {
      echo '<div class="notice notice-success"><p><strong>'
         . esc_html__( 'CCBill: payment notifications are now authenticated', 'woocommerce-payment-gateway-ccbill' )
         . '</strong><br />'
         . esc_html( sprintf(
             /* translators: %s: date and time */
             __( 'A notification carrying the IPN Security Token has arrived from every configured subaccount, so the token was made a requirement automatically on %s. Notifications without it are now refused.', 'woocommerce-payment-gateway-ccbill' ),
             wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $armedAt )
         ) )
         . '</p></div>';
    }

    $rejectedAt = (int) get_option( 'wc_gateway_ccbill_ipn_token_rejected_at' );

    if ( $rejectedAt > 0 && time() - $rejectedAt < WEEK_IN_SECONDS ) {
      echo '<div class="notice notice-error"><p><strong>'
         . esc_html__( 'CCBill: a payment notification was refused', 'woocommerce-payment-gateway-ccbill' )
         . '</strong><br />'
         . esc_html( sprintf(
             /* translators: %s: date and time */
             __( 'A notification without the IPN Security Token was refused on %s. If it was genuine, that sale or renewal was NOT recorded and CCBill will not send it again: check for orders still Pending payment that CCBill shows as paid, and make sure the Webhook URL on each CCBill subaccount is the tokenized URL shown in the', 'woocommerce-payment-gateway-ccbill' ),
             wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $rejectedAt )
         ) )
         . ' ' . $settingsLink . '.'
         . '</p></div>';
    }
  }

  add_action( 'admin_notices', 'wc_gateway_ccbill_ipn_token_notice' );

}// end init function


// Hook in Blocks integration. This action is called in a callback on plugins loaded

add_action( 'woocommerce_blocks_loaded', 'wc_gateway_ccbill_register_order_approval_payment_method_type' );

function wc_gateway_ccbill_register_order_approval_payment_method_type() {
  
  // Check if the required class exists
  if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
      return;
  }
  
  // Get the settings since we are not in object context
  $tSettings = get_option( 'woocommerce_wc_gateway_ccbill_settings', [] );
  
  
  // We get an error if we try to read the object directly, so concert to JSON and back to strip the warning action
  $jSettings = json_encode($tSettings);
  
  $tSettings = json_decode($jSettings);  
  
  $isAdvanced = isset($tSettings->integration_method) && $tSettings->integration_method == 'advanced';
  
  // Include the custom Blocks Checkout class
  if ($isAdvanced)
      require_once plugin_dir_path(__FILE__) . 'includes/Blocks/CCBillAdvancedBlocks.php';
  else
      require_once plugin_dir_path(__FILE__) . 'includes/Blocks/CCBillFlexBlocks.php';
  
  // Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action
  add_action(
      'woocommerce_blocks_payment_method_type_registration',
      function( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
          // Register an instance of My_Custom_Gateway_Blocks
          $payment_method_registry->register( new WC_Gateway_CCBill_Blocks );
      }
  );
  
}

function wc_gateway_ccbill_register_order_approval_payment_method_type_advanced() {
  
  // Check if the required class exists
  if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
      return;
  }
  
  // Include the custom Blocks Checkout class
  require_once plugin_dir_path(__FILE__) . 'includes/Blocks/CCBillAdvancedBlocks.php';
  
  // Hook the registration function to the 'woocommerce_blocks_payment_method_type_registration' action
  add_action(
      'woocommerce_blocks_payment_method_type_registration',
      function( Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry ) {
          // Register an instance of My_Custom_Gateway_Blocks
          $payment_method_registry->register( new WC_Gateway_CCBill_Blocks );
      }
  );
  
}

/**
 * Custom function to declare compatibility with cart_checkout_blocks feature 
*/
function declare_cart_checkout_blocks_compatibility() {
    // Check if the required class exists
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        // Declare compatibility for 'cart_checkout_blocks'
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
}
// Hook the custom function to the 'before_woocommerce_init' action
add_action('before_woocommerce_init', 'declare_cart_checkout_blocks_compatibility');

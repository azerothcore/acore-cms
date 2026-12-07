<?php

namespace ACore\Hooks\WooCommerce;

use ACore\Manager\ACoreServices;

class CarbonCopy extends \ACore\Lib\WpClass {

    private static $skuList = array(
        "carboncopy-tickets"
    );

    public static function init() {
        add_filter('woocommerce_add_cart_item_data', self::sprefix() . 'add_cart_item_data', 20, 3);
        add_action('woocommerce_checkout_order_processed', self::sprefix() . 'checkout_order_processed', 20, 2);
        add_action('woocommerce_add_order_item_meta', self::sprefix() . 'add_order_item_meta', 1, 3);
        add_action('woocommerce_payment_complete', self::sprefix() . 'payment_complete');
    }

    // SAVE INTO ITEM DATA
    // This code will store the custom fields ( for the product that is being added to cart ) into cart item data
    // ( each cart item has their own data )
    public static function add_cart_item_data($cart_item_data, $product_id, $variation_id) {
        $product = $variation_id ? \wc_get_product($variation_id) : \wc_get_product($product_id);
        if (!in_array($product->get_sku(), self::$skuList)) {
            return $cart_item_data;
        }

        $cart_item_data['acore_item_sku'] = $product->get_sku();
        /* below statement make sure every add to cart action as unique line item */
        $cart_item_data['unique_key'] = md5(microtime() . rand());

        return $cart_item_data;
    }

    // ADD DATA TO FINAL ORDER META
    // This is a piece of code that will add your custom field with order meta.
    public static function add_order_item_meta($item_id, $values, $cart_item_key) {
        if (!in_array($values['acore_item_sku'], self::$skuList)) {
            return;
        }

        if (isset($values["acore_item_sku"])) {
            \wc_add_order_item_meta($item_id, "acore_item_sku", $values['acore_item_sku']);
        }
    }

    // check before payment
    public static function checkout_order_processed($order_id, $posted_data) {
        $logs = new \WC_Logger();

        $order = new \WC_Order($order_id);
        $items = $order->get_items();

        $soap = ACoreServices::I()->getServerSoap();

        foreach ($items as $item) {
            if ($item["acore_item_sku"]) {
                if (in_array($item["acore_item_sku"], self::$skuList)) {
                    $res = $soap->serverInfo();
                    if ($res instanceof \Exception) {
                        throw new \Exception(__('The server seems to be offline, try again later!', 'woocommerce'));
                    }
                    return;
                }
            }
        }
    }

    // DO THE FINAL ACTION
    public static function payment_complete($order_id) {
        $logs = new \WC_Logger();
        try {
            $order = new \WC_Order($order_id);
            $items = $order->get_items();

            $soap = ACoreServices::I()->getAccountSoap();

            // The buyer comes from the order: payment_complete can run from a payment gateway callback, where the
            // current WordPress user is not the buyer (or nobody).
            $accountName = "";
            $customerId = $order->get_customer_id();
            if ($customerId) {
                $buyer = \get_user_by('id', $customerId);
                if ($buyer) {
                    $accountName = $buyer->user_login;
                }
            }

            foreach ($items as $item) {
                if (isset($item["acore_item_sku"])) {
                    switch ($item["acore_item_sku"]) {
                        case "carboncopy-tickets":
                            if ($accountName === "") {
                                $message = sprintf("CarbonCopy tickets NOT added: %d ticket(s), the order has no customer account", $item["qty"]);
                                $logs->add("acore_log", $message);
                                $order->add_order_note($message);
                                break;
                            }

                            // the game account must exist: an empty reply must never stand for tickets nobody got
                            try {
                                $accountExists = (bool) ACoreServices::I()->getAcoreAccountIdByName($accountName);
                            } catch (\Exception $e) {
                                $message = sprintf("CarbonCopy tickets NOT added: %d ticket(s), the game account %s could not be looked up: %s", $item["qty"], $accountName, $e->getMessage());
                                $logs->add("acore_log", $message);
                                $order->add_order_note($message);
                                break;
                            }
                            if (!$accountExists) {
                                $message = sprintf("CarbonCopy tickets NOT added: %d ticket(s), no game account named %s", $item["qty"], $accountName);
                                $logs->add("acore_log", $message);
                                $order->add_order_note($message);
                                break;
                            }

                            // CCACCOUNTTICKETS replies nothing when the tickets were added; any reply text (amount
                            // refused, account not found) means they were NOT added. The server also sends that text as
                            // a sender SOAP fault ("SOAP-ENV:Client") when the command reports failure. Any other fault
                            // (timeout, connection lost, server shutting down, PHP's own unprefixed "Client" fault for an
                            // unreadable response) may come after the server already ran the command, so the outcome is
                            // unknown. A SOAP client that can't even be created throws before
                            // anything is sent: not added, and the next items still run.
                            $unknownOutcome = false;
                            try {
                                $res = $soap->addCCTickets($accountName, $item["qty"], $order_id);
                                // false (no answer at all) is not a success either; an empty answer (""/null) is
                                $reply = $res === false ? "no answer from the server" : trim((string) $res);
                                $error = $soap->getSoap()->getLastError();
                                if ($error !== null) {
                                    $reply = $error->getMessage();
                                    $unknownOutcome = !($error instanceof \SoapFault && preg_match('/:Client$/', (string) $error->faultcode));
                                }
                            } catch (\Exception $e) {
                                $reply = $e->getMessage();
                            }
                            if ($unknownOutcome) {
                                $message = sprintf(
                                    "CarbonCopy tickets UNKNOWN: %d ticket(s) for account %s - the SOAP call failed (%s), the server may have added them. Check the account's tickets before adding any by hand",
                                    $item["qty"],
                                    $accountName,
                                    $reply
                                );
                                $logs->add("acore_log", $message);
                                $order->add_order_note($message);
                            } elseif ($reply !== "") {
                                $message = sprintf(
                                    "CarbonCopy tickets NOT added: %d ticket(s) for account %s - server replied: %s",
                                    $item["qty"],
                                    $accountName,
                                    $reply
                                );
                                $logs->add("acore_log", $message);
                                // visible on the order, so an admin can add the tickets by hand
                                $order->add_order_note($message);
                            }
                            break;
                    }
                }
            }
        } catch (\Exception $e) {
            $logs->add("acore_log", $e->getMessage());
        }
    }
}

CarbonCopy::init();

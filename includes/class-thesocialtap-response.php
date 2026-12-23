<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Hands the visitor (or the payment provider's callback) its response before
 * the plugin talks to The Social Tap at the end of a request.
 *
 * One place for the form outbox and the order report: both send at shutdown,
 * and without this the request that queued them waits for our service, up to
 * the request timeout. Only servers that offer it can do this (PHP-FPM,
 * LiteSpeed); elsewhere the request ends after the send, as before.
 */
class TheSocialTap_Response {

    /** Whether the response was handed over in this request. */
    private static $released = false;

    public static function release() {
        if ( self::$released ) {
            return;
        }
        if ( function_exists( 'fastcgi_finish_request' ) ) {
            self::$released = true;
            fastcgi_finish_request();
            return;
        }
        if ( function_exists( 'litespeed_finish_request' ) ) {
            self::$released = true;
            litespeed_finish_request();
        }
    }
}

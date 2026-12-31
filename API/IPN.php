<?php

namespace FlutterwavePaymentForPaymattic\API;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use WPPayForm\Framework\Support\Arr;
use FlutterwavePaymentForPaymattic\Settings\FlutterwaveSettings;


class IPN
{
    public function init()
    {
        // The addon starts on init. Wait until all payment listeners are registered.
        add_action('wp_loaded', array($this, 'verifyIPN'));
    }

    public function verifyIPN()
    {

        if (!isset($_REQUEST['wpf_flutterwave_listener'])) {
            return;
        }

        // Check the request method is POST
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] != 'POST') {
            return;
        }

        // Set initial post data to empty string
        $post_data = '';

        // Fallback just in case post_max_size is lower than needed
        if (ini_get('allow_url_fopen')) {
            $post_data = file_get_contents('php://input');
        } else {
            // If allow_url_fopen is not enabled, then make sure that post_max_size is large enough
            ini_set('post_max_size', '12M');
        }

        $data =  json_decode($post_data);

        if (!isset($data->event, $data->data)) {
            return;
        }

        $event = str_replace('.', '_', $data->event);

        if ($event == 'charge_completed') {
            $this->handlePaymentPaid($data->data);
        } else {
            $this->handleIpn($data->data);
        }

        $responseData = [
            'status' => 'success',
            'message' => 'Webhook request processed successfully'
        ];

        wp_send_json_success($responseData, 200);

        exit(200);
    }

    protected function handleIpn($data)
    {
        //handle specific events in the future
    }

    protected function handlePaymentPaid($data)
    {
        // The payload is not signed. Use only the ID, and get the payment from the Flutterwave API.
        $result = (new FlutterwaveProcessor())->confirmPayment(isset($data->id) ? $data->id : 0);

        if (is_wp_error($result)) {
            // An error status lets Flutterwave send the webhook again.
            wp_send_json_error(['message' => 'Payment verification failed'], 500);
        }
    }

    public function makeApiCall($path, $args, $formId, $method = 'GET')
    {
        $apiKeys = (new FlutterwaveSettings())->getApiKeys($formId);
        $secretKey = Arr::get($apiKeys, 'api_secret');

        $headers = [
            'Authorization' => 'Bearer ' . $secretKey,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if ($method == 'POST') {
            $response = wp_remote_post('https://api.flutterwave.com/v3/' . $path, [
                'headers' => $headers,
                'body' => json_encode($args)
            ]);
        } else {
            $response = wp_remote_get('https://api.flutterwave.com/v3/' . $path, [
                'headers' => $headers,
            ]);
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $body = wp_remote_retrieve_body($response);
        $responseData = json_decode($body, true);

        if (Arr::get($responseData, 'status') == 'error') {
            $message = Arr::get($responseData, 'message');

            if (!$message) {
                $message = 'Unknown flutterwave API request error';
            }

            return new \WP_Error(423, $message, $responseData);
        }

        return $responseData;
    }
}

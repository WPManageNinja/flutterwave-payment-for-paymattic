<?php

namespace FlutterwavePaymentForPaymattic\API;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use WPPayForm\Framework\Support\Arr;
use WPPayForm\App\Models\Transaction;
use WPPayForm\App\Models\Form;
use WPPayForm\App\Models\Submission;
use WPPayForm\App\Services\PlaceholderParser;
use WPPayForm\App\Services\ConfirmationHelper;
use WPPayForm\App\Models\SubmissionActivity;

// can't use namespace as these files are not accessible yet
require_once FLUTTERWAVE_PAYMENT_FOR_PAYMATTIC_DIR . '/Settings/FlutterwaveElement.php';
require_once FLUTTERWAVE_PAYMENT_FOR_PAYMATTIC_DIR . '/Settings/FlutterwaveSettings.php';
require_once FLUTTERWAVE_PAYMENT_FOR_PAYMATTIC_DIR . '/API/IPN.php';


class FlutterwaveProcessor
{
    private const SETTLED_STATUSES = ['paid', 'refunded', 'partially-refunded'];

    public $method = 'flutterwave';

    protected $form;

    public function init()
    {
        new  \FlutterwavePaymentForPaymattic\Settings\FlutterwaveElement();
        (new  \FlutterwavePaymentForPaymattic\Settings\FlutterwaveSettings())->init();
        (new \FlutterwavePaymentForPaymattic\API\IPN())->init();

        add_filter('wppayform/choose_payment_method_for_submission', array($this, 'choosePaymentMethod'), 10, 4);
        add_action('wppayform/form_submission_make_payment_flutterwave', array($this, 'makeFormPayment'), 10, 6);
        add_action('wppayform_payment_frameless_' . $this->method, array($this, 'handleSessionRedirectBack'));
        add_filter('wppayform/entry_transactions_' . $this->method, array($this, 'addTransactionUrl'), 10, 2);
        // add_action('wppayform_ipn_flutterwave_action_refunded', array($this, 'handleRefund'), 10, 3);
        add_filter('wppayform/submitted_payment_items_' . $this->method, array($this, 'validateSubscription'), 10, 4);
    }



    protected function getPaymentMode($formId = false)
    {
        $isLive = (new \FlutterwavePaymentForPaymattic\Settings\FlutterwaveSettings())->isLive($formId);

        if ($isLive) {
            return 'live';
        }
        return 'test';
    }

    public function addTransactionUrl($transactions, $submissionId)
    {
        foreach ($transactions as $transaction) {
            if ($transaction->payment_method == 'flutterwave' && $transaction->charge_id) {
                $transactionUrl = Arr::get(unserialize($transaction->payment_note), '_links.dashboard.href');
                $transaction->transaction_url =  $transactionUrl;
            }
        }
        return $transactions;
    }

    public function choosePaymentMethod($paymentMethod, $elements, $formId, $form_data)
    {
        if ($paymentMethod) {
            // Already someone choose that it's their payment method
            return $paymentMethod;
        }
        // Now We have to analyze the elements and return our payment method
        foreach ($elements as $element) {
            if ((isset($element['type']) && $element['type'] == 'flutterwave_gateway_element')) {
                return 'flutterwave';
            }
        }
        return $paymentMethod;
    }

    public function makeFormPayment($transactionId, $submissionId, $form_data, $form, $hasSubscriptions)
    {
        $paymentMode = $this->getPaymentMode();

        $transactionModel = new Transaction();
        if ($transactionId) {
            $transactionModel->updateTransaction($transactionId, array(
                'payment_mode' => $paymentMode
            ));
        }
        $transaction = $transactionModel->getTransaction($transactionId);

        $submission = (new Submission())->getSubmission($submissionId);
        $this->handleRedirect($transaction, $submission, $form, $paymentMode);
    }

    private function getSuccessURL($form, $submission)
    {
        // Check If the form settings have success URL
        $confirmation = Form::getConfirmationSettings($form->ID);
        $confirmation = ConfirmationHelper::parseConfirmation($confirmation, $submission);
        if (
            ($confirmation['redirectTo'] == 'customUrl' && $confirmation['customUrl']) ||
            ($confirmation['redirectTo'] == 'customPage' && $confirmation['customPage'])
        ) {
            if ($confirmation['redirectTo'] == 'customUrl') {
                $url = $confirmation['customUrl'];
            } else {
                $url = get_permalink(intval($confirmation['customPage']));
            }
            $url = add_query_arg(array(
                'payment_method' => 'flutterwave'
            ), $url);
            return PlaceholderParser::parse($url, $submission);
        }
        // now we have to check for global Success Page
        $globalSettings = get_option('wppayform_confirmation_pages');
        if (isset($globalSettings['confirmation']) && $globalSettings['confirmation']) {
            return add_query_arg(array(
                'wpf_submission' => $submission->submission_hash,
                'payment_method' => 'flutterwave'
            ), get_permalink(intval($globalSettings['confirmation'])));
        }
        // In case we don't have global settings
        return add_query_arg(array(
            'wpf_submission' => $submission->submission_hash,
            'payment_method' => 'flutterwave'
        ), home_url());
    }

    public function handleRedirect($transaction, $submission, $form, $methodSettings)
    {
        $currencyIsSupported = $this->checkForSupportedCurrency($submission);
        
        if (!$currencyIsSupported) {
            wp_send_json_error([
                'message' => sprintf(__('%s is not supported by flutterwave', 'flutterwave-payment-for-paymattic'), $submission->currency),
                'payment_error' => true
            ], 423);
        }

        $successUrl = $this->getSuccessURL($form, $submission);
        $listener_url = add_query_arg(array(
            'wppayform_payment' => $submission->id,
            'payment_method' => $this->method,
            'submission_hash' => $submission->submission_hash,
        ), $successUrl);

        $customer = array(
            'email' => $submission->customer_email,
            'name' => $submission->customer_name,
        );

        // we need to change according to the payment gateway documentation
        $paymentArgs = array(
            'tx_ref' => $submission->submission_hash,
            'amount' => number_format((float) $transaction->payment_total / 100, 2, '.', ''),
            'currency' => $submission->currency,
            'redirect_url' => $listener_url,
            'customer' => $customer,
        );

        $paymentArgs = apply_filters('wppayform_flutterwave_payment_args', $paymentArgs, $submission, $transaction, $form);
        $payment = (new IPN())->makeApiCall('payments', $paymentArgs, $form->ID, 'POST');

        if (is_wp_error($payment)) {
            do_action('wppayform_log_data', [
                'form_id' => $submission->form_id,
                'submission_id'        => $submission->id,
                'type' => 'activity',
                'created_by' => 'Paymattic BOT',
                'title' => 'flutterwave Payment Redirect Error',
                'content' => $payment->get_error_message()
            ]);

            wp_send_json_error([
                'message'      => $payment->get_error_message()
            ], 423);
        }

        $paymentLink = Arr::get($payment, 'data.link');

        do_action('wppayform_log_data', [
            'form_id' => $form->ID,
            'submission_id' => $submission->id,
            'type' => 'activity',
            'created_by' => 'Paymattic BOT',
            'title' => 'flutterwave Payment Redirect',
            'content' => 'User redirect to flutterwave for completing the payment'
        ]);

        wp_send_json_success([
            // 'nextAction' => 'payment',
            'call_next_method' => 'normalRedirect',
            'redirect_url' => $paymentLink,
            'message'      => __('You are redirecting to flutterwave.com to complete the purchase. Please wait while you are redirecting....', 'flutterwave-payment-for-paymattic'),
        ], 200);
    }

    public function checkForSupportedCurrency($submission)
    {
        $currency = $submission->currency;
        $supportedCurrencies = array(
            'GBP', 
            'CAD',
            'XAF', 
            'CLP', 
            'COP', 
            'EGP', 
            'EUR',
            'GHS', 
            'GNF', 
            'KES', 
            'MWK',
            'MAD', 
            'NGN', 
            'RWF', 
            'ZAR', 
            'TZS', 
            'UGX', 
            'USD', 
            'XOF', 
            'ZMW', 
            'SLL', 
            'STD'
            );

        // check currencyis in supported currencies
        if (!in_array($currency, $supportedCurrencies)) {
            return false;
        }

        return true;

    }
    public function handleSessionRedirectBack($data)
    {
        $this->confirmPayment(Arr::get($data, 'transaction_id'));
    }

    /**
     * Confirm a payment for the return URL and for the webhook.
     *
     * The caller gives only the Flutterwave transaction ID, which is not trusted. The status,
     * the reference, the amount and the currency come from the Flutterwave API.
     *
     * @param int|string $vendorTransactionId
     * @return \WP_Error|null WP_Error when Flutterwave cannot verify the transaction.
     */
    public function confirmPayment($vendorTransactionId)
    {
        $vendorTransactionId = absint($vendorTransactionId);
        if (!$vendorTransactionId) {
            return null;
        }

        $payment = (new IPN())->makeApiCall('transactions/' . $vendorTransactionId . '/verify', [], false);
        if (is_wp_error($payment)) {
            return $payment;
        }

        $charge = Arr::get((array) $payment, 'data');
        if (!is_array($charge)) {
            return new \WP_Error('flutterwave_invalid_response', 'Invalid flutterwave API response');
        }

        // handleRedirect() sends the submission hash as tx_ref. This links the payment to one submission.
        $txRef = sanitize_text_field((string) Arr::get($charge, 'tx_ref'));
        $submission = $txRef ? Submission::where('submission_hash', $txRef)->first() : null;
        if (!$submission) {
            return null;
        }

        $transaction = $this->getLastTransaction($submission->id);
        if (
            !$transaction ||
            $transaction->payment_method != $this->method ||
            $transaction->payment_mode != $this->getPaymentMode() ||
            in_array($transaction->status, self::SETTLED_STATUSES, true)
        ) {
            return null;
        }

        $updateData = [
            'payment_note' => maybe_serialize($payment),
            'charge_id'    => $vendorTransactionId,
        ];

        $chargeStatus = Arr::get($charge, 'status');
        if ($chargeStatus === 'failed') {
            $this->updatePaymentStatus('failed', $updateData, $transaction);
            return null;
        }

        if (!in_array($chargeStatus, ['successful', 'succeeded'], true)) {
            return null;
        }

        $paidAmount = (int) round((float) Arr::get($charge, 'amount') * 100);
        $paidCurrency = strtoupper((string) Arr::get($charge, 'currency'));

        if ($paidCurrency !== strtoupper($submission->currency) || $paidAmount < (int) $transaction->payment_total) {
            do_action('wppayform_log_data', [
                'form_id'       => $submission->form_id,
                'submission_id' => $submission->id,
                'type'          => 'activity',
                'created_by'    => 'Paymattic BOT',
                'title'         => 'flutterwave Payment Mismatch',
                'content'       => sprintf(
                    /* translators: 1: Flutterwave transaction ID, 2: paid amount, 3: paid currency, 4: expected amount, 5: expected currency */
                    __('Flutterwave transaction %1$s paid %2$s %3$s, but %4$s %5$s was expected. The payment was not confirmed.', 'flutterwave-payment-for-paymattic'),
                    $vendorTransactionId,
                    number_format($paidAmount / 100, 2, '.', ''),
                    sanitize_text_field($paidCurrency),
                    number_format($transaction->payment_total / 100, 2, '.', ''),
                    $submission->currency
                )
            ]);
            return null;
        }

        $this->updatePaymentStatus('paid', $updateData, $transaction);
        return null;
    }

    public function handleRefund($refundAmount, $submission, $vendorTransaction)
    {
        $transaction = $this->getLastTransaction($submission->id);
        $this->updateRefund($vendorTransaction['status'], $refundAmount, $transaction, $submission);
    }

    public function updateRefund($newStatus, $refundAmount, $transaction, $submission)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($submission->id);
        if ($submission->payment_status == $newStatus) {
            return;
        }

        $submissionModel->updateSubmission($submission->id, array(
            'payment_status' => $newStatus
        ));

        Transaction::where('submission_id', $submission->id)->update(array(
            'status' => $newStatus,
            'updated_at' => current_time('mysql')
        ));

        do_action('wppayform/after_payment_status_change', $submission->id, $newStatus);

        $activityContent = 'Payment status changed from <b>' . $submission->payment_status . '</b> to <b>' . $newStatus . '</b>';
        $note = wp_kses_post('Status updated by flutterwave.');
        $activityContent .= '<br />Note: ' . $note;
        SubmissionActivity::createActivity(array(
            'form_id' => $submission->form_id,
            'submission_id' => $submission->id,
            'type' => 'info',
            'created_by' => 'flutterwave',
            'content' => $activityContent
        ));
    }

    public function getLastTransaction($submissionId)
    {
        $transactionModel = new Transaction();
        $transaction = $transactionModel->where('submission_id', $submissionId)
            ->first();
        return $transaction;
    }

    /**
     * @param string $status 'paid' or 'failed', from a verified Flutterwave response
     */
    private function updatePaymentStatus($status, $updateData, $transaction)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($transaction->submission_id);
        $lockedStatuses = array_merge(self::SETTLED_STATUSES, [$status]);

        $formDataRaw = $submission->form_data_raw;
        $formDataRaw['flutterwave_ipn_data'] = $updateData;

        // The return URL and the webhook can run at the same time. Only the request that
        // changes this row continues, so the payment hooks fire one time.
        $claimed = $submissionModel->where('id', $transaction->submission_id)
            ->whereNotIn('payment_status', $lockedStatuses)
            ->update(array(
                'payment_status' => $status,
                'form_data_raw'  => maybe_serialize($formDataRaw),
                'updated_at'     => current_time('Y-m-d H:i:s')
            ));

        $transactionModel = new Transaction();
        $transactionModel->where('id', $transaction->id)
            ->whereNotIn('status', $lockedStatuses)
            ->update(array(
                'charge_id'    => $updateData['charge_id'],
                'payment_note' => $updateData['payment_note'],
                'status'       => $status,
                'updated_at'   => current_time('Y-m-d H:i:s')
            ));

        if (!$claimed) {
            return;
        }

        $submission = $submissionModel->getSubmission($transaction->submission_id);
        $transaction = $this->getLastTransaction($transaction->submission_id);

        // Pro registers the email notifications of the form on this hook.
        do_action('wppayform/form_submission_activity_start', $transaction->form_id);

        if ($status === 'paid') {
            /* translators: %s: Flutterwave transaction ID */
            $content = __('Transaction Marked as paid and flutterwave Transaction ID: %s', 'flutterwave-payment-for-paymattic');
        } else {
            /* translators: %s: Flutterwave transaction ID */
            $content = __('Transaction Marked as failed and flutterwave Transaction ID: %s', 'flutterwave-payment-for-paymattic');
        }

        SubmissionActivity::createActivity(array(
            'form_id' => $transaction->form_id,
            'submission_id' => $transaction->submission_id,
            'type' => 'info',
            'created_by' => 'PayForm Bot',
            'content' => sprintf($content, $updateData['charge_id'])
        ));

        if ($status === 'failed') {
            do_action('wppayform/form_payment_failed', $submission, $transaction->form_id, $transaction, $this->method);
            return;
        }

        do_action('wppayform/form_payment_success_flutterwave', $submission, $transaction, $transaction->form_id, $updateData);
        do_action('wppayform/form_payment_success', $submission, $transaction, $transaction->form_id, $updateData);
    }

    public function validateSubscription($paymentItems)
    {
        wp_send_json_error(array(
            'message' => __('Subscription with flutterwave is not supported yet!', 'flutterwave-payment-for-paymattic'),
            'payment_error' => true
        ), 423);
    }
}

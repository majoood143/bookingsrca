<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\PaymentGatewayLog;
use App\Services\CCAvenueService;
use App\Services\ThawaniService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class CCAvenueCallbackController extends Controller
{
    public function __construct(
        private readonly CCAvenueService $ccavenue,
        private readonly ThawaniService $settlement,
    ) {}

    // ──────────────────────────────────────────────────────────────────────────
    // POST /booking/payment/callback/ccavenue
    //
    // CCAvenue posts a single "encResp" field here after the user completes,
    // cancels, or fails payment (redirect_url and cancel_url both point at
    // this same route — there is no separate webhook). Decrypting encResp
    // yields a query string with order_id, order_status (success/failure/
    // aborted/invalid/initiated/unsuccessful), amount, tracking_id,
    // bank_ref_no, payment_type, failure_message, status_message.
    //
    // order_id is booking_reference with its hyphen stripped (CCAvenue/Bank
    // Muscat rejects non-alphanumeric order_ids), stored on payment_session_id
    // at initiate time — so the booking is looked up by that column rather
    // than booking_reference directly.
    //
    // CSRF is disabled for this route via bootstrap/app.php.
    // ──────────────────────────────────────────────────────────────────────────
    public function callback(Request $request)
    {
        $encResp = $request->input('encResp');

        if (! $encResp) {
            Log::warning('CCAvenue callback: missing encResp', $this->loggableRequest($request));

            return redirect('/')->with('error', __('Invalid payment callback.'));
        }

        try {
            $decrypted = $this->ccavenue->decrypt($encResp);
            parse_str($decrypted, $data);
        } catch (Exception $e) {
            Log::error('CCAvenue callback decryption error', ['error' => $e->getMessage()]);
            PaymentGatewayLog::log(null, 'ccavenue', 'callback', $this->loggableRequest($request), ['error' => $e->getMessage()]);

            return redirect('/')->with('error', __('An error occurred while verifying your payment. Please contact support.'));
        }

        $orderId = $data['order_id'] ?? null;
        $status = strtolower((string) ($data['order_status'] ?? ''));
        $amount = $data['amount'] ?? null;

        $booking = $orderId ? Booking::where('payment_session_id', $orderId)->first() : null;

        if (! $booking) {
            Log::warning('CCAvenue callback: no booking found for order_id', ['order_id' => $orderId]);
            PaymentGatewayLog::log(null, 'ccavenue', 'callback', $this->loggableRequest($request), $data);

            return redirect('/')->with('error', __('Booking not found.'));
        }

        // Already confirmed by a previous callback attempt
        if ($booking->status === 'confirmed') {
            return redirect()->route('booking.success', $booking->booking_reference);
        }

        PaymentGatewayLog::log($booking, 'ccavenue', 'callback', $this->loggableRequest($request), $data);

        // Security check: never trust a "success" status unless the amount matches.
        $amountMatches = $amount !== null
            && round((float) $amount, 2) === round($booking->amountDueOnline(), 2);

        if ($status === 'success' && $amountMatches) {
            $reference = $data['tracking_id'] ?? $data['bank_ref_no'] ?? null;

            // Locked settle: a repeated callback can't confirm twice, and a booking the
            // expiry sweep already cancelled is only revived if its seats are still free.
            $this->settlement->applyPaidSession($booking, ['payment_ref' => $reference], gateway: 'ccavenue');

            if ($booking->status === 'confirmed') {
                return redirect()->route('booking.success', $booking->booking_reference);
            }

            return redirect()
                ->route('event.booking', $booking->event->slug)
                ->with('error', __('Your payment was received, but we could not confirm this booking because it is no longer available. Please contact support — do not pay again.'));
        }

        if ($status === 'success' && ! $amountMatches) {
            Log::warning('CCAvenue callback: amount mismatch, treating as failed', [
                'booking_id' => $booking->id,
                'expected' => $booking->amountDueOnline(),
                'received' => $amount,
            ]);
        }

        if ($booking->status === 'pending') {
            $booking->update(['payment_status' => 'failed']);

            if ($status === 'aborted') {
                $booking->cancel('gateway');
            }
        }

        $message = $data['failure_message'] ?? $data['status_message'] ?? __('Payment was not completed. Please try again.');

        return redirect()
            ->route('event.booking', $booking->event->slug)
            ->with('error', $message);
    }

    /**
     * Build a safe snapshot of the inbound request for logging.
     */
    private function loggableRequest(Request $request): array
    {
        return [
            'content_type' => $request->header('Content-Type'),
            'all' => $request->all(),
        ];
    }
}

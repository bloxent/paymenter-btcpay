<?php

use App\Models\Gateway;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources\PaymentResource;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Door;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Models\Payment;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Till;

// The customer comes back from the page of BTCPay. Not under /invoices: Paymenter takes everything there for the number of a bill.
Route::middleware(['web', 'auth', 'throttle:bxbtcpay'])->get('/extensions/btcpay/back/{bill}', function (Request $request, int $bill) {
    $invoice = Invoice::findOrFail($bill);
    abort_unless((int) $invoice->user_id === (int) $request->user()->id, 404);
    $one = Payment::where('invoice_id', $invoice->id)->whereNull('booked_at')->latest('id')->first();
    $one && rescue(fn () => Till::settle($one), report: false);

    return redirect()->to(route('invoices.show', $invoice).'?checkPayment=true');
})->whereNumber('bill')->name('bxbtcpay.back');

// BTCPay says that something happened. It is only a reason to ask it.
Route::middleware('throttle:bxbtcpay')->post('/extensions/btcpay/{gateway}', function (Request $request, int $gateway) {
    $row = Gateway::where('extension', 'BloxentBtcpay')->find($gateway) ?? abort(404);
    $secret = (string) $row->settings()->where('key', 'secret')->first()?->value;
    $sign = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
    abort_unless($secret !== '' && hash_equals($sign, (string) $request->header('BTCPay-Sig')), 403);
    $id = $request->json('invoiceId');
    $one = is_string($id) ? Payment::where(['gateway_id' => $row->id, 'payment' => $id])->first() : null;
    // One that is not ours, or of another program with the same store, is no mistake.
    $one && Till::settle($one);

    return response()->noContent();
})->whereNumber('gateway')->name('bxbtcpay.heard');

// The owner allowed it in BTCPay, and BTCPay sends the key here. The address was made for this once and holds for an hour.
Route::middleware(['throttle:bxbtcpay'])->post('/extensions/btcpay/{gateway}/key', function (Request $request, int $gateway) {
    abort_unless($request->hasValidSignature() && Cache::pull('bxbtcpay-connect-'.hash('sha256', (string) $request->query('once'))) === $gateway, 403);
    $row = Gateway::where('extension', 'BloxentBtcpay')->find($gateway) ?? abort(404);
    $key = $request->input('apiKey');
    $stores = [];
    foreach (array_filter((array) $request->input('permissions'), 'is_string') as $may) {
        preg_match('/^btcpay\.store\.cancreateinvoice:([A-Za-z0-9]{10,80})$/D', $may, $m) && $stores[] = $m[1];
    }
    $page = PaymentResource::getUrl('index', panel: 'admin');
    if (! is_string($key) || ! preg_match('/^[A-Za-z0-9]{10,200}$/D', $key) || count(array_unique($stores)) !== 1) {
        return redirect()->to("$page?said=store", 303);
    }
    $row->settings()->updateOrCreate(['key' => 'key'], ['value' => $key, 'encrypted' => true]);
    $row->settings()->updateOrCreate(['key' => 'store'], ['value' => $stores[0], 'encrypted' => false]);
    $row->settings()->whereIn('key', ['secret', 'told'])->delete();
    $heard = rescue(fn (): bool => Door::of($row)->listen(), false, false);

    return redirect()->to("$page?said=".($heard ? 'good' : 'slow'), 303);
})->whereNumber('gateway')->name('bxbtcpay.key');

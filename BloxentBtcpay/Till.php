<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay;

use App\Enums\InvoiceTransactionStatus;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Helpers\NotificationHelper;
use App\Models\Gateway;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Models\Payment;
use Throwable;

/** Bills of the shop and invoices of BTCPay. What counts is only what BTCPay answers when it is asked, never what somebody sends us. */
final class Till
{
    private static function sum(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /** @return string where to pay */
    public static function open(Invoice $bill, float $total, Gateway $row): string
    {
        // Two presses at once must not make two of them.
        return Cache::lock("bxbtcpay-bill-$bill->id", 40)->block(25, function () use ($bill, $total, $row): string {
            $old = Payment::where(['invoice_id' => $bill->id, 'gateway_id' => $row->id, 'state' => 'New', 'currency' => $bill->currency_code])->where('until', '>', now()->addMinutes(5))->latest('id')->first();
            if ($old && self::sum($old->amount) === self::sum($total)) {
                return $old->link;
            }
            try {
                $door = Door::of($row);
                $minutes = min(1440, max(5, (int) ($door->settings['minutes'] ?? 30)));
                $speed = (string) ($door->settings['speed'] ?? '');
                // No name and no address of the customer: BTCPay needs neither.
                $said = $door->make(['amount' => self::sum($total), 'currency' => $bill->currency_code, 'metadata' => ['orderId' => "bill-$bill->id", 'itemDesc' => __('bxbtcpay::t.bill', ['number' => $bill->number ?: $bill->id])],
                    'checkout' => array_filter(['redirectURL' => route('bxbtcpay.back', ['bill' => $bill->id]), 'redirectAutomatically' => true, 'expirationMinutes' => $minutes, 'speedPolicy' => in_array($speed, ['HighSpeed', 'MediumSpeed', 'LowMediumSpeed', 'LowSpeed'], true) ? $speed : null], fn ($one): bool => $one !== null)]);
                $link = (string) ($said['checkoutLink'] ?? '');
                if (! in_array(parse_url($link, PHP_URL_SCHEME), ['https', 'http'], true)) {
                    throw new Refused('BTCPay gave no page for paying.');
                }
            } catch (Refused $e) {
                report($e);
                throw new DisplayException(__('bxbtcpay::t.silent'));
            }
            $until = is_numeric($said['expirationTime'] ?? null) ? Carbon::createFromTimestamp((int) $said['expirationTime']) : now()->addMinutes($minutes);
            Payment::create(['invoice_id' => $bill->id, 'gateway_id' => $row->id, 'payment' => $said['id'], 'amount' => self::sum($total), 'currency' => $bill->currency_code, 'link' => $link, 'state' => 'New', 'until' => $until]);

            return $link;
        });
    }

    /** Asks BTCPay how it stands and writes it down. As often as you like: it counts once. */
    public static function settle(Payment $one): Payment
    {
        $said = Door::of($one->gateway)->invoice($one->payment);
        $money = strtoupper((string) ($said['currency'] ?? ''));
        if (is_numeric($said['amount'] ?? null) && ($money !== strtoupper($one->currency) || (self::sum((float) $said['amount']) !== self::sum($one->amount) && $said['status'] === 'Settled'))) {
            throw new Refused("Invoice $one->payment has another amount in BTCPay than in the shop. Nothing was booked.");
        }

        // No transaction around it: a paid bill sets off orders and letters, and those must find it written down.
        return self::alone($one, function (Payment $one) use ($said): Payment {
            $new = ['state' => $said['status'], 'extra' => is_string($said['additionalStatus'] ?? null) && $said['additionalStatus'] !== 'None' ? $said['additionalStatus'] : null, 'paid' => is_numeric($said['paidAmount'] ?? null) ? (float) $said['paidAmount'] : $one->paid, 'looked_at' => now()];
            if ($one->booked_at === null) {
                match ($said['status']) {
                    'Settled' => self::book($one, $one->amount),
                    'Processing' => self::note($one, InvoiceTransactionStatus::Processing),
                    'Invalid', 'Expired' => InvoiceTransaction::where(['transaction_id' => $one->payment, 'invoice_id' => $one->invoice_id, 'status' => InvoiceTransactionStatus::Processing])->get()->each->update(['status' => InvoiceTransactionStatus::Failed]),
                    default => null,
                };
            }
            $one->forceFill($new)->save();

            return $one;
        });
    }

    /** One after the other. Stopped half-way it is simply done again: a payment has one number, and Paymenter counts that once. */
    private static function alone(Payment $one, callable $do): mixed
    {
        return Cache::lock("bxbtcpay-$one->id", 60)->block(30, fn (): mixed => $do(Payment::findOrFail($one->id)));
    }

    private static function note(Payment $one, InvoiceTransactionStatus $status, ?float $amount = null): void
    {
        $is = ExtensionHelper::addPayment($one->invoice_id, 'BloxentBtcpay', $amount ?? $one->amount, transactionId: $one->payment, status: $status);
        // Paymenter takes the first account of this kind. There may be several.
        (int) $is->gateway_id === (int) $one->gateway_id || $is->update(['gateway_id' => $one->gateway_id]);
    }

    private static function book(Payment $one, float $amount): void
    {
        self::note($one, InvoiceTransactionStatus::Succeeded, $amount);
        $one->booked_at = now();
    }

    /** Too late or too little: the money is there, and the owner says that it counts. */
    public static function accept(Payment $one, float $amount): void
    {
        if ($amount <= 0) {
            throw new Refused('Say how much was paid.');
        }
        self::alone($one, function (Payment $one) use ($amount): void {
            $one->booked_at === null || throw new Refused('It is booked already.');
            self::book($one, $amount);
            $one->save();
        });
    }

    public static function back(InvoiceTransaction $transaction, float $amount): bool
    {
        $one = Payment::where(['payment' => $transaction->transaction_id, 'invoice_id' => $transaction->invoice_id])->first() ?? throw new Refused('This payment is not known here.');
        $bill = $one->invoice;
        $link = Door::of($one->gateway)->back($one->payment, self::sum($amount), $one->currency, __('bxbtcpay::t.refund', ['number' => $bill->number ?: $bill->id]));
        $one->forceFill(['refund' => $link])->save();
        rescue(fn () => NotificationHelper::sendNotification('bxbtcpay_refund', ['name' => $bill->number ?: "#$bill->id", 'amount' => self::sum($amount)." $one->currency", 'url' => $link], $bill->user));

        return true;
    }

    /** Every minute. What just began is looked at each time, what is older less often, and after two days no more. */
    public static function look(): void
    {
        Payment::query()->whereNull('booked_at')->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereIn('state', ['New', 'Processing'])->where('created_at', '>', now()->subDays(14)))
            // Money can still come after the time is over.
            ->orWhere(fn ($q) => $q->where('state', 'Expired')->where('until', '>', now()->subDays(2))->where('looked_at', '<', now()->subMinutes(30))))
            ->where(fn ($q) => $q->whereNull('looked_at')->orWhere('looked_at', '<', now()->subSeconds(50)))
            ->with('gateway')->orderBy('looked_at')->limit(60)->get()->groupBy('gateway_id')->each(function ($some): void {
                $wrong = 0;
                foreach ($some as $one) {
                    try {
                        self::settle($one);
                    } catch (Refused $e) {
                        $one->forceFill(['looked_at' => now()])->save();
                        // A server that does not answer is not asked sixty times.
                        if (++$wrong > 2) {
                            break;
                        }
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
    }
}

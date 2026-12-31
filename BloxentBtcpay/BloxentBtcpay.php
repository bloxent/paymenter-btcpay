<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Gateway as Row;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schedule;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Models\Payment;

#[ExtensionMeta(
    name: 'BTCPay',
    description: 'Bitcoin and Lightning over your own BTCPay Server. The money goes straight to your wallet, and nobody stands in between.',
    version: '0.9.0',
    author: 'Bloxent by Zrzur',
    url: 'https://github.com/bloxent/paymenter-btcpay',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMjggMTI4IiBmaWxsPSJub25lIj48Y2lyY2xlIGN4PSI2NCIgY3k9IjY0IiByPSI1MiIgZmlsbD0iI0YyQUI2MiIvPjxjaXJjbGUgY3g9IjY0IiBjeT0iNjQiIHI9IjM5IiBmaWxsPSIjRDk4QjNGIi8+PHBhdGggZD0iTTcxIDM0TDQ0IDY5SDYyTDU2IDk0TDg1IDU3SDY2WiIgZmlsbD0iI0ZGRjFFMCIgc3Ryb2tlPSIjRkZGMUUwIiBzdHJva2Utd2lkdGg9IjUiIHN0cm9rZS1saW5lam9pbj0icm91bmQiLz48L3N2Zz4=',
)]
class BloxentBtcpay extends Gateway
{
    private const string PATH = 'extensions/Gateways/BloxentBtcpay/database/migrations';

    public function getConfig($values = []): array
    {
        return [
            ['name' => 'url', 'type' => 'text', 'label' => 'Address of your BTCPay Server', 'placeholder' => 'https://pay.example.com', 'required' => true, 'description' => 'The rest fills itself in when you connect under Administration, BTCPay.'],
            ['name' => 'store', 'type' => 'text', 'label' => 'Number of the store', 'required' => false],
            ['name' => 'key', 'type' => 'password', 'label' => 'API key', 'required' => false, 'encrypted' => true, 'description' => 'It needs the rights to create and to see invoices. To hear of a payment at once, also to modify webhooks. To pay back, also to create pull payments.'],
            ['name' => 'speed', 'type' => 'select', 'label' => 'A payment counts', 'options' => ['store' => 'As the store in BTCPay says', 'HighSpeed' => 'At once, without a confirmation', 'MediumSpeed' => 'After one confirmation', 'LowMediumSpeed' => 'After two confirmations', 'LowSpeed' => 'After six confirmations'], 'default' => 'store', 'required' => false, 'description' => 'Lightning always counts at once.'],
            ['name' => 'minutes', 'type' => 'number', 'label' => 'Minutes the rate stays', 'default' => 30, 'min_value' => 5, 'max_value' => 1440, 'required' => false],
            ['name' => 'moneys', 'type' => 'text', 'label' => 'Only for bills in', 'placeholder' => 'EUR, USD', 'required' => false, 'description' => 'Empty: in every money.'],
            ['name' => 'least', 'type' => 'number', 'label' => 'Only from this amount on', 'min_value' => 0, 'required' => false],
        ];
    }

    public function boot(): void
    {
        Lang::addNamespace('bxbtcpay', __DIR__.'/lang');
        Gate::policy(Payment::class, Policy::class);
        RateLimiter::for('bxbtcpay', fn (Request $request): Limit => Limit::perMinute(120)->by('bxbtcpay|'.$request->ip()));
        require __DIR__.'/routes.php';
        Event::listen('permissions', fn (): array => ['admin.bxbtcpay.view' => 'View payments with BTCPay', 'admin.bxbtcpay.update' => 'Connect BTCPay and book payments']);
        if (app()->runningInConsole()) {
            Schedule::call(fn () => Till::look())->name('bxbtcpay-look')->everyMinute()->withoutOverlapping(10)->onOneServer();
        }
        Event::listen('bxguard.data', fn (User $user): array => ['btcpay' => Payment::whereHas('invoice', fn ($bill) => $bill->where('user_id', $user->id))->get()->map(fn (Payment $one): array => ['day' => $one->created_at?->toDateString(), 'amount' => $one->amount, 'currency' => $one->currency, 'state' => $one->state])->all()]);
    }

    public function canUseGateway($total, $currency, $type, $items = []): bool
    {
        $moneys = array_filter(preg_split('/[^A-Z]+/', strtoupper((string) $this->config('moneys'))));

        return $this->config('key') && $this->config('store') && $total >= (float) $this->config('least') && $total > 0 && ($moneys === [] || in_array(strtoupper((string) $currency), $moneys, true));
    }

    public function pay(Invoice $invoice, $total): string
    {
        return Till::open($invoice, (float) $total, Row::where('extension', 'BloxentBtcpay')->with('settings')->get()->first(fn (Row $row): bool => $row->settings->firstWhere('key', 'key')?->value === $this->config('key')) ?? Row::where('extension', 'BloxentBtcpay')->firstOrFail());
    }

    public function supportsRefunds(): bool
    {
        return true;
    }

    public function refund(InvoiceTransaction $transaction, $amount): bool
    {
        return Till::back($transaction, (float) $amount);
    }

    /** Saved in the admin area: from now on BTCPay tells us by itself. */
    public function enabled($row = null): void
    {
        $row instanceof Row && rescue(fn () => Door::of($row)->listen());
    }

    public function updated($row = null): void
    {
        $this->enabled($row);
    }

    public function installed(): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function upgraded($old = null): void
    {
        ExtensionHelper::runMigrations(self::PATH);
    }

    public function uninstalled(): void
    {
        ExtensionHelper::rollbackMigrations(self::PATH);
    }
}

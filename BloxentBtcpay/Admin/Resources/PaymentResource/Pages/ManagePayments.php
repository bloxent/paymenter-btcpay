<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources\PaymentResource\Pages;

use App\Models\Gateway;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources\PaymentResource;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Door;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Refused;

class ManagePayments extends ManageRecords
{
    private const array SAID = [
        'good' => ['BTCPay is connected', 'Customers can pay with it from now on.', true],
        'slow' => ['BTCPay is connected', 'It could not be told to report payments at once, so the shop looks by itself every minute.', true],
        'store' => ['Not connected', 'Choose exactly one store in BTCPay, and allow everything it asks for.', false],
    ];

    protected static string $resource = PaymentResource::class;

    public function mount(): void
    {
        parent::mount();
        if ($said = self::SAID[(string) request()->query('said')] ?? null) {
            Notification::make()->title($said[0])->body($said[1])->status($said[2] ? 'success' : 'danger')->send();
        }
    }

    protected function getHeaderActions(): array
    {
        $rows = fn (): array => Gateway::where('extension', 'BloxentBtcpay')->pluck('name', 'id')->all();
        $address = fn (?int $id): ?string => $id ? Gateway::where('extension', 'BloxentBtcpay')->find($id)?->settings()->where('key', 'url')->first()?->value : null;

        return [
            Action::make('connect')->label('Connect BTCPay')->visible(fn (): bool => (bool) auth()->user()?->hasPermission('admin.bxbtcpay.update'))
                ->modalDescription('You go to your BTCPay Server, sign in there, choose the store and allow it. Then you come back here, and it is ready.')->modalSubmitActionLabel('Go to BTCPay')
                ->fillForm(fn (): array => ['gateway' => $id = array_key_first($rows()), 'url' => $address($id)])
                ->schema([
                    Select::make('gateway')->label('For')->options($rows)->visible(fn (): bool => count($rows()) > 1)->required()->live()->afterStateUpdated(fn ($state, callable $set) => $set('url', $address((int) $state))),
                    TextInput::make('url')->label('Address of your BTCPay Server')->placeholder('https://pay.example.com')->required()->maxLength(200),
                ])
                ->action(function (array $data) use ($rows) {
                    abort_unless(auth()->user()->hasPermission('admin.bxbtcpay.update'), 403);
                    try {
                        $url = Door::address($data['url']);
                    } catch (Refused $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return null;
                    }
                    $row = Gateway::where('extension', 'BloxentBtcpay')->find($data['gateway'] ?? array_key_first($rows())) ?? Gateway::create(['name' => 'BTCPay', 'extension' => 'BloxentBtcpay', 'type' => 'gateway', 'enabled' => true]);
                    $old = $row->settings()->where('key', 'url')->first()?->value;
                    if ($old !== $url) {
                        // The key belongs to the server it came from and is never shown to another one.
                        $row->settings()->whereIn('key', ['key', 'store', 'secret', 'told'])->delete();
                        $row->settings()->updateOrCreate(['key' => 'url'], ['value' => $url, 'encrypted' => false]);
                    }
                    $once = Str::random(40);
                    Cache::put('bxbtcpay-connect-'.hash('sha256', $once), $row->id, 3600);
                    $may = ['btcpay.store.cancreateinvoice', 'btcpay.store.canviewinvoices', 'btcpay.store.webhooks.canmodifywebhooks', 'btcpay.store.cancreatepullpayments'];

                    return redirect()->away("$url/api-keys/authorize?".implode('&', array_map(fn (string $one): string => 'permissions='.rawurlencode($one), $may)).'&'.http_build_query([
                        'applicationName' => (string) config('app.name'), 'strict' => 'true', 'selectiveStores' => 'true', 'redirect' => URL::temporarySignedRoute('bxbtcpay.key', 3600, ['gateway' => $row->id, 'once' => $once]),
                    ]));
                }),
        ];
    }
}

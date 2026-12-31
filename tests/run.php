<?php
// tests/run.php: runs in a Paymenter with this extension in place, everything is rolled back at the end. BTCPay is played by this file. Started by tests/run.sh.
chdir('/app');
require '/app/vendor/autoload.php';
require '/tmp/bx-assert.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\InvoiceTransactionStatus as Status;
use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\{Currency, Gateway, Invoice, InvoiceItem, InvoiceTransaction, NotificationTemplate, Role, User, UserSession};
use Illuminate\Http\Client\{ConnectionException, Factory, Request as Sent};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Auth, Cache, DB, Http, Mail, Queue, Schema, URL};
use Illuminate\Support\Str;
use Livewire\Livewire;
use Paymenter\Extensions\Gateways\BloxentBtcpay\{BloxentBtcpay, Door, Refused, Till};
use Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources\PaymentResource;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources\PaymentResource\Pages\ManagePayments;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Models\Payment;

$good = $bad = 0;
function is(string $what, mixed $want, mixed $got): void
{
    global $good, $bad;
    if ($want === $got) { $good++; return; }
    $bad++; echo "WRONG  $what: wanted ".json_encode($want, 256).', got '.Str::limit(json_encode($got, 256), 400)."\n";
}
function no(string $what, string $part, Closure $do): void { try { $do(); is($what, $part, 'nothing stopped it'); } catch (Refused|DisplayException $e) { is($what, true, str_contains($e->getMessage(), $part) ?: $e->getMessage()); } }

final class Far
{
    public array $all = []; public array $log = []; public array $hooks = []; public string $trouble = ''; public bool $old = false; public string $key = 'goodkey1234567890'; public string $store = 'STORE123456789'; public array $last = [];
    public function __invoke(Sent $q)
    {
        $path = parse_url($q->url(), PHP_URL_PATH); $this->log[] = $q->method().' '.$path; $d = $q->data(); $this->last = $d;
        if ($this->trouble === 'off') { throw new ConnectionException('off'); }
        if ($this->trouble === 'html') { return Http::response('<html>', 200); }
        if (($q->header('Authorization')[0] ?? '') !== "token $this->key") { return Http::response(['code' => 'unauthenticated', 'message' => 'no'], 401); }
        if ($q->method() === 'POST' && $path === "/api/v1/stores/$this->store/invoices") {
            if ($d['currency'] === 'XXX') { return Http::response([['path' => 'currency', 'message' => 'Invalid currency']], 422); }
            $id = 'Inv'.Str::random(19);
            return Http::response($this->all[$id] = ['id' => $id, 'storeId' => $this->store, 'amount' => $d['amount'], 'paidAmount' => '0', 'currency' => $d['currency'], 'status' => 'New', 'additionalStatus' => 'None', 'checkoutLink' => "https://pay.example.com/i/$id", 'expirationTime' => time() + 60 * $d['checkout']['expirationMinutes']]);
        }
        if ($q->method() === 'POST' && $path === "/api/v1/stores/$this->store/webhooks") { if ($this->trouble === 'nohook') { return Http::response(['code' => 'missing-permission', 'message' => 'x'], 403); } $this->hooks[] = $d; return Http::response(['id' => 'h1', 'secret' => $d['secret']]); }
        $one = $this->old ? '#^/api/v1/stores/STORE123456789/invoices/([^/]+)(/refund)?$#' : '#^/api/v1/invoices/([^/]+)(/refund)?$#';
        if (preg_match($one, $path, $m) && isset($this->all[$m[1]])) { return isset($m[2]) ? Http::response(['id' => 'pp', 'viewLink' => 'https://pay.example.com/pull-payments/pp']) : Http::response($this->all[$m[1]]); }

        return Http::response(['code' => 'not-found', 'message' => 'not there'], 404);
    }
}

if (! Schema::hasTable('ext_bxbtcpay_payments')) { echo "Turn the extension on first.\n"; exit(1); }
$app->instance('db.transactions', $tm = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::getDefaultConnection()])); DB::connection()->setTransactionManager($tm);
DB::beginTransaction();
try {
    Mail::fake(); Cache::setDefaultDriver('array'); config(['app.url' => 'https://shop.example.com']); URL::forceRootUrl('https://shop.example.com'); URL::forceScheme('https');
    $app->instance(Illuminate\Cache\RateLimiter::class, new Illuminate\Cache\RateLimiter(Cache::driver('array'))); Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class); (new BloxentBtcpay)->boot();
    $app->instance(Illuminate\Foundation\Vite::class, new class { public function __invoke() { return new Illuminate\Support\HtmlString(''); } public function __call($name, $with) { return ''; } });
    Currency::firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'suffix' => ' €', 'format' => '1.000,00']); Gateway::where('extension', 'BloxentBtcpay')->get()->each->forceDelete();
    $far = new Far; $wire = function () use (&$far): void { Http::swap(new Factory); Http::preventStrayRequests(); Http::fake(fn (Sent $q) => $far($q)); }; $wire();
    $row = Gateway::create(['name' => 'BTCPay', 'extension' => 'BloxentBtcpay', 'type' => 'gateway', 'enabled' => true]);
    $set = function (array $all, ?Gateway $to = null) use (&$row): void { foreach ($all as $k => $v) { ($to ?? $row)->settings()->updateOrCreate(['key' => $k], ['value' => $v, 'encrypted' => in_array($k, ['key', 'secret'])]); } $row = Gateway::find($row->id); };
    $it = fn (?Gateway $r = null) => ExtensionHelper::getExtension('gateway', 'BloxentBtcpay', ($r ?? $row)->settings()->get());
    $person = fn (?int $role = null) => tap(User::withoutEvents(fn () => User::create(['first_name' => 'Anna', 'last_name' => 'Lang', 'email' => strtolower(Str::random(9)).'@example.test', 'password' => 'x'])), fn ($u) => $role && $u->forceFill(['role_id' => $role])->save());
    $anna = $person(); $bill = function (float $sum = 12.5, string $money = 'EUR', ?User $who = null) use ($anna) { $b = Invoice::create(['user_id' => ($who ?? $anna)->id, 'currency_code' => $money, 'status' => 'pending', 'due_at' => now()->addWeek()]); InvoiceItem::create(['invoice_id' => $b->id, 'price' => $sum, 'quantity' => 1, 'description' => 'A server']); return Invoice::find($b->id); };
    $web = function (string $method, string $url, array $with = [], array $head = [], ?string $body = null, ?User $as = null) use ($app) { Auth::forgetGuards(); session()->flush(); if ($as) { Auth::login($as); session(['user_session' => UserSession::create(['user_id' => $as->id, 'ip_address' => '192.0.2.1', 'user_agent' => 'x', 'last_activity' => now()])->ulid]); } $r = Request::create($url, $method, $with, [], [], $head + ['HTTP_ACCEPT' => 'application/json'], $body); $r->setLaravelSession($app['session.store']); return $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($r); };

    // Not connected
    is('not offered', false, $it()->canUseGateway(10, 'EUR', 'invoice'));
    foreach (['http://pay.example.com', 'pay.example.com', 'ftp://x', 'https://a:b@pay.example.com', 'https://pay.example.com/?x=1', '', 'http://localhost.example.com'] as $url) { no("not $url", 'https', fn () => Door::address($url)); }
    is('fine', ['https://pay.example.com', 'http://localhost:9', 'https://x.example.com/btcpay'], [Door::address(' https://pay.example.com/ '), Door::address('http://localhost:9'), Door::address('https://x.example.com/btcpay')]);
    $set(['url' => 'https://pay.example.com', 'store' => $far->store, 'key' => $far->key]);
    is('offered', true, $it()->canUseGateway(10, 'EUR', 'invoice')); $set(['moneys' => 'usd, chf', 'least' => '5']); is('only these', [false, true, false], [$it()->canUseGateway(10, 'EUR', 'invoice'), $it()->canUseGateway(10, 'USD', 'invoice'), $it()->canUseGateway(4, 'USD', 'invoice')]); $set(['moneys' => '', 'least' => '']); is('nothing to pay', false, $it()->canUseGateway(0, 'EUR', 'invoice'));
    is('the key is closed up', false, str_contains((string) DB::table('settings')->where('settingable_id', $row->id)->where('key', 'key')->value('value'), $far->key));

    // Pay
    $b = $bill(); $link = $it()->pay($b, 12.5); $p = Payment::latest('id')->first();
    is('goes to BTCPay', "https://pay.example.com/i/$p->payment", $link); is('what it is told', ['12.50', 'EUR', "bill-$b->id"], [$far->last['amount'], $far->last['currency'], $far->last['metadata']['orderId']]); is('nothing about the person', false, str_contains(json_encode($far->last), 'Anna') || str_contains(json_encode($far->last), 'example.test')); is('comes back here', "https://shop.example.com/extensions/btcpay/back/$b->id", $far->last['checkout']['redirectURL']); is('no speed of ours', false, isset($far->last['checkout']['speedPolicy']));
    is('the same again', [$link, 1], [$it()->pay($b, 12.5), Payment::where('invoice_id', $b->id)->count()]); is('another sum, another one', true, $it()->pay($b, 10) !== $link); Carbon::setTestNow(now()->addMinutes(27)); $far->all[$p->payment]['x'] = 1; is('nearly over: a new one', true, $it()->pay($b, 12.5) !== $link); Carbon::setTestNow();
    $set(['speed' => 'LowSpeed', 'minutes' => '9999']); $it()->pay($bill(), 3); is('speed and time', ['LowSpeed', 1440], [$far->last['checkout']['speedPolicy'], $far->last['checkout']['expirationMinutes']]); $set(['speed' => 'evil', 'minutes' => '']); $it()->pay($bill(), 3); is('no other speed', false, isset($far->last['checkout']['speedPolicy']));
    foreach (['off', 'html'] as $far->trouble) { no("trouble $far->trouble", 'not available', fn () => $it()->pay($bill(), 3)); } $far->trouble = ''; no('money it does not know', 'not available', fn () => $it()->pay($bill(3, 'XXX'), 3));
    $far->key = 'another1234567890'; no('key is gone', 'not available', fn () => $it()->pay($bill(), 3)); no('says why to the owner', 'Connect it again', fn () => Till::settle($p)); $far->key = 'goodkey1234567890';

    // Paid
    $say = function (Payment $p, string $state, string $extra = 'None', ?string $paid = null) use ($far): Payment { $far->all[$p->payment] = ['status' => $state, 'additionalStatus' => $extra, 'paidAmount' => $paid ?? $far->all[$p->payment]['paidAmount']] + $far->all[$p->payment]; return Till::settle($p); };
    $trans = fn (Payment $p) => InvoiceTransaction::where('transaction_id', $p->payment)->get()->map(fn ($t) => [$t->status, (float) $t->amount, (int) $t->gateway_id])->all();
    is('nothing yet', ['New', []], [Till::settle($p)->state, $trans($p)]);
    $say($p, 'Processing'); is('on its way', [[Status::Processing, 12.5, $row->id]], $trans($p)); is('bill waits', 'pending', $b->fresh()->status);
    $say($p, 'Settled', 'None', '12.50'); is('paid', [[Status::Succeeded, 12.5, $row->id]], $trans($p)); is('bill is paid', 'paid', $b->fresh()->status); for ($n = 0; $n < 3; $n++) { Till::settle($p->fresh()); } is('once', 1, count($trans($p)));
    $say($p->fresh(), 'Invalid'); is('booked stays booked', [Status::Succeeded, 'paid'], [$trans($p)[0][0], $b->fresh()->status]);
    $open = function (float $sum = 20) use ($bill, $it): Payment { $b = $bill($sum); $it()->pay($b, $sum); return Payment::latest('id')->first(); };
    $q = $open(); $say($q, 'Processing'); $say($q, 'Invalid', 'Invalid'); is('did not hold', [[Status::Failed, 20.0, $row->id]], $trans($q)); is('bill stays open', 'pending', $q->invoice->fresh()->status); $say($q->fresh(), 'Settled', 'Marked'); is('marked by hand later', 'paid', $q->invoice->fresh()->status);
    $q = $open(); $far->all[$q->payment]['amount'] = '0.01'; no('another amount', 'another amount', fn () => $say($q, 'Settled')); $far->all[$q->payment]['amount'] = '20.00'; $far->all[$q->payment]['currency'] = 'USD'; no('another money', 'another amount', fn () => $say($q, 'Settled')); is('nothing booked', [], $trans($q));
    $q = $open(); $far->all[$q->payment]['storeId'] = 'OTHERSTORE12345'; no('another store', 'does not fit', fn () => Till::settle($q)); $q = $open(); $far->all[$q->payment]['id'] = 'Inv0000000000'; no('another invoice', 'does not fit', fn () => Till::settle($q));
    $far->old = true; $q = $open(); $say($q, 'Settled'); is('an older BTCPay', 'paid', $q->invoice->fresh()->status); $far->old = false;
    $two = Gateway::create(['name' => 'Second', 'extension' => 'BloxentBtcpay', 'type' => 'gateway', 'enabled' => true]); $set(['url' => 'https://two.example.com', 'store' => $far->store, 'key' => $far->key, 'speed' => 'HighSpeed'], $two); $was = $far->key; $set(['key' => 'second1234567890'], $two); $far->key = 'second1234567890';
    $b2 = $bill(7); $it($two)->pay($b2, 7); $q = Payment::latest('id')->first(); is('its own account', $two->id, $q->gateway_id); $say($q, 'Settled'); is('and in the books too', $two->id, $trans($q)[0][2]); $far->key = $was; $two->settings()->delete();

    // Too late, too little
    $q = $open(); $say($q, 'Expired', 'PaidPartial', '15.00'); is('a part: the owner decides', [[], true, 'pending'], [$trans($q), $q->fresh()->waits(), $q->invoice->fresh()->status]); Till::accept($q, 15); is('counted', [Status::Succeeded, 15.0], array_slice($trans($q)[0], 0, 2)); is('the rest is open', ['pending', 5.0], [$q->invoice->fresh()->status, (float) $q->invoice->fresh()->remaining]); no('not twice', 'already', fn () => Till::accept($q, 15)); no('not nothing', 'how much', fn () => Till::accept($q, 0));
    $q = $open(); $say($q, 'Expired'); is('nothing came', false, $q->fresh()->waits());

    // BTCPay tells
    is('it is asked to tell', true, Door::of($row)->listen()); $row = Gateway::find($row->id); is('where', "https://shop.example.com/extensions/btcpay/$row->id", $far->hooks[0]['url']); is('only what is needed', false, $far->hooks[0]['authorizedEvents']['everything']); Door::of($row)->listen(); is('once', 1, count($far->hooks));
    $secret = $far->hooks[0]['secret']; $tell = function (string $id, ?string $sign = null, ?array $body = null, ?int $to = null) use ($web, &$row, &$secret): int { $body = json_encode($body ?? ['type' => 'InvoiceSettled', 'invoiceId' => $id]); return $web('POST', '/extensions/btcpay/'.($to ?? $row->id), [], ['CONTENT_TYPE' => 'application/json', 'HTTP_BTCPAY_SIG' => $sign ?? 'sha256='.hash_hmac('sha256', $body, $secret)], $body)->getStatusCode(); };
    $q = $open(); $far->all[$q->payment]['status'] = 'Settled'; is('unsigned', [403, 403, 403], [$tell($q->payment, 'sha256=0'), $tell($q->payment, ''), $tell($q->payment, 'sha256='.hash_hmac('sha256', '{}', $secret))]); is('nothing booked', [], $trans($q)); is('signed', [204, 'paid'], [$tell($q->payment), $q->invoice->fresh()->status]);
    $q = $open(); is('it lies, and is asked', [204, 'pending'], [$tell($q->payment), $q->invoice->fresh()->status]); is('not ours', 204, $tell('InvNobody12345')); is('odd', [204, 204], [$tell('', null, ['invoiceId' => ['x']]), $tell('', null, [])]); is('no such account', 404, $tell('x', null, null, 999999));
    $row->settings()->where('key', 'secret')->delete(); is('no secret, no word', 403, $tell($q->payment, 'sha256='.hash_hmac('sha256', json_encode(['type' => 'InvoiceSettled', 'invoiceId' => $q->payment]), '')));
    $row->settings()->where('key', 'told')->delete(); $far->trouble = 'nohook'; is('without the right', false, Door::of($row)->listen()); $far->trouble = '';

    // The shop looks by itself
    Payment::query()->update(['state' => 'Invalid']); $q = $open(); $r = $open(); $far->all[$q->payment]['status'] = 'Settled'; $far->log = []; Till::look(); is('found', ['paid', 'pending'], [$q->invoice->fresh()->status, $r->invoice->fresh()->status]); is('two questions', 2, count($far->log)); $far->log = []; Till::look(); is('not again at once', 0, count($far->log)); Carbon::setTestNow(now()->addMinutes(2)); Till::look(); is('but later', 1, count($far->log));
    $far->all[$r->payment]['status'] = 'Expired'; Carbon::setTestNow(now()->addMinutes(32)); Till::look(); is('over', 'Expired', $r->fresh()->state); $far->all[$r->payment] = ['status' => 'Settled', 'additionalStatus' => 'PaidLate'] + $far->all[$r->payment]; Carbon::setTestNow(now()->addMinutes(40)); Till::look(); is('late, and still seen', 'paid', $r->invoice->fresh()->status);
    $many = []; for ($n = 0; $n < 6; $n++) { $many[] = $open(); } $far->trouble = 'off'; $far->log = []; Till::look(); is('silent: three times is enough', 3, count($far->log)); $far->trouble = ''; Carbon::setTestNow();

    // Back from BTCPay
    $q = $open(); $far->all[$q->payment]['status'] = 'Settled'; $url = "/extensions/btcpay/back/$q->invoice_id"; is('somebody else', 404, $web('GET', $url, as: $person())->getStatusCode()); is('nobody', 401, $web('GET', $url)->getStatusCode()); $r = $web('GET', $url, as: $anna); is('back on the bill, paid', [302, true, 'paid'], [$r->getStatusCode(), str_contains($r->headers->get('Location'), "/invoices/") && str_contains($r->headers->get('Location'), 'checkPayment'), $q->invoice->fresh()->status]);

    // Money back
    $t = InvoiceTransaction::where('transaction_id', $q->payment)->first(); is('a page for it', true, ExtensionHelper::refund($t, 5)); is('told', ['5.00', 'EUR', 'Custom'], [$far->last['customAmount'], $far->last['customCurrency'], $far->last['refundVariant']]); is('kept', 'https://pay.example.com/pull-payments/pp', $q->fresh()->refund); is('a letter', true, NotificationTemplate::where('key', 'bxbtcpay_refund')->exists()); $far->trouble = 'off'; try { ExtensionHelper::refund($t->fresh(), 5); is('silent', 1, 0); } catch (Throwable $e) { is('silent: not written as paid back', 5.0, (float) $t->fresh()->refunded_amount); } $far->trouble = '';

    // Connect
    $key = function (array $with, ?string $url = null) use ($web, &$row): array { if ($url === null) { $once = Str::random(40); Cache::put('bxbtcpay-connect-'.hash('sha256', $once), $row->id, 3600); $url = URL::temporarySignedRoute('bxbtcpay.key', 3600, ['gateway' => $row->id, 'once' => $once]); } $r = $web('POST', $url, $with); return [$r->getStatusCode(), Str::after((string) $r->headers->get('Location'), 'said='), $url]; };
    $fine = ['apiKey' => 'newkey1234567890', 'permissions' => ['btcpay.store.cancreateinvoice:STORE123456789', 'btcpay.store.canviewinvoices:STORE123456789']]; $far->key = 'newkey1234567890'; $far->hooks = [];
    [$code, $said, $url] = $key($fine); is('connected', [303, 'good', 1], [$code, $said, count($far->hooks)]); is('kept', ['newkey1234567890', 'STORE123456789'], [Gateway::find($row->id)->settings()->where('key', 'key')->first()->value, Gateway::find($row->id)->settings()->where('key', 'store')->first()->value]);
    is('the address works once', 403, $key(['apiKey' => 'evilkey1234567890'] + $fine, $url)[0]); is('not without a signature', 403, $key($fine, "/extensions/btcpay/$row->id/key?once=x")[0]); is('not for another account', 403, $key($fine, str_replace("/$row->id/", '/1/', $url))[0]); is('the key is still ours', 'newkey1234567890', Gateway::find($row->id)->settings()->where('key', 'key')->first()->value);
    is('two stores', 'store', $key(['permissions' => ['btcpay.store.cancreateinvoice:STORE123456789', 'btcpay.store.cancreateinvoice:STORE999999999']] + $fine)[1]); is('no store', 'store', $key(['permissions' => ['btcpay.store.cancreateinvoice']] + $fine)[1]); is('odd things', 'store', $key(['apiKey' => ['x'], 'permissions' => 'x'])[1]); $far->trouble = 'nohook'; is('without webhooks it works too', 'slow', $key($fine)[1]); $far->trouble = '';

    // The admin area
    $role = fn (array $may) => Role::create(['name' => 'r'.Str::random(6), 'permissions' => $may]); Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    Auth::login($person($role([])->id)); is('not for all', false, PaymentResource::canViewAny()); Auth::login($person($role(['admin.bxbtcpay.view'])->id)); is('look only', [true, false], [PaymentResource::canViewAny(), PaymentResource::canEdit($q)]); is('no button', false, Livewire::test(ManagePayments::class)->instance()->getAction('connect')->isVisible());
    Auth::login($chief = $person($role(['admin.bxbtcpay.view', 'admin.bxbtcpay.update'])->id)); $q = $open(); $say($q, 'Expired', 'PaidLate', '20.00'); is('a number in the menu', '1', PaymentResource::getNavigationBadge()); $html = Livewire::test(ManagePayments::class)->html(); is('in words', true, str_contains($html, 'Paid after the time was over'));
    Livewire::test(ManagePayments::class)->callTableAction('book', $q); is('counted by hand', 'paid', $q->invoice->fresh()->status); is('no number any more', null, PaymentResource::getNavigationBadge());
    $c = Livewire::test(ManagePayments::class)->mountAction('connect')->set('mountedActions.0.data.gateway', $row->id)->set('mountedActions.0.data.url', 'https://other.example.com')->callMountedAction(); $to = (string) ($c->effects['redirect'] ?? ''); is('off to BTCPay', true, str_starts_with($to, 'https://other.example.com/api-keys/authorize?permissions=btcpay.store.cancreateinvoice&permissions=')); is('another server gets no old key', 0, $row->settings()->whereIn('key', ['key', 'store', 'secret'])->count());
    parse_str(parse_url($to, PHP_URL_QUERY), $asked); is('comes back with one address', true, $key($fine, $asked['redirect'])[0] === 303); Auth::login($chief); $c = Livewire::test(ManagePayments::class)->mountAction('connect')->set('mountedActions.0.data.gateway', $row->id)->set('mountedActions.0.data.url', 'http://evil.example.com')->callMountedAction(); is('not in the open', null, $c->effects['redirect'] ?? null);
    foreach (glob('/app/extensions/Gateways/BloxentBtcpay/lang/*/t.php') as $f) { is("words $f", 3, count(require $f)); } is('seven', 7, count(glob('/app/extensions/Gateways/BloxentBtcpay/lang/*')));
} catch (Throwable $e) { $bad++; echo 'STOPPED  ', get_class($e), ' ', Str::limit($e->getMessage(), 500), ' ', basename($e->getFile()), ':', $e->getLine(), "\n", collect(explode("\n", $e->getTraceAsString()))->take(14)->implode("\n"), "\n"; } finally { DB::rollBack(); }
echo "$good right, $bad wrong\n";

<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay;

use App\Models\Gateway;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The way to one BTCPay Server. */
final class Door
{
    private const array EVENTS = ['InvoiceProcessing', 'InvoiceSettled', 'InvoiceExpired', 'InvoiceInvalid', 'InvoiceReceivedPayment', 'InvoicePaymentSettled'];

    private function __construct(public readonly Gateway $row, public readonly string $url, public readonly string $store, private readonly string $key, public readonly array $settings) {}

    public static function address(string $typed): string
    {
        $url = rtrim(trim($typed), '/');
        $at = parse_url($url);
        $host = strtolower($at['host'] ?? '');
        // The key can make invoices, and with it the shop is told who has paid. That does not go over the net in the open.
        $safe = ($at['scheme'] ?? '') === 'https' || (($at['scheme'] ?? '') === 'http' && (in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.onion')));
        if ($host === '' || ! $safe || isset($at['user']) || isset($at['query']) || isset($at['fragment'])) {
            throw new Refused('The address of BTCPay has to begin with https.');
        }

        return $url;
    }

    public static function of(Gateway $row): self
    {
        $set = $row->settings()->get()->mapWithKeys(fn ($one): array => [$one->key => $one->value])->all();
        if (! ($set['key'] ?? null) || ! preg_match('/^[A-Za-z0-9]{10,80}$/D', (string) ($set['store'] ?? ''))) {
            throw new Refused('BTCPay is not connected yet.');
        }

        return new self($row, self::address((string) ($set['url'] ?? '')), $set['store'], $set['key'], $set);
    }

    private function send(string $method, string $path, array $data = []): Response
    {
        try {
            return Http::connectTimeout(5)->timeout(20)->withoutRedirecting()->acceptJson()->withHeaders(['Authorization' => "token $this->key"])->send($method, "$this->url$path", $data === [] ? [] : ['json' => $data]);
        } catch (Throwable $e) {
            throw new Refused('BTCPay does not answer.', previous: $e);
        }
    }

    /** @return array<string, mixed> */
    private static function good(Response $answer): array
    {
        if ($answer->successful() && is_array($answer->json())) {
            return $answer->json();
        }
        $said = $answer->json();
        $why = is_array($said) ? ($said['message'] ?? $said[0]['message'] ?? null) : null;
        throw new Refused(match ($answer->status()) {
            401 => 'BTCPay does not know the key. Connect it again.',
            403 => 'The key of BTCPay has not the right for this. Connect it again and allow everything it asks for.',
            default => "BTCPay said no ({$answer->status()})".(is_string($why) ? ': '.mb_substr($why, 0, 200) : '').'.',
        });
    }

    /** @return array<string, mixed> */
    public function make(array $invoice): array
    {
        return $this->right(self::good($this->send('POST', "/api/v1/stores/$this->store/invoices", $invoice)));
    }

    /** @return array<string, mixed> */
    public function invoice(string $id): array
    {
        // Since 2.5 an invoice has an address of its own. Before that it lay under the store.
        $answer = $this->send('GET', '/api/v1/invoices/'.rawurlencode($id));
        if (in_array($answer->status(), [404, 405], true)) {
            $answer = $this->send('GET', "/api/v1/stores/$this->store/invoices/".rawurlencode($id));
        }

        return $this->right(self::good($answer), $id);
    }

    /** Is it really one of this store, and the one that was asked for? */
    private function right(array $said, ?string $id = null): array
    {
        $own = is_string($said['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{5,80}$/D', $said['id']) && ($id === null || $said['id'] === $id) && ($said['storeId'] ?? $this->store) === $this->store && is_string($said['status'] ?? null);

        return $own ? $said : throw new Refused('BTCPay gave an answer that does not fit.');
    }

    /** @return string where the customer takes the money back */
    public function back(string $id, string $amount, string $currency, string $name): string
    {
        $data = ['name' => $name, 'refundVariant' => 'Custom', 'customAmount' => $amount, 'customCurrency' => $currency];
        $answer = $this->send('POST', '/api/v1/invoices/'.rawurlencode($id).'/refund', $data);
        if (in_array($answer->status(), [404, 405], true)) {
            $answer = $this->send('POST', "/api/v1/stores/$this->store/invoices/".rawurlencode($id).'/refund', $data);
        }
        $link = self::good($answer)['viewLink'] ?? null;

        return is_string($link) && str_starts_with($link, 'http') ? $link : throw new Refused('BTCPay gave no link for paying back.');
    }

    /** Asks BTCPay to tell us when something is paid. Without that right the shop looks by itself every minute. */
    public function listen(): bool
    {
        $here = route('bxbtcpay.heard', ['gateway' => $this->row->id]);
        if (($this->settings['told'] ?? null) === md5("$this->url|$this->store|$here") && ($this->settings['secret'] ?? null)) {
            return true;
        }
        $secret = bin2hex(random_bytes(24));
        $answer = $this->send('POST', "/api/v1/stores/$this->store/webhooks", ['url' => $here, 'enabled' => true, 'automaticRedelivery' => true, 'secret' => $secret, 'authorizedEvents' => ['everything' => false, 'specificEvents' => self::EVENTS]]);
        if (! $answer->successful()) {
            return false;
        }
        $this->row->settings()->updateOrCreate(['key' => 'secret'], ['value' => is_string($answer->json('secret')) && $answer->json('secret') !== '' ? $answer->json('secret') : $secret, 'encrypted' => true]);
        $this->row->settings()->updateOrCreate(['key' => 'told'], ['value' => md5("$this->url|$this->store|$here")]);

        return true;
    }
}

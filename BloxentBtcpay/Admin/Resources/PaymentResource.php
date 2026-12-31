<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources;

use App\Admin\Resources\InvoiceResource;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Admin\Resources\PaymentResource\Pages\ManagePayments;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Models\Payment;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Refused;
use Paymenter\Extensions\Gateways\BloxentBtcpay\Till;

class PaymentResource extends Resource
{
    public const array STATES = ['New' => 'Waiting', 'Processing' => 'Being confirmed', 'Settled' => 'Paid', 'Expired' => 'Time is over', 'Invalid' => 'Did not hold'];

    public const array EXTRA = ['PaidLate' => 'Paid after the time was over', 'PaidPartial' => 'Only a part was paid', 'PaidOver' => 'More than asked for was paid', 'Marked' => 'Marked by hand in BTCPay', 'Invalid' => 'Not confirmed in time'];

    protected static ?string $model = Payment::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-bit-coin-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Administration';

    protected static ?string $navigationLabel = 'BTCPay';

    protected static ?string $modelLabel = 'payment';

    protected static ?string $slug = 'bloxent-btcpay';

    protected static ?int $navigationSort = 60;

    /** Money that came too late or was too little waits for a word of the owner. */
    private static function waiting($query)
    {
        return $query->whereNull('booked_at')->whereIn('state', ['Expired', 'Invalid'])->whereIn('extra', ['PaidLate', 'PaidPartial']);
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) (self::waiting(Payment::query())->count() ?: '') ?: null;
    }

    public static function tried(callable $do, string $done): void
    {
        try {
            $do();
            Notification::make()->title($done)->success()->send();
        } catch (Refused $why) {
            Notification::make()->title($why->getMessage())->danger()->send();
        }
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->modifyQueryUsing(fn ($query) => $query->with(['invoice.user', 'gateway']))->emptyStateHeading('No payments yet')->emptyStateDescription('Connect your BTCPay Server. Then customers find it on every bill.')
            ->columns([
                TextColumn::make('created_at')->label('Begun')->since()->sortable(),
                TextColumn::make('invoice_id')->label('Bill')->formatStateUsing(fn (Payment $record): string => $record->invoice?->number ?: "#$record->invoice_id")->description(fn (Payment $record): ?string => $record->invoice?->user?->name)->url(fn (Payment $record): ?string => auth()->user()?->hasPermission('admin.invoices.update') ? InvoiceResource::getUrl('edit', ['record' => $record->invoice_id]) : null),
                TextColumn::make('amount')->label('Amount')->formatStateUsing(fn (Payment $record): string => number_format($record->amount, 2).' '.$record->currency)->description(fn (Payment $record): ?string => $record->paid !== null && abs($record->paid - $record->amount) > .004 && $record->paid > 0 ? number_format($record->paid, 2).' came' : null),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state): string => self::STATES[$state] ?? $state)->description(fn (Payment $record): ?string => self::EXTRA[$record->extra] ?? null),
                TextColumn::make('payment')->label('Number in BTCPay')->copyable()->searchable()->toggleable(),
            ])
            ->filters([SelectFilter::make('state')->label('State')->options(self::STATES)])
            ->recordActions([
                Action::make('book')->label('Count it')->authorize('update')->visible(fn (Payment $record): bool => $record->waits())->modalDescription('The money is in your wallet, but BTCPay does not count it by itself. Look there first.')
                    ->fillForm(fn (Payment $record): array => ['amount' => $record->paid ?: ($record->extra === 'PaidLate' ? $record->amount : null)])
                    ->schema([TextInput::make('amount')->label(fn (Payment $record): string => "How much came, in $record->currency")->numeric()->minValue(.01)->maxValue(fn (Payment $record): float => max($record->amount, (float) $record->paid))->required()])
                    ->action(fn (Payment $record, array $data) => self::tried(fn () => Till::accept($record, (float) $data['amount']), 'Counted')),
                Action::make('refund')->label('Page for the refund')->color('gray')->visible(fn (Payment $record): bool => (bool) $record->refund)->url(fn (Payment $record): ?string => $record->refund, true),
                Action::make('ask')->label('Ask again')->color('gray')->authorize('update')->visible(fn (Payment $record): bool => $record->booked_at === null && $record->gateway !== null)->action(fn (Payment $record) => self::tried(fn () => Till::settle($record), 'Asked')),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePayments::route('/')];
    }
}
